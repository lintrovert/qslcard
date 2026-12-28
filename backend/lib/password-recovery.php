<?php
declare(strict_types=1);
require_once __DIR__ . '/credential-vault.php';
require_once __DIR__ . '/security-events.php';
require_once __DIR__ . '/recovery-directory.php';

function recovery_table(string $database, string $table): string
{
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/D', $database) || !preg_match('/^[a-z_]+$/D', $table)) throw new RuntimeException('RECOVERY_SCHEMA_INVALID');
    return '`' . $database . '`.`' . $table . '`';
}

function recovery_root_table(string $table): string
{
    return recovery_table($GLOBALS['platform_root_config']['db']['database'], $table);
}

function recovery_target(PDO $pdo, string $identifier, bool $byOwner = false, bool $includeBanned = false): ?array
{
    $root = $GLOBALS['platform_root_config'];
    $app = $root['app']; $database = $root['db']['database']; $owner = 'root';
    if (($byOwner && $identifier !== 'root') || (!$byOwner && strcasecmp($identifier, $app['admin_username'] ?? '') !== 0)) {
        $stmt = $pdo->prepare('SELECT * FROM ' . recovery_root_table('qsl_platform_users') . ' WHERE ' . ($byOwner ? 'id' : 'username') . '=? FOR UPDATE');
        $stmt->execute([$identifier]); $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user || (!$byOwner && strcasecmp($user['username'], $identifier) !== 0)) return null;
        $expiredBan = $user['status'] === 'banned' && $user['ban_until'] && strtotime($user['ban_until'] . ' UTC') <= time();
        if ($user['status'] !== 'active' && !$expiredBan && !($includeBanned && $user['status']==='banned')) return null;
        if (!preg_match('/^qsl_u_[a-f0-9]{32}$/D', $user['database_name'] ?? '')) return null;
        $owner = $user['id']; $database = $user['database_name'];
        $app = ['admin_username' => $user['username'], 'admin_password_hash' => $user['password_hash'], 'auth_version' => $user['install_version']];
    }
    if (empty($app['admin_password_hash']) || empty($app['auth_version'])) return null;
    $stmt = $pdo->prepare('SELECT * FROM ' . recovery_table($database, 'qsl_admin_accounts') . ' WHERE install_version=? FOR UPDATE');
    $stmt->execute([$app['auth_version']]); $account = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$account || !filter_var($account['email'], FILTER_VALIDATE_EMAIL)) return null;
    $stmt = $pdo->prepare('SELECT verified_email_hash,verified_at FROM ' . recovery_table($database, 'admin_email_verifications') . ' WHERE install_version=?');
    $stmt->execute([$account['install_version']]); $verification = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$verification || !$verification['verified_at'] || !hash_equals($verification['verified_email_hash'] ?? '', hash('sha256', $account['email']))) return null;
    return $account + ['owner' => $owner, 'database' => $database, 'username' => $app['admin_username']];
}

function recovery_client_limit(PDO $pdo): int
{
    $key = hash_hmac('sha256', 'password-recovery:' . ($_SERVER['REMOTE_ADDR'] ?? ''), vault_runtime_key());
    $table = recovery_root_table('qsl_recovery_limits'); $now = time();
    $pdo->beginTransaction();
    $pdo->prepare('INSERT IGNORE INTO ' . $table . ' (client_hash,window_start,attempts) VALUES (?,?,0)')->execute([$key,$now]);
    $stmt=$pdo->prepare('SELECT * FROM ' . $table . ' WHERE client_hash=? FOR UPDATE');$stmt->execute([$key]);$row=$stmt->fetch(PDO::FETCH_ASSOC);
    $start=(int)$row['window_start'];$attempts=(int)$row['attempts'];
    if($start+900<=$now){$start=$now;$attempts=0;}
    $retry=$attempts>=20?max(1,$start+900-$now):0;
    if(!$retry)$pdo->prepare('UPDATE ' . $table . ' SET window_start=?,attempts=? WHERE client_hash=?')->execute([$start,$attempts+1,$key]);
    $pdo->commit();return $retry;
}

const RECOVERY_LINK_SECONDS = 1800;   // the reset link works for 30 minutes, once

