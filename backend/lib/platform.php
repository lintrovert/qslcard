<?php
declare(strict_types=1);
require_once __DIR__.'/platform-audit.php';

// Each member gets a separate business schema. No caller-supplied schema is accepted.
function platform_db(): PDO {
    static $pdo;
    if ($pdo) return $pdo;
    $db = $GLOBALS['platform_root_config']['db'];
    $pdo = new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'],$db['port'],$db['database']),$db['username'],$db['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_PERSISTENT=>PHP_SAPI==='fpm-fcgi']);   // reused per PHP-FPM worker (see db())
    qsl_schema_cached($pdo, dirname(__DIR__,2), $db);
    return $pdo;
}
function platform_user(string $id): ?array {
    $s=platform_db()->prepare('SELECT * FROM qsl_platform_users WHERE id=?'); $s->execute([$id]); return $s->fetch() ?: null;
}
function platform_policy(): array {
    $row=platform_db()->query('SELECT registration_open,invites_enabled,invite_days,default_quota_mb,public_log_allowed FROM qsl_platform_settings WHERE id=1')->fetch();
    return $row ?: ['registration_open'=>0,'invites_enabled'=>1,'invite_days'=>7,'default_quota_mb'=>200,'public_log_allowed'=>0];
}
function platform_features(): array {
    return ['cards'=>'寄送记录','gallery'=>'收卡图库与图片','wavelog'=>'Wavelog 日志','requests'=>'访客来卡申请','notifications'=>'寄卡邮件通知','map'=>'地图设置','address'=>'回邮地址设置'];
}
function platform_permissions(array $user): array {
    $stored=json_decode($user['permissions']??'null',true);
    return array_replace(array_fill_keys(array_keys(platform_features()),true),is_array($stored)?$stored:[]);
}
function platform_clear_sessions(array $user): void {
    if (!$user['database_name']) return;
    if (!preg_match('/^qsl_u_[a-f0-9]{32}$/D',$user['database_name'])) throw new RuntimeException('Invalid schema');
    $db=$GLOBALS['platform_root_config']['db'];
    $pdo=new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',$db['host'],$db['port'],$user['database_name']),$db['username'],$db['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('DELETE FROM admin_sessions');
}
function platform_invite_key(): string {
    static $key;
    if ($key) return $key;
    $dir=__DIR__.'/../tenant-config';
    if (!is_dir($dir) && !mkdir($dir,0700,true)) throw new RuntimeException('Cannot create private key directory');
    $path=$dir.'/.invite-key.php'; $file=fopen($path,'c+');
    if (!$file || !flock($file,LOCK_EX)) throw new RuntimeException('Cannot access invitation key');
    try {
        if (fstat($file)['size']===0) {
            $encoded=base64_encode(random_bytes(32));
            $content='<?php return '.var_export($encoded,true).';';
            if (fwrite($file,$content)!==strlen($content)) throw new RuntimeException('Cannot save invitation key');
            fflush($file); @chmod($path,0600);
        }
        flock($file,LOCK_UN);
        $key=base64_decode(require $path,true);
        if (!is_string($key)||strlen($key)!==32) throw new RuntimeException('Invalid invitation key');
        return $key;
    } finally {flock($file,LOCK_UN);fclose($file);}
}
function platform_invite_encrypt(string $code): string {
    $iv=random_bytes(12);$tag='';$encrypted=openssl_encrypt($code,'aes-256-gcm',platform_invite_key(),OPENSSL_RAW_DATA,$iv,$tag,'qsl-invitation');
    if ($encrypted===false) throw new RuntimeException('Cannot encrypt invite');
    return base64_encode($iv.$tag.$encrypted);
}
function platform_invite_decrypt(?string $cipher): ?string {
    if (!$cipher) return null;
    $raw=base64_decode($cipher,true);if($raw===false||strlen($raw)<29)return null;
    $value=openssl_decrypt(substr($raw,28),'aes-256-gcm',platform_invite_key(),OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),'qsl-invitation');
    return $value===false?null:$value;
}
/** Member account id for a station call sign ('' = the system administrator's own site). Invalid input -> 404. */
function platform_station_owner(mixed $value): string {
    $call = is_string($value) ? strtoupper(trim($value)) : '';
    if (!preg_match('/^[A-Z0-9][A-Z0-9\/]{1,31}$/D', $call)) json_response(['error'=>'无效的台站入口。'],404);
    // the system administrator's own call sign always means this site
    $own = strtoupper(trim((string) ($GLOBALS['platform_root_config']['wavelog']['callsign'] ?? $GLOBALS['config']['wavelog']['callsign'] ?? '')));
    if ($own !== '' && $call === $own) return '';
    $s = platform_db()->prepare("SELECT id FROM qsl_platform_users WHERE UPPER(callsign)=? AND status='active' AND database_name IS NOT NULL ORDER BY approved_at, id LIMIT 1");
    $s->execute([$call]);
    return (string) ($s->fetchColumn() ?: '');
}

