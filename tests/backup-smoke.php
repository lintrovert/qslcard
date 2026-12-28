<?php
declare(strict_types=1);
require __DIR__.'/../backend/lib/backup.php';
function backup_check(bool $ok,string $label): void {if(!$ok)throw new RuntimeException('Test failed: '.$label);}
function backup_reject(callable $call,string $code): void {try{$call();}catch(Throwable $error){backup_check($error->getMessage()===$code,'expected '.$code.', got '.get_class($error).': '.$error->getMessage());return;}throw new RuntimeException('Expected rejection: '.$code);}
$name='qsl_backup_test_'.bin2hex(random_bytes(5));$temp=sys_get_temp_dir().'/'.$name;$root=$temp.'/source';$server=null;
$db=['host'=>'127.0.0.1','port'=>3306,'username'=>getenv('QSL_TEST_DB_USER')?:'root','password'=>getenv('QSL_TEST_DB_PASSWORD')?:''];
$pdo=backup_connection($db);$a=bin2hex(random_bytes(16));$b=bin2hex(random_bytes(16));$databases=[$name,'qsl_u_'.$a,'qsl_u_'.$b];
$password='Fixture backup passphrase 2026!';$archive=$temp.'/snapshot.qslbackup';$output=$temp.'/recovered';
function backup_test_rewrite(string $source,string $target,string $password,callable $change): void {
    $writer=new QslBackupWriter($target,$password);
    foreach(backup_records($source,$password) as $record){$record=$change($record);$writer->record($record,$record['type']==='end');}
}
function backup_test_http(int $port,string $path,string $method='GET',?array $body=null,string $token='root-fixture'): array {
    $curl=curl_init('http://127.0.0.1:'.$port.'/public/api/'.$path);curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>5,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>['X-Admin-Token: '.$token,'Content-Type: application/json']]);
    if($body!==null)curl_setopt($curl,CURLOPT_POSTFIELDS,json_encode($body));$result=curl_exec($curl);$code=curl_getinfo($curl,CURLINFO_HTTP_CODE);curl_close($curl);return [$code,json_decode((string)$result,true)];
}
function backup_test_cli(string $root,array $arguments): array {
    $flags=PHP_OS_FAMILY==='Windows'?['-d','extension=php_sodium.dll']:[];
    $process=proc_open(array_merge([PHP_BINARY],$flags,[$root.'/backend/cli/backup.php'],$arguments),[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);return [proc_close($process),$out,$err];
}
// Every table of every schema: its row count and an order-independent hash of its rows (each row serialized with
// its columns sorted, so binary data and column order are handled), to compare a restore with its source table by table.
function backup_test_snapshot(PDO $pdo,array $databases): array {
    $snapshot=[];
    foreach($databases as $database){
        $s=$pdo->prepare("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME");$s->execute([$database]);
        foreach($s->fetchAll(PDO::FETCH_COLUMN) as $table){
            $hashes=[];foreach($pdo->query('SELECT * FROM '.backup_identifier($database).'.'.backup_identifier($table))->fetchAll(PDO::FETCH_ASSOC) as $row){ksort($row);$hashes[]=hash('sha256',serialize($row));}
            sort($hashes);$snapshot[$database.'.'.$table]=['rows'=>count($hashes),'hash'=>hash('sha256',implode("\n",$hashes))];
        }
    }
    return $snapshot;
}
try {
    foreach(['backend/lib','public/api','backend/cli','database'] as $dir)mkdir($root.'/'.$dir,0700,true);
    foreach(['backend/lib','public/api','backend/cli','database'] as $dir)foreach(glob(__DIR__.'/../'.$dir.'/*') as $file)if(is_file($file))copy($file,$root.'/'.$dir.'/'.basename($file));
    require __DIR__.'/vault-fixture.php';copy_vault_fixture($root);
    $runtime=random_bytes(32);$inviteKey=random_bytes(32);
    file_put_contents($root.'/backend/tenant-config/.vault-runtime.php','<?php return '.var_export(base64_encode($runtime),true).';');
    file_put_contents($root.'/backend/tenant-config/.invite-key.php','<?php return '.var_export(base64_encode($inviteKey),true).';');
    file_put_contents($root.'/backend/install.lock','Fixture installed');file_put_contents($root.'/public/config.js','window.QSL_CONFIG = {};');
    $config=['db'=>$db+['database'=>$name],'app'=>['admin_token'=>'root-fixture','admin_username'=>'fixture-admin'],'service'=>['token'=>'BACKUP_FIXTURE_SECRET','site_url'=>'https://example.test'],'mail'=>['enabled'=>false]];
    file_put_contents($root.'/backend/config.php',sealed_config_fixture($root,$config,'service'));
    foreach($databases as $database){$pdo->exec('CREATE DATABASE '.backup_identifier($database).' CHARACTER SET utf8mb4');$pdo->exec('USE '.backup_identifier($database));ensure_qsl_schema($pdo,$root);}
    $pdo->exec('USE '.backup_identifier($name));
    $insert=$pdo->prepare('INSERT INTO qsl_platform_users (id,username,password_hash,callsign,status,database_name,install_version,created_at) VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP())');
    $memberHash=password_hash('FixtureUserPassword',PASSWORD_DEFAULT);$sessionToken=bin2hex(random_bytes(32));
    $insert->execute([$a,'fixture_active',$memberHash,'BG5TEST','active','qsl_u_'.$a,str_repeat('a',64)]);
    $insert->execute([$b,'fixture_deleted',password_hash('FixtureUserPassword',PASSWORD_DEFAULT),'JA1TEST','deleted','qsl_u_'.$b,str_repeat('b',64)]);
    $insert->execute([bin2hex(random_bytes(16)),'fixture_pending',password_hash('FixtureUserPassword',PASSWORD_DEFAULT),'F1TEST','pending',null,str_repeat('c',64)]);
    // sealed service keys (parcel tracking)
    $sealed=['17track_key'=>'private_fixture_api_key','51tracking_key'=>'private_fixture_db_password'];
    $pdo->prepare("INSERT INTO qsl_tracking_settings (id,provider,secret) VALUES (1,'17track',?)")->execute([vault_seal('tracking:settings',$sealed,$root)]);
    $code=bin2hex(random_bytes(24));$iv=random_bytes(12);$tag='';$cipher=openssl_encrypt($code,'aes-256-gcm',$inviteKey,OPENSSL_RAW_DATA,$iv,$tag,'qsl-invitation');
    $pdo->prepare('INSERT INTO qsl_platform_invites (token_hash,issuer,expires_at,created_at,code_cipher) VALUES (?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 7 DAY),UTC_TIMESTAMP(),?)')->execute([hash('sha256',$code),$a,base64_encode($iv.$tag.$cipher)]);
    $binary=random_bytes(2*1024*1024)."\x00\xff\r\n'\\";$text="测试地址\nLine 2 ' quotes \\ and UTF-8";$forged='{"v":1,"owner":"x","kid":"x","payload":"x","runtime":"x","recovery":"x"}';
    $noticeBody="{callsign} 友台您好！\n卡片已寄出 ' \\ 。";$jaBody="{callsign} 様\nカードを発送しました。";$mailTexts=['subject_zh'=>'已收到申请：{callsign}','body_zh'=>"{callsign}，您好！\n申请已收到。"];
    foreach($databases as $database){
        $pdo->exec('USE '.backup_identifier($database));
        // mail templates of every schema: the card-sent notice, a translation, per-type template settings and a queued notice
        $pdo->prepare('INSERT INTO qsl_notification_settings (id,enabled,subject_zh,body_zh,subject_en,body_en) VALUES (1,1,?,?,?,?)')->execute(['卡片已寄出：{callsign}',$noticeBody,'Card sent: {callsign}',"Hello {callsign},\nyour card is on its way."]);
        $pdo->prepare('INSERT INTO qsl_notification_translations (language,subject,body) VALUES (?,?,?)')->execute(['ja','カード発送：{callsign}',$jaBody]);
        $pdo->prepare('INSERT INTO qsl_mail_template_options (kind,bilingual,mail_enabled,mail_texts,mail_delay_days) VALUES (?,1,0,?,3)')->execute(['request_received',json_encode($mailTexts,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        $pdo->prepare('INSERT INTO qsl_cards (id,record_no,call_sign,sent_date,address,status,public_token) VALUES (1,?,?,?,?,?,?)')->execute(['QSL-TEST-1','BG5TEST','2026-11-08',$text,'sent',bin2hex(random_bytes(16))]);
        $pdo->prepare("INSERT INTO qsl_cards(id,record_no,call_sign,sent_date,address,status,public_token) VALUES(2,'PENDING-2','JA1TEST',NULL,?,'pending',?)")->execute([$text,bin2hex(random_bytes(16))]);
        $pdo->exec("INSERT INTO qsl_reply_plans(id,source,remote_source,call_sign,qso_time,station_id,origin,approval,received,replied,scheduled,address,notes,notice_body) VALUES(1,REPEAT('c',64),REPEAT('d',64),'JA1TEST','2026-01-01',1,'request','approved',0,0,1,'Fixture','','')");
        $pdo->exec('INSERT INTO qsl_reply_cards(plan_id,card_id) VALUES(1,2)');
        $pdo->prepare('UPDATE qsl_cards SET visitor_message=? WHERE id=1')->execute([$forged]);   // looks like sealed data: only text here
        $pdo->prepare("INSERT INTO qsl_card_notifications (card_id,email,language,subject,body,status,created_at) VALUES (1,'fixture@example.test','zh',?,?,'draft',UTC_TIMESTAMP())")->execute(['卡片已寄出：BG5TEST',$text]);
        $pdo->prepare('INSERT INTO qsl_card_images (card_id,image_data,thumbnail,width,height) VALUES (1,?,?,400,300)')->execute([$binary,substr($binary,0,256)]);
        $pdo->exec("INSERT INTO qsl_qso_receipts(source,remote_source,qso_id,call_sign,qso_time,station_id,received,incoming_received_at,incoming_grid) VALUES(REPEAT('a',64),REPEAT('b',64),123,'JA1TEST','2026-01-01',1,1,'2026-11-13','PM95')");
        $pdo->prepare('INSERT INTO qsl_eqsl_images(source,qso_id,is_public,image_data,thumbnail,width,height) VALUES(?,9,1,?,?,400,300)')->execute([str_repeat('e',64),substr($binary,0,256),substr($binary,0,128)]);
        $pdo->prepare('INSERT INTO qsl_qso_images(receipt_id,image_data,thumbnail,width,height) VALUES(1,?,?,400,300)')->execute([substr($binary,0,256),substr($binary,0,128)]);
        $pdo->prepare('INSERT INTO admin_sessions (token_hash,auth_version,expires_at) VALUES (?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY))')->execute([str_repeat('e',64),str_repeat('a',64)]);
        $pdo->prepare('INSERT INTO admin_session_details (token_hash,created_at,last_seen_at,user_agent) VALUES (?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),?)')->execute([str_repeat('e',64),'Backup Fixture Browser']);
        $pdo->prepare('INSERT INTO admin_security_events (install_version,event,created_at) VALUES (?,?,UTC_TIMESTAMP())')->execute([str_repeat('a',64),'login_success']);
        $pdo->prepare('INSERT INTO admin_email_verifications (install_version,verified_email_hash,verified_at,challenge_hash,expires_at) VALUES (?,?,UTC_TIMESTAMP(),?,?)')->execute([str_repeat('a',64),str_repeat('b',64),str_repeat('c',64),time()+600]);
        $pdo->prepare('INSERT INTO qsl_password_resets (owner,install_version,auth_version,email_hash,token_hash,expires_at,requests) VALUES (?,?,?,?,?,?,3)')->execute(['root',str_repeat('a',64),str_repeat('a',64),str_repeat('b',64),str_repeat('c',64),time()+900]);
        $pdo->prepare('INSERT INTO qsl_recovery_mail (owner,kind,install_version,auth_version,email_hash,envelope,expires_at,next_attempt) VALUES (?,?,?,?,?,?,?,0)')->execute(['root','reset',str_repeat('a',64),str_repeat('a',64),str_repeat('b',64),'Fixture encrypted mail',time()+900]);
        if($database==='qsl_u_'.$a){
            // a real sign-in of the active member (password mode): it must work before the backup and be refused after the restore
            $pdo->prepare('INSERT INTO qsl_admin_accounts (install_version,password_hash,email,auth_version) VALUES (?,?,?,?)')->execute([str_repeat('a',64),$memberHash,'',str_repeat('a',64)]);
            $pdo->prepare('INSERT INTO admin_sessions (token_hash,auth_version,expires_at) VALUES (?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY))')->execute([hash('sha256',$sessionToken),str_repeat('a',64)]);
            $pdo->prepare('INSERT INTO admin_session_details (token_hash,created_at,last_seen_at,user_agent) VALUES (?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),?)')->execute([hash('sha256',$sessionToken),'Backup Fixture Member']);
        }
        $pdo->exec('ALTER TABLE qsl_cards AUTO_INCREMENT=1000');
        if($database==='qsl_u_'.$a)$pdo->exec('ALTER TABLE qsl_cards MODIFY incoming_card_received TINYINT(1) NOT NULL DEFAULT 0 AFTER updated_at');
    }
    $socket=stream_socket_server('tcp://127.0.0.1:0');$port=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);
    $server=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',$root],[['pipe','r'],['file',$temp.'/server.log','a'],['file',$temp.'/server.log','a']],$pipes,$root);
    for($i=0;$i<30;$i++){if(backup_test_http($port,'site.php')[0]===200)break;usleep(100000);}
    $signedIn=backup_test_http($port,'account-sessions.php','GET',null,$a.'.'.$sessionToken);
    backup_check($signedIn[0]===200&&in_array(true,array_column($signedIn[1]['data']['sessions']??[],'current'),true),'Member sign-in works before the backup');
    $lock=new QslOperationsLock($root,true);
    $maintenance=backup_test_http($port,'platform.php','POST',['action'=>'registration','enabled'=>true]);
    backup_check($maintenance[0]===503&&$maintenance[1]['code']==='QSL_MAINTENANCE_BUSY','HTTP maintenance rejects writes');
    backup_reject(fn()=>new QslOperationsLock($root),'QSL_MAINTENANCE_BUSY');unset($lock);
    backup_check(backup_test_http($port,'platform.php')[0]===200,'HTTP recovers after maintenance');
    $lock=new QslOperationsLock($root);backup_reject(fn()=>backup_create($root,$archive,$password),'QSL_MAINTENANCE_BUSY');unset($lock);
    backup_reject(fn()=>backup_create($root,$root.'/bad.qslbackup',$password),'BACKUP_PATH_MUST_BE_OUTSIDE_WEBROOT');
    $report=backup_create($root,$archive,$password);backup_check($report['databases']===3&&$report['rows']>=14,'Complete platform/member backup');
    $raw=file_get_contents($archive);foreach(['private_fixture_api_key','private_fixture_db_password','BACKUP_FIXTURE_SECRET',$code,$text] as $secret)backup_check(!str_contains($raw,$secret),'No plaintext in archive');
    $verified=backup_verify($archive,$password,$root);backup_check($verified['rows']===$report['rows'],'Verify row counts');
    $runtimePath=$root.'/backend/tenant-config/.vault-runtime.php';$runtimeFile=file_get_contents($runtimePath);unlink($runtimePath);
    try{backup_check(backup_verify($archive,$password,$root)['rows']===$report['rows'],'Backup independent of installed runtime key');}finally{file_put_contents($runtimePath,$runtimeFile);}
    $keyFile=$temp.'/backup-secret.txt';$cli=backup_test_cli($root,['keygen','--password-file='.$keyFile]);backup_check($cli[0]===0&&is_file($keyFile),'CLI password generation');
    $generated=backup_password($keyFile,$root);backup_check(strlen($generated)===64&&!str_contains($cli[1].$cli[2],$generated),'CLI password not exposed');
    $cli=backup_test_cli($root,['keygen','--password-file='.$keyFile]);backup_check($cli[0]===1&&str_contains($cli[2],'BACKUP_DESTINATION_EXISTS'),'CLI key overwrite refused');
    $before=backup_test_snapshot($pdo,$databases);
    $cliArchive=$temp.'/cli.qslbackup';$cli=backup_test_cli($root,['create','--file='.$cliArchive,'--password-file='.$keyFile]);backup_check($cli[0]===0,'CLI create: '.$cli[2]);
    $cli=backup_test_cli($root,['verify','--file='.$cliArchive,'--password-file='.$keyFile]);backup_check($cli[0]===0&&json_decode($cli[1],true)['databases']===3,'CLI verify');
    $cli=backup_test_cli($root,['restore','--file='.$cliArchive,'--password-file='.$keyFile]);backup_check($cli[0]===1&&str_contains($cli[2],'RESTORE_CONFIRMATION_AND_TARGET_REQUIRED'),'CLI restore requires explicit target/apply');
    backup_check(backup_test_http($port,'../cli/backup.php')[0]===404,'Backup CLI inaccessible over HTTP');
    backup_reject(fn()=>backup_verify($archive,'Wrong passphrase fixture',$root),'BACKUP_PASSWORD_OR_INTEGRITY_FAILED');
    file_put_contents($temp.'/truncated.qslbackup',substr($raw,0,-5));backup_reject(fn()=>backup_verify($temp.'/truncated.qslbackup',$password,$root),'BACKUP_TRUNCATED');
    $raw[100]=chr(ord($raw[100])^1);file_put_contents($temp.'/tampered.qslbackup',$raw);backup_reject(fn()=>backup_verify($temp.'/tampered.qslbackup',$password,$root),'BACKUP_PASSWORD_OR_INTEGRITY_FAILED');unset($raw);
    backup_reject(fn()=>backup_restore($root,$archive,$password,$db,$output),'RESTORE_DATABASE_EXISTS');backup_check(!file_exists($output),'No staging on refusal');
    backup_reject(fn()=>backup_create($root,$archive,$password),'BACKUP_DESTINATION_EXISTS');
    $traversal=$temp.'/traversal.qslbackup';backup_test_rewrite($archive,$traversal,$password,static function($record){if($record['type']==='manifest')$record['files'][0]='../escape.php';return $record;});
    backup_reject(fn()=>backup_verify($traversal,$password,$root),'BACKUP_FILE_PATH_INVALID');
    $badKey=$temp.'/bad-key.qslbackup';backup_test_rewrite($archive,$badKey,$password,static function($record){if($record['type']==='file'&&$record['path']==='backend/tenant-config/.vault-runtime.php'){$data='<?php return '.var_export(base64_encode(random_bytes(32)),true).';';$record['data']=base64_encode($data);$record['sha256']=hash('sha256',$data);}return $record;});
    backup_reject(fn()=>backup_verify($badKey,$password,$root),'VAULT_AUTHENTICATION_FAILED');
    $fk=$temp.'/bad-fk.qslbackup';$table='';$columns=[];
    backup_test_rewrite($archive,$fk,$password,static function($record) use(&$table,&$columns){if($record['type']==='table'){$table=$record['table'];$columns=array_column($record['columns'],'name');}if($record['type']==='row'&&$table==='qsl_card_images')$record['values'][array_search('card_id',$columns,true)]=base64_encode('99999');return $record;});
    foreach($databases as $database)$pdo->exec('DROP DATABASE '.backup_identifier($database));
    try{backup_restore($root,$fk,$password,$db,$output);throw new RuntimeException('Bad FK restored');}catch(PDOException $error){backup_check($error->getCode()==='23000','Unexpected restore error');}
    foreach($databases as $database){$s=$pdo->prepare('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME=?');$s->execute([$database]);backup_check($s->fetchColumn()===false,'Failed restore cleans only fresh schemas');}
    backup_check(!file_exists($output),'Failed restore cleans staging');
    $targetFile=$temp.'/restore-target.json';file_put_contents($targetFile,json_encode($db,JSON_THROW_ON_ERROR));
    $cli=backup_test_cli($root,['restore','--file='.$cliArchive,'--password-file='.$keyFile,'--target-config='.$targetFile,'--files-dir='.$output,'--apply']);
    backup_check($cli[0]===0,'CLI restore: '.$cli[2]);$result=json_decode($cli[1],true);backup_check($result['databases']===3&&$result['sessions']==='cleared','Restore report');
    // Restore deliberately drops sign-ins (their details follow by cascade), one-time verification/reset codes and queued
    // recovery mail (checked below); every other table of every schema must come back row for row.
    $after=backup_test_snapshot($pdo,$databases);$resetTables=['admin_sessions','admin_session_details','admin_email_verifications','qsl_password_resets','qsl_recovery_mail'];
    backup_check(array_keys($after)===array_keys($before)&&count($before)>=3*20,'Restored schemas have the same tables');
    $compared=0;foreach($before as $key=>$state)if(!in_array(substr($key,strpos($key,'.')+1),$resetTables,true)){backup_check($after[$key]===$state,'Table restored exactly: '.$key);$compared+=$state['rows'];}
    backup_check($compared>=3*12,'Compared tables hold the fixture rows');
    foreach($databases as $database){
        $pdo->exec('USE '.backup_identifier($database));
        backup_check($pdo->query('SELECT address FROM qsl_cards WHERE id=1')->fetchColumn()===$text,'UTF-8 address preserved');
        $pending=$pdo->query('SELECT c.status,c.sent_date FROM qsl_reply_cards r JOIN qsl_cards c ON c.id=r.card_id WHERE r.plan_id=1')->fetch();
        backup_check($pending['status']==='pending'&&$pending['sent_date']===null,'Pending status, nullable dispatch date and request/card link preserved');
        backup_check($pdo->query('SELECT image_data FROM qsl_qso_images WHERE receipt_id=1')->fetchColumn()===substr($binary,0,256),'QSO receipt image preserved');
        backup_check($pdo->query('SELECT image_data FROM qsl_eqsl_images WHERE qso_id=9 AND is_public=1')->fetchColumn()===substr($binary,0,256),'eQSL image preserved');
        backup_check($pdo->query('SELECT incoming_grid FROM qsl_qso_receipts WHERE id=1')->fetchColumn()==='PM95','QSO receipt grid preserved');
        backup_check(hash('sha256',$pdo->query('SELECT image_data FROM qsl_card_images LIMIT 1')->fetchColumn())===hash('sha256',$binary),'Binary image preserved');
        backup_check($pdo->query('SELECT body_zh FROM qsl_notification_settings WHERE id=1 AND enabled=1')->fetchColumn()===$noticeBody,'Notification template preserved');
        backup_check($pdo->query("SELECT body FROM qsl_notification_translations WHERE language='ja'")->fetchColumn()===$jaBody,'Template translation preserved');
        $options=$pdo->query("SELECT bilingual,mail_enabled,mail_texts,mail_delay_days FROM qsl_mail_template_options WHERE kind='request_received'")->fetch(PDO::FETCH_ASSOC);
        backup_check((int)$options['bilingual']===1&&(int)$options['mail_enabled']===0&&(int)$options['mail_delay_days']===3&&json_decode($options['mail_texts'],true)===$mailTexts,'Mail template settings preserved');
        backup_check($pdo->query("SELECT body FROM qsl_card_notifications WHERE card_id=1 AND status='draft'")->fetchColumn()===$text,'Queued card notice preserved');
        backup_check((int)$pdo->query('SELECT COUNT(*) FROM admin_sessions')->fetchColumn()===0,'Sessions invalidated');
        backup_check((int)$pdo->query('SELECT COUNT(*) FROM admin_session_details')->fetchColumn()===0,'Session metadata not cleared');
        backup_check((int)$pdo->query('SELECT COUNT(*) FROM admin_security_events')->fetchColumn()===1,'Security history not restored');
        $verification=$pdo->query('SELECT * FROM admin_email_verifications')->fetch(PDO::FETCH_ASSOC);
        backup_check($verification['challenge_hash']===null&&(int)$verification['expires_at']===0,'Restored verification code survived');
        backup_check($verification['verified_email_hash']===str_repeat('b',64)&&$verification['verified_at']!==null,'Verified email not preserved');
        $reset=$pdo->query('SELECT * FROM qsl_password_resets')->fetch(PDO::FETCH_ASSOC);
        backup_check($reset['token_hash']===null&&(int)$reset['expires_at']===0&&(int)$reset['requests']===3,'Restored reset token or lost limits');
        backup_check((int)$pdo->query('SELECT COUNT(*) FROM qsl_recovery_mail')->fetchColumn()===0,'Restored mail queue survived');
        $s=$pdo->prepare("SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME='qsl_cards'");$s->execute([$database]);backup_check((int)$s->fetchColumn()===1000,'Auto increment preserved');
    }
    $pdo->exec('USE '.backup_identifier($name));backup_check(vault_open('tracking:settings',$pdo->query('SELECT secret FROM qsl_tracking_settings WHERE id=1')->fetchColumn(),$output)===$sealed,'Restored service keys decrypt');
    // the running site now reads the restored schemas: the sign-in from before the backup is refused, a new one works
    backup_check(backup_test_http($port,'account-sessions.php','GET',null,$a.'.'.$sessionToken)[0]===401,'Sign-in from before the backup refused after restore');
    $pdo->exec('USE '.backup_identifier('qsl_u_'.$a));$freshToken=bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO admin_sessions (token_hash,auth_version,expires_at) VALUES (?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 1 DAY))')->execute([hash('sha256',$freshToken),str_repeat('a',64)]);
    backup_check(backup_test_http($port,'account-sessions.php','GET',null,$a.'.'.$freshToken)[0]===200,'New sign-in works after restore');
    $pdo->exec('USE '.backup_identifier($name));
    foreach(backup_files($root) as $file=>$bytes)backup_check(file_get_contents($output.'/'.$file)===$bytes,'Configuration exact round trip');
    backup_check((int)$pdo->query("SELECT COUNT(*) FROM qsl_platform_users WHERE status='deleted'")->fetchColumn()===1,'Deleted account retained');
    backup_reject(fn()=>backup_restore($root,$archive,$password,$db,$output),'BACKUP_DESTINATION_EXISTS');
    echo "PASS: 3 schemas including deleted/pending accounts, multi-MB binary images, UTF-8, encrypted config/invites, independent encryption, passwords/tamper/truncation/path rejection, maintenance write exclusion, existing-target refusal, failed-restore cleanup, counters, mail templates, table-by-table equality of every schema, session invalidation (old sign-in refused over HTTP) and credential recovery. Local fixtures only.\n";
} finally {
    if(is_resource($server)){proc_terminate($server);proc_close($server);}
    foreach($databases as $database)if($database===$name||preg_match('/^qsl_u_[a-f0-9]{32}$/D',$database))$pdo->exec('DROP DATABASE IF EXISTS '.backup_identifier($database));
    if(is_dir($temp)&&backup_inside(realpath($temp),realpath(sys_get_temp_dir()))&&str_starts_with(basename($temp),'qsl_backup_test_')){
        foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $file){if($file->isDir())rmdir($file->getPathname());else{@chmod($file->getPathname(),0600);unlink($file->getPathname());}}rmdir($temp);
    }
}