/** Recovery mail from the site's templates (password_reset / password_changed), in the account call sign's language. */
function recovery_mail(PDO $pdo, string $kind, array $account, array $values): array
{
    require_once __DIR__ . '/mail-templates.php';
    $call = '';
    if (($account['owner'] ?? 'root') === 'root') { try { $s = $pdo->query('SELECT callsign FROM ' . recovery_root_table('qsl_stations') . ' WHERE active=1 ORDER BY is_default DESC,sort,id LIMIT 1'); $call = (string) ($s->fetchColumn() ?: ''); } catch (Throwable $error) { $call = ''; } }
    else { try { $s = $pdo->prepare('SELECT callsign FROM ' . recovery_root_table('qsl_platform_users') . ' WHERE id=?'); $s->execute([$account['owner']]); $call = (string) ($s->fetchColumn() ?: ''); } catch (Throwable $error) { $call = ''; } }
    $site = (string) ($GLOBALS['platform_root_config']['app']['site_name'] ?? 'QSL');
    $language = $call !== '' ? notification_language($call) : 'zh'; $values += ['username' => (string) $account['username'], 'site_name' => $site];
    $mail = mail_template_message($pdo, $kind, $language, $values);
    // a template saved before the reset link (with the old {code}) cannot carry the link: use the built-in text
    if (isset($values['link']) && !str_contains($mail['body'], $values['link'])) {
        $d = mail_template_defaults($kind); $map = []; foreach ($values as $k => $v) $map['{' . $k . '}'] = (string) $v;
        $mail = ['language' => $language, 'subject' => preg_replace('/[\r\n]+/', ' ', strtr($d['subject_' . $language], $map)), 'body' => strtr($d['body_' . $language], $map)];
    }
    // signed with the account's own call sign (a member's, not the site's), like its language
    return $mail + ['station' => strtoupper(trim($call))];
}