/**
 * Stations accepting requests on this platform, for the request page's station picker (public): the site's own open
 * stations, then every active member with requests allowed, an enabled request bridge and a call sign.
 */
function platform_request_directory(array $ownStations): array {
    $list = []; $seen = [];
    foreach ($ownStations as $call) { $call = strtoupper((string) $call); if ($call !== '' && !isset($seen[$call])) { $seen[$call] = true; $list[] = ['callsign' => $call]; } }
    try {
        foreach (platform_db()->query("SELECT id,callsign,permissions FROM qsl_platform_users WHERE status='active' AND database_name IS NOT NULL AND callsign<>'' ORDER BY callsign")->fetchAll() as $user) {
            $call = strtoupper((string) $user['callsign']);
            if (isset($seen[$call]) || !preg_match('/^[a-f0-9]{32}$/D', (string) $user['id']) || !platform_permissions($user)['requests']) continue;
            // the member's Wavelog bridge as the site itself loads it (encrypted settings, or the older config file)
            try { require_once __DIR__ . '/integration-settings.php'; $config = integration_load((string) $user['id']); } catch (Throwable $e) { continue; }
            if (!integration_ready($config) || (isset($config['oqrs']['enabled']) && !$config['oqrs']['enabled'])) continue;
            $seen[$call] = true; $list[] = ['callsign' => $call];
        }
    } catch (Throwable $error) { error_log('Request directory: members unavailable ' . get_class($error)); }
    return $list;
}