function recovery_queue(PDO $pdo, array $account, string $kind, ?string $tokenHash, string $subject, string $body, int $expiry, string $language = 'zh', string $station = ''): void
{
    $context='recovery-mail:'.$account['owner'].':'.$kind.':'.$account['install_version'];
    $envelope=vault_seal($context,['to'=>$account['email'],'subject'=>$subject,'body'=>$body,'language'=>$language,'station'=>$station]);
    $pdo->prepare('INSERT INTO '.recovery_root_table('qsl_recovery_mail').' (owner,kind,install_version,auth_version,email_hash,token_hash,envelope,expires_at,next_attempt,attempts) VALUES (?,?,?,?,?,?,?,?,?,0)
        ON DUPLICATE KEY UPDATE install_version=VALUES(install_version),auth_version=VALUES(auth_version),email_hash=VALUES(email_hash),token_hash=VALUES(token_hash),envelope=VALUES(envelope),expires_at=VALUES(expires_at),next_attempt=VALUES(next_attempt),attempts=0')
        ->execute([$account['owner'],$kind,$account['install_version'],$account['auth_version'],hash('sha256',$account['email']),$tokenHash,$envelope,$expiry,time()]);
}

function recovery_request(PDO $pdo, string $identifier, ?string $email=null): void
{
    if(str_contains($identifier,'@'))recovery_directory_ensure($pdo);
    $pdo->beginTransaction();
    $account=recovery_resolve($pdo,$identifier);
    if(!$account||($email!==null&&!hash_equals($account['email'],$email))||empty($GLOBALS['platform_root_config']['mail']['enabled'])){$pdo->commit();return;}
    $email=$account['email'];
    $table=recovery_root_table('qsl_password_resets');
    $stmt=$pdo->prepare('SELECT * FROM '.$table.' WHERE owner=? FOR UPDATE');$stmt->execute([$account['owner']]);$row=$stmt->fetch(PDO::FETCH_ASSOC)?:[];
    $now=time();$window=(int)($row['window_start']??0);$requests=(int)($row['requests']??0);
    if($window+3600<=$now){$window=$now;$requests=0;}
    if((int)($row['requested_at']??0)+60>$now||$requests>=5){$pdo->commit();return;}
    // a one-time link (random 256-bit token, only its hash is kept) that opens the page to set the new password
    $token=bin2hex(random_bytes(32));$hash=hash('sha256',$token);
    $pdo->prepare('INSERT INTO '.$table.' (owner,install_version,auth_version,email_hash,token_hash,expires_at,failures,requested_at,window_start,requests) VALUES (?,?,?,?,?,?,0,?,?,?)
        ON DUPLICATE KEY UPDATE install_version=VALUES(install_version),auth_version=VALUES(auth_version),email_hash=VALUES(email_hash),token_hash=VALUES(token_hash),expires_at=VALUES(expires_at),failures=0,requested_at=VALUES(requested_at),window_start=VALUES(window_start),requests=VALUES(requests)')
        ->execute([$account['owner'],$account['install_version'],$account['auth_version'],hash('sha256',$email),$hash,$now+RECOVERY_LINK_SECONDS,$now,$window,$requests+1]);
    // mail template "password_reset" (always sent; the site's own templates), in the account call sign's language
    require_once __DIR__.'/mail-content.php';
    $mail=recovery_mail($pdo,'password_reset',$account,['link'=>site_mail_url('/password-reset?token='.$token)]);
    recovery_queue($pdo,$account,'reset',$hash,$mail['subject'],$mail['body'],$now+RECOVERY_LINK_SECONDS,$mail['language'],$mail['station']);
    record_security_event($pdo,$account['install_version'],'password_reset_requested',0,$account['database']);
    $pdo->commit();
}

/**
 * Sets a new password from the reset link's token (no account name or code to type). The token works once, only
 * within RECOVERY_LINK_SECONDS, and only while the account, its sign-in version and e-mail are unchanged.
 */
function recovery_confirm(PDO $pdo, string $token, string $password): bool
{
    if(!preg_match('/^[a-f0-9]{64}$/D',$token))return false;
    $table=recovery_root_table('qsl_password_resets');
    $pdo->beginTransaction();
    $stmt=$pdo->prepare('SELECT * FROM '.$table.' WHERE token_hash=? LIMIT 1 FOR UPDATE');$stmt->execute([hash('sha256',$token)]);$row=$stmt->fetch(PDO::FETCH_ASSOC);
    $account=$row?recovery_target($pdo,(string)$row['owner'],true):null;
    $active=$row&&$account&&(int)$row['expires_at']>time()&&$row['install_version']===$account['install_version']&&$row['auth_version']===$account['auth_version']&&hash_equals($row['email_hash'],hash('sha256',$account['email']));
    if(!$active){$pdo->commit();return false;}
    if(password_verify($password,$account['password_hash']))throw new InvalidArgumentException('新密码不可与当前密码相同。');
    $newVersion=bin2hex(random_bytes(32));
    $pdo->prepare('UPDATE '.recovery_table($account['database'],'qsl_admin_accounts').' SET password_hash=?,auth_version=? WHERE install_version=?')->execute([password_hash($password,PASSWORD_DEFAULT),$newVersion,$account['install_version']]);
    $pdo->prepare('DELETE FROM '.recovery_table($account['database'],'admin_sessions').' WHERE auth_version=?')->execute([$account['auth_version']]);
    $pdo->prepare('DELETE FROM '.recovery_table($account['database'],'admin_login_attempts').' WHERE client_hash IN (?,?)')
        ->execute([hash('sha256',($_SERVER['REMOTE_ADDR']??'').$account['install_version']),hash('sha256','account-change:'.$account['install_version'])]);
    $pdo->prepare('UPDATE '.recovery_table($account['database'],'admin_email_verifications').' SET challenge_hash=NULL,challenge_email_hash=NULL,challenge_auth_version=NULL,expires_at=0,failures=0 WHERE install_version=?')->execute([$account['install_version']]);
    recovery_invalidate($pdo,$account['owner']);
    // a Google / Microsoft account bound by whoever knew the old password must not keep signing in
    require_once __DIR__.'/login-oauth.php'; login_oauth_forget_all($account['owner'],$pdo,recovery_root_table('qsl_login_oauth'));
    $account['auth_version']=$newVersion;
    $mail=recovery_mail($pdo,'password_changed',$account,[]);
    recovery_queue($pdo,$account,'notice',null,$mail['subject'],$mail['body'],time()+86400,$mail['language'],$mail['station']);
    record_security_event($pdo,$account['install_version'],'password_reset_completed',0,$account['database']);
    $pdo->commit();return true;
}

function recovery_invalidate(PDO $pdo, string $owner): void
{
    if(!$pdo->inTransaction())throw new LogicException('Transaction required');
    $pdo->prepare('UPDATE '.recovery_root_table('qsl_password_resets').' SET token_hash=NULL,expires_at=0,failures=0 WHERE owner=?')->execute([$owner]);
    $pdo->prepare('DELETE FROM '.recovery_root_table('qsl_recovery_mail').' WHERE owner=?')->execute([$owner]);
}

function recovery_run_mail(PDO $pdo, callable $deliver, int $limit=20): array
{
    $limit=max(1,min(100,$limit));$lock='qsl-recovery-'.substr(hash('sha256',$GLOBALS['platform_root_config']['db']['database']),0,40);
    $stmt=$pdo->prepare('SELECT GET_LOCK(?,0)');$stmt->execute([$lock]);
    if((int)$stmt->fetchColumn()!==1)return ['sent'=>0,'failed'=>0,'discarded'=>0,'busy'=>true];
    $report=['sent'=>0,'failed'=>0,'discarded'=>0,'busy'=>false];$table=recovery_root_table('qsl_recovery_mail');
    try {
        $pdo->prepare('DELETE FROM '.$table.' WHERE expires_at<=?')->execute([time()]);
        $pdo->prepare('UPDATE '.recovery_root_table('qsl_password_resets').' SET token_hash=NULL,expires_at=0,failures=0 WHERE expires_at<=? AND token_hash IS NOT NULL')->execute([time()]);
        $pdo->prepare('DELETE FROM '.recovery_root_table('qsl_recovery_limits').' WHERE window_start<?')->execute([time()-86400]);
        $stmt=$pdo->prepare('SELECT * FROM '.$table.' WHERE next_attempt<=? ORDER BY next_attempt,owner LIMIT '.$limit);$stmt->execute([time()]);
        foreach($stmt->fetchAll(PDO::FETCH_ASSOC) as $row){
            try {
                $pdo->beginTransaction();$account=recovery_target($pdo,$row['owner'],true);
                $valid=$account&&$account['install_version']===$row['install_version']&&$account['auth_version']===$row['auth_version']&&hash_equals(hash('sha256',$account['email']),$row['email_hash']);
                if($valid&&$row['kind']==='reset'){
                    $check=$pdo->prepare('SELECT token_hash,expires_at FROM '.recovery_root_table('qsl_password_resets').' WHERE owner=? FOR UPDATE');$check->execute([$row['owner']]);$reset=$check->fetch(PDO::FETCH_ASSOC);
                    $valid=$reset&&$reset['token_hash']!==null&&hash_equals($reset['token_hash'],$row['token_hash'])&&(int)$reset['expires_at']>time();
                }
                $pdo->commit();
                if(!$valid){$pdo->prepare('DELETE FROM '.$table.' WHERE owner=? AND kind=? AND envelope=?')->execute([$row['owner'],$row['kind'],$row['envelope']]);$report['discarded']++;continue;}
                $data=vault_open('recovery-mail:'.$row['owner'].':'.$row['kind'].':'.$row['install_version'],$row['envelope']);
                if(!is_string($data['to']??null)||!hash_equals($account['email'],$data['to'])||!is_string($data['subject']??null)||!is_string($data['body']??null))throw new RuntimeException('RECOVERY_MAIL_INVALID');
                $deliver($data['to'],$data['subject'],$data['body'],in_array($data['language']??'',['zh','en','ja','fr','ru'],true)?$data['language']:'zh',null,is_string($data['station']??null)&&preg_match('/^[A-Z0-9][A-Z0-9\/]{1,31}$/D',$data['station'])?$data['station']:null);
                $pdo->prepare('DELETE FROM '.$table.' WHERE owner=? AND kind=? AND envelope=?')->execute([$row['owner'],$row['kind'],$row['envelope']]);$report['sent']++;
            } catch(Throwable $error){
                if($pdo->inTransaction())$pdo->rollBack();
                $attempts=(int)$row['attempts']+1;
                if($attempts>=3)$pdo->prepare('DELETE FROM '.$table.' WHERE owner=? AND kind=? AND envelope=?')->execute([$row['owner'],$row['kind'],$row['envelope']]);
                else $pdo->prepare('UPDATE '.$table.' SET attempts=?,next_attempt=? WHERE owner=? AND kind=? AND envelope=?')->execute([$attempts,time()+($attempts===1?60:300),$row['owner'],$row['kind'],$row['envelope']]);
                error_log('Recovery mail attempt failed: '.get_class($error));$report['failed']++;
            }
        }
        return $report;
    } finally {$stmt=$pdo->prepare('SELECT RELEASE_LOCK(?)');$stmt->execute([$lock]);}
}