function platform_context(): void {
    $GLOBALS['platform_root_config']=$GLOBALS['config'];
    if(defined('QSL_RECOVERY_CONTEXT')&&QSL_RECOVERY_CONTEXT)return;
    $token=admin_request_token(); $id='';
    if (preg_match('/^([a-f0-9]{32})\.([a-f0-9]{64})$/D',$token,$m)) {
        $id=$m[1]; $_SERVER['HTTP_X_ADMIN_TOKEN']=$m[2];
        if (isset($_SERVER['HTTP_AUTHORIZATION'])) $_SERVER['HTTP_AUTHORIZATION']='Bearer '.$m[2];
    } elseif ($token === '' && isset($_GET['tenant'])) {
        if (!is_string($_GET['tenant']) || !preg_match('/^[a-f0-9]{32}$/D',$_GET['tenant'])) json_response(['error'=>'无效的台站入口。'],404);
        $id=$_GET['tenant'];
    } elseif ($token === '' && isset($_GET['station'])) {
        // visitor pages by station call sign (?station=BA1TEST): a member whose call sign it is, otherwise this site itself
        $id=platform_station_owner($_GET['station']);
    }
    if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'auth.php' && ($_GET['action'] ?? '') !== 'logout') {
        $input=read_json();
        if (($_GET['action'] ?? '') === 'oauth') {
            // a sign-in ticket says whose account (backend/lib/login-oauth.php); the system administrator's needs no tenant
            require_once __DIR__.'/login-oauth.php'; $owner=login_oauth_ticket_owner($input['ticket'] ?? null);
            $id=$owner!==null && $owner!==LOGIN_OAUTH_ROOT ? $owner : '';
        } elseif (is_string($input['username'] ?? null)) {
            $s=platform_db()->prepare('SELECT id FROM qsl_platform_users WHERE username=?');$s->execute([trim($input['username'])]);$id=$s->fetchColumn() ?: '';
        }
    }
    if ($id === '') return;
    $user=platform_user($id);
    if ($user && $user['status']==='banned' && $user['ban_until'] && strtotime($user['ban_until'].' UTC')<=time()) {
        platform_clear_sessions($user);
        $pdo=platform_db();$pdo->beginTransaction();
        try {
            $update=$pdo->prepare("UPDATE qsl_platform_users SET status='active',ban_until=NULL WHERE id=? AND status='banned' AND ban_until<=UTC_TIMESTAMP()");$update->execute([$id]);
            if($update->rowCount()===1)platform_audit($pdo,'system','ban_expired',$id,['status'=>'active']);
            $pdo->commit();
        } catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
        $user=platform_user($id);
    }
    if (!$user || $user['status']!=='active' || !$user['database_name']) json_response(['error'=>'账号尚未启用或已停用。'],403);
    if (!preg_match('/^qsl_u_[a-f0-9]{32}$/D',$user['database_name'])) throw new RuntimeException('Invalid tenant schema');
    $GLOBALS['platform_tenant']=$user;
    $features=['cards.php'=>'cards','public.php'=>'cards','received.php'=>'gallery','card-images.php'=>'gallery','wavelog.php'=>'wavelog','widgets.php'=>'wavelog','oqrs.php'=>'requests','notifications.php'=>'notifications','notification-settings.php'=>'notifications','mail-test.php'=>'notifications','map-settings.php'=>'map','settings.php'=>'address'];
    $features['request-options.php']='requests';$features['eqsl-proofs.php']='requests';$features['qso-receipt.php']='wavelog';
    $features['reply-plans.php']='cards';$features['shipments.php']='cards';$features['receipt-alerts.php']='notifications';$features['qso-log.php']='wavelog';$features['qso-map.php']='wavelog';$features['public-log-settings.php']='wavelog';$features['cards-bulk.php']='cards';$features['tracking.php']='cards';
    $endpoint=basename($_SERVER['SCRIPT_NAME']??'');$permissions=platform_permissions($user);
    if (isset($features[$endpoint]) && !$permissions[$features[$endpoint]]) json_response(['error'=>'系统管理员已关闭此账号的该项功能。'],403);
    if ($endpoint==='account.php' && ($_SERVER['REQUEST_METHOD']??'GET')==='PUT' && !$permissions['map']) json_response(['error'=>'地图设置权限已关闭。'],403);
    $config=&$GLOBALS['config'];
    $config['db']['database']=$user['database_name'];
    $config['app']['admin_username']=$user['username']; $config['app']['admin_password_hash']=$user['password_hash'];
    $config['app']['admin_email']=$user['email']; $config['app']['auth_version']=$user['install_version'];
    $config['app']['admin_token']=''; $config['app']['site_name']=$user['username'].' QSL';
    // Never inherit another station's external credentials or address settings.
    $integrationFile=__DIR__.'/../tenant-config/'.$id.'.php';
    $integration=is_file($integrationFile) ? require $integrationFile : [];
    $GLOBALS['platform_tenant_integration']=$integration;
    $config['wavelog']=$integration['wavelog']??[];
    $config['notifications']=['enabled'=>false];
    // a member's own outgoing mailbox, when they set one (用户设置 → 邮件), replaces the site mailbox
    require_once __DIR__.'/account-mail.php'; account_mail_apply($id);
}
function platform_root_only(): void {
    require_admin();
    if (!empty($GLOBALS['platform_tenant'])) json_response(['error'=>'仅系统管理员可操作。'],403);
}
function platform_provision(string $id, string $actor = 'root'): void {
    if (!preg_match('/^[a-f0-9]{32}$/D',$id)) throw new InvalidArgumentException('账号编号无效。');
    $pdo=platform_db(); $lock='qsl-provision-'.$id;
    $s=$pdo->prepare('SELECT GET_LOCK(?,10)');$s->execute([$lock]);
    if ((int)$s->fetchColumn()!==1) throw new RuntimeException('Provision busy');
    try {
        $user=platform_user($id);
        if (!$user || !in_array($user['status'],['pending','provisioning'],true)) throw new InvalidArgumentException('账号状态不允许开通。');
        $name='qsl_u_'.$id;
        $pdo->prepare("UPDATE qsl_platform_users SET status='provisioning' WHERE id=? AND status IN ('pending','provisioning')")->execute([$id]);
        if (platform_user($id)['status']!=='provisioning') throw new RuntimeException('Provisioning cancelled');
        $pdo->exec('CREATE DATABASE IF NOT EXISTS `'.$name.'` CHARACTER SET utf8mb4');
        $db=$GLOBALS['platform_root_config']['db'];
        $business=new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',$db['host'],$db['port'],$name),$db['username'],$db['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        ensure_qsl_schema($business,dirname(__DIR__,2));
        // An address verified at sign-up counts as verified in the new station (password recovery works at once).
        if ($user['email_verified_at'] && $user['email']!=='') {
            $business->prepare('INSERT INTO admin_email_verifications (install_version,verified_email_hash,verified_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE verified_email_hash=IF(verified_at IS NULL,VALUES(verified_email_hash),verified_email_hash),verified_at=IFNULL(verified_at,VALUES(verified_at))')
                ->execute([$user['install_version'],hash('sha256',$user['email']),$user['email_verified_at']]);
        }
        $pdo->beginTransaction();
        $s=$pdo->prepare("UPDATE qsl_platform_users SET status='active',database_name=?,approved_at=UTC_TIMESTAMP() WHERE id=? AND status='provisioning'");$s->execute([$name,$id]);
        if ($s->rowCount()!==1) throw new RuntimeException('Provisioning cancelled');
        if ($user['email_verified_at'] && $user['email']!=='') {require_once __DIR__.'/recovery-directory.php';require_once __DIR__.'/password-recovery.php';recovery_directory_set($pdo,$id,['email'=>$user['email'],'install_version'=>$user['install_version']]);}
        platform_audit($pdo,$actor,'approve',$id,['status'=>'active']);
        $pdo->commit();
    } catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
    finally {$s=$pdo->prepare('SELECT RELEASE_LOCK(?)');$s->execute([$lock]);}
}
function platform_registration(array $input, bool $admin = false): array {
    $username=$input['username']??null;$password=$input['password']??null;$email=$input['email']??'';$invite=$input['invite']??'';
    if (!is_string($username)||!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{2,63}$/D',$username)) throw new InvalidArgumentException('账号须为 3–64 位字母、数字、点、下划线或短横线。');
    if (strcasecmp($username,$GLOBALS['platform_root_config']['app']['admin_username']??'admin')===0) throw new InvalidArgumentException('账号不可用。');
    if (!qsl_password_valid($password)) throw new InvalidArgumentException(QSL_PASSWORD_RULE);
    if (!is_string($email)||strlen($email)>254||($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL))) throw new InvalidArgumentException('邮箱格式不正确。');
    if (!is_string($invite)||strlen($invite)>128) throw new InvalidArgumentException('邀请码格式不正确。');
    $callsign=$input['callsign']??'';
    if (!is_string($callsign)||!preg_match('/^[A-Z0-9][A-Z0-9\/]{1,31}$/D',strtoupper(trim($callsign)))) throw new InvalidArgumentException('请填写有效呼号。');
    $callsign=strtoupper(trim($callsign));
    require_once __DIR__.'/integration-settings.php';
    $integration=integration_validate(is_array($input['wavelog']??null)?$input['wavelog']:['mode'=>'none'],$admin);
    $pdo=platform_db();$id=bin2hex(random_bytes(16));$auto=$admin;
    // Sign-up e-mail verification (public and invite sign-ups, whenever site mail is enabled).
    require_once __DIR__.'/registration-verification.php';$codeHash=null;
    if (!$admin && registration_verification_required()) {
        if ($email==='') throw new InvalidArgumentException('请填写邮箱并完成邮箱验证。');
        $codeHash=registration_check_code($pdo,$email,$input['email_code']??null);
    }
    $pdo->beginTransaction();
    try {
        if ($codeHash!==null) registration_consume_code($pdo,$email,$codeHash);
        if (!$admin && $invite!=='') {
            $pdo->exec('INSERT IGNORE INTO qsl_platform_settings (id) VALUES (1)');
            $policy=$pdo->query('SELECT invites_enabled FROM qsl_platform_settings WHERE id=1 FOR UPDATE')->fetch();
            if (!$policy['invites_enabled']) throw new InvalidArgumentException('邀请码注册已被系统管理员暂停。');
            $hash=hash('sha256',$invite);$s=$pdo->prepare('SELECT * FROM qsl_platform_invites WHERE token_hash=? FOR UPDATE');$s->execute([$hash]);$row=$s->fetch();
            if (!$row||$row['used_by']||$row['revoked']||$row['banned']||$row['deleted']||(strtotime($row['expires_at'].' UTC')<=time())) throw new InvalidArgumentException('邀请码无效、已使用、已停用或已过期。');
            if ($row['issuer']!=='root') {
                $s=$pdo->prepare('SELECT status,can_invite FROM qsl_platform_users WHERE id=? FOR UPDATE');$s->execute([$row['issuer']]);$issuer=$s->fetch();
                if (!$issuer||$issuer['status']!=='active'||!$issuer['can_invite']) throw new InvalidArgumentException('邀请人权限已失效。');
            }
            $auto=true;
            $pdo->prepare('UPDATE qsl_platform_invites SET used_by=? WHERE token_hash=?')->execute([$id,$hash]);
            platform_audit($pdo,$id,'use_invite',$hash);
        } elseif (!$admin && !(bool)$pdo->query('SELECT registration_open FROM qsl_platform_settings WHERE id=1')->fetchColumn()) throw new InvalidArgumentException('公开注册未开放，请使用邀请码。');
        $pdo->prepare('INSERT INTO qsl_platform_users (id,username,password_hash,email,callsign,install_version,created_at,email_verified_at) VALUES (?,?,?,?,?,?,UTC_TIMESTAMP(),IF(?,UTC_TIMESTAMP(),NULL))')->execute([$id,$username,password_hash($password,PASSWORD_DEFAULT),$email,$callsign,bin2hex(random_bytes(32)),(int)($codeHash!==null)]);
        integration_write($id,$integration,$admin?'root':$id);
        platform_audit($pdo,$admin?'root':$id,$admin?'create':'register',$id,['method'=>$admin?'admin':($invite!==''?'invite':'public'),'status'=>'pending','email_verified'=>$codeHash!==null]);
        $pdo->commit();
    } catch (Throwable $error) {if($pdo->inTransaction())$pdo->rollBack();if($error instanceof PDOException && $error->getCode()==='23000')throw new InvalidArgumentException('账号不可用。');throw $error;}
    if ($auto) platform_provision($id,$admin?'root':'system');
    return ['id'=>$id,'status'=>$auto?'active':'pending'];
}
