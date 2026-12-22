<?php
declare(strict_types=1);
function platform_check(bool $ok,string $message): void {if(!$ok)throw new RuntimeException($message);}
$name='qsl_platform_test_'.bin2hex(random_bytes(5));$root=sys_get_temp_dir().'/'.$name;$server=null;
$pdo=new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4',getenv('QSL_TEST_DB_USER')?:'root',getenv('QSL_TEST_DB_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function platform_http(string $path,?array $data=null,string $token='root-fixture',string $method='GET'): array {
 global $port;$curl=curl_init('http://127.0.0.1:'.$port.'/public/api/'.$path);curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>['Content-Type: application/json','X-Admin-Token: '.$token]]);if($data!==null)curl_setopt($curl,CURLOPT_POSTFIELDS,json_encode($data));$body=curl_exec($curl);$code=curl_getinfo($curl,CURLINFO_HTTP_CODE);curl_close($curl);return [$code,json_decode((string)$body,true),$body];
}
try {
 $pdo->exec('CREATE DATABASE `'.$name.'` CHARACTER SET utf8mb4');
 foreach(['public/api','backend/lib','database'] as $dir)mkdir($root.'/'.$dir,0700,true);
 require __DIR__.'/vault-fixture.php';copy_vault_fixture($root);
 foreach(['public/api','backend/lib','database'] as $dir)foreach(glob(__DIR__.'/../'.$dir.'/*') as $file)if(is_file($file))copy($file,$root.'/'.$dir.'/'.basename($file));
 $config=['db'=>['host'=>'127.0.0.1','port'=>3306,'database'=>$name,'username'=>getenv('QSL_TEST_DB_USER')?:'root','password'=>getenv('QSL_TEST_DB_PASSWORD')?:''],'app'=>['admin_token'=>'root-fixture','admin_username'=>'rootadmin'],'mail'=>['enabled'=>false]];
 file_put_contents($root.'/backend/config.php','<?php return '.var_export($config,true).';');
 file_put_contents($root.'/backend/tenant-config/.vault-runtime.php','<?php return '.var_export(base64_encode(random_bytes(32)),true).';');
 $socket=stream_socket_server('tcp://127.0.0.1:0');$port=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);
 $server=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',$root],[['pipe','r'],['file',$root.'/server.log','a'],['file',$root.'/server.log','a']],$pipes,$root);
 for($i=0;$i<150;$i++){if(platform_http('platform.php')[0]===200)break;usleep(100000);}
 platform_check(platform_http('platform.php',null,'bad')[0]===401,'Unauthenticated platform access');
 platform_check(platform_http('site.php?session=1',null,'')[0]===401,'Anonymous session probe accepted');
 platform_check(platform_http('site.php?session=1',null,'bad')[0]===401,'Invalid session probe accepted');
 // the site's own station; its call sign always means this site
 require __DIR__.'/log-fixture.php';$pdo->exec('USE `'.$name.'`');fixture_station($pdo,1,'BA0ROOT');
 platform_check(platform_http('site.php?session=1')[1]['data']['authenticated']===true,'Root session probe failed');
 $account=['username'=>'member_a','password'=>'FixturePassword!123','email'=>'a@example.test','callsign'=>'VR2ABC'];
 foreach(['abcdef1','abcdefghijkl','12345678'] as $weak){$bad=array_replace($account,['password'=>$weak]);platform_check(platform_http('platform.php',['action'=>'create']+$bad,'root-fixture','POST')[0]===422,'Weak admin-created password accepted');platform_check(platform_http('register.php',$bad,'','POST')[0]===422,'Weak registration password accepted');}
 $pdo->exec('DELETE FROM `'.$name.'`.qsl_oqrs_rate_limits');
 $a=platform_http('platform.php',['action'=>'create']+$account,'root-fixture','POST');platform_check($a[0]===201,'Create A: '.$a[2]);$aId=$a[1]['data']['id'];
 $account['username']='member_b';$b=platform_http('platform.php',['action'=>'create']+$account,'root-fixture','POST');platform_check($b[0]===201,'Create B');$bId=$b[1]['data']['id'];
 $login=platform_http('auth.php',['username'=>'member_a','password'=>$account['password']],'','POST');platform_check($login[0]===200,'Login A: '.$login[2]);$aToken=$login[1]['data']['token'];
 $bToken=platform_http('auth.php',$account,'','POST')[1]['data']['token'];
 // Web SMTP settings are site-wide: root only, password never returned.
 $anon=platform_http('mail-settings.php',null,'');platform_check($anon[0]===401,'Mail settings readable without login: '.$anon[0].' '.$anon[2]);
 platform_check(platform_http('mail-settings.php',null,$aToken)[0]===403&&platform_http('mail-settings.php',['enabled'=>false,'transport'=>'mail','from_address'=>'','from_name'=>'Member','reply_to'=>'','timeout'=>15],$aToken,'PUT')[0]===403,'Member could read or change site mail server');
 $mailRead=platform_http('mail-settings.php',null,'root-fixture');platform_check($mailRead[0]===200&&!array_key_exists('password',$mailRead[1]['data']),'Root mail settings read/redaction: '.$mailRead[2]);
 $mailSave=platform_http('mail-settings.php',['enabled'=>false,'transport'=>'mail','from_address'=>'','from_name'=>'Fixture Station','reply_to'=>'','timeout'=>20],'root-fixture','PUT');platform_check($mailSave[0]===200,'Root mail settings save: '.$mailSave[2]);
 $mailAfter=platform_http('mail-settings.php',null,'root-fixture')[1]['data'];platform_check($mailAfter['from_name']==='Fixture Station'&&$mailAfter['timeout']===20&&$mailAfter['transport']==='mail','Saved mail settings visible on next request');
 platform_check(platform_http('mail-settings.php',['enabled'=>true,'transport'=>'smtp','host'=>'smtp.example.test','port'=>587,'encryption'=>'tls','auth'=>true,'username'=>'u@example.test','password'=>'','from_address'=>'s@example.test','from_name'=>'S','reply_to'=>'','timeout'=>15],'root-fixture','PUT')[0]===422,'New SMTP destination without password accepted');
 $mailAudit=$pdo->query("SELECT details FROM `".$name."`.qsl_business_audit WHERE action='settings_mail' ORDER BY id DESC LIMIT 1")->fetchColumn();platform_check($mailAudit&&in_array('from_name',json_decode($mailAudit,true)['fields'],true),'Mail settings change audited');
 $otherA=platform_http('auth.php',['username'=>'member_a','password'=>$account['password']],'','POST')[1]['data']['token'];
 $revoke=['action'=>'revoke_others','current_password'=>$account['password']];
 $bSessions=platform_http('account-sessions.php',null,$bToken);
 $aEvents=platform_http('security-events.php?tenant='.$bId,null,$aToken);
 $bEvents=platform_http('security-events.php',null,$bToken);
 platform_check($aEvents[0]===200&&count($aEvents[1]['data']['events'])===2,'Security records selected wrong account');
 platform_check($bEvents[0]===200&&count($bEvents[1]['data']['events'])===1,'Security records crossed tenant boundary');
 $stmt=$pdo->prepare('SELECT database_name,install_version FROM `'.$name.'`.qsl_platform_users WHERE id=?');$stmt->execute([$aId]);$verifyOwner=$stmt->fetch();
 $verificationCode=sprintf('%06d',random_int(0,999999));   // six digits, like the mailed codes
 $pdo->prepare('INSERT INTO `'.$verifyOwner['database_name'].'`.admin_email_verifications (install_version,challenge_email_hash,challenge_auth_version,challenge_hash,expires_at) VALUES (?,?,?,?,?)')
     ->execute([$verifyOwner['install_version'],hash('sha256','a@example.test'),$verifyOwner['install_version'],hash('sha256',$verificationCode),time()+600]);
 platform_check(platform_http('email-verification.php',['action'=>'confirm','code'=>$verificationCode],$bToken,'POST')[0]===422,'Cross-tenant email code accepted');
 $verified=platform_http('email-verification.php?tenant='.$bId,['action'=>'confirm','code'=>$verificationCode,'tenant_id'=>$bId],$aToken,'POST');
 platform_check($verified[0]===200&&$verified[1]['data']['verified'],'Email verification chose wrong tenant');
 platform_check(platform_http('email-verification.php',null,$bToken)[1]['data']['verified']===false,'Email verification leaked across tenants');
 platform_check(platform_http('email-verification.php',null,'root-fixture')[0]===409,'Static token email verification allowed');
 platform_check($bSessions[0]===200&&count($bSessions[1]['data']['sessions'])===1,'Member session listing failed');
 $single=['action'=>'revoke_session','current_password'=>$account['password'],'session_id'=>$bSessions[1]['data']['sessions'][0]['id']];
 platform_check(platform_http('account-security.php',$single,$aToken,'POST')[0]===422,'Cross-account session reference accepted');
 platform_check(platform_http('account-security.php',$revoke,'root-fixture','POST')[0]===409,'Static token revoked password sessions');
 $revoked=platform_http('account-security.php?tenant='.$bId,$revoke+['tenant_id'=>$bId],$aToken,'POST');
 platform_check($revoked[0]===200&&$revoked[1]['data']['revoked_sessions']===1,'Member session revocation failed');
 platform_check(platform_http('account.php',null,$aToken)[0]===200,'Revoked current member session');
 platform_check(platform_http('account.php',null,$otherA)[0]===401,'Other member A session survived');
 platform_check(platform_http('account.php',null,$bToken)[0]===200,'Revocation crossed account boundary');
 platform_check(strpos($aToken,$aId.'.')===0,'Session lacks tenant prefix');
 $session=platform_http('site.php?session=1&tenant='.$bId,null,$aToken);
 platform_check($session[0]===200&&$session[1]['data']['authenticated']===true&&$session[1]['data']['tenant_id']===$aId,'Session probe mixed viewer and public tenant');
 platform_check(platform_http('site.php?tenant='.$aId,null,'')[1]['data']['authenticated']===false,'Public tenant declared authenticated');
 platform_check(platform_http('appearance.php',null,'')[0]===401,'Anonymous footer write access');
 $footer=['copyright_text'=>'Copyright Fixture A','icp_number'=>'ICP Fixture','police_number'=>'','police_url'=>''];
 // the footer is one for the whole site: the system administrator sets it, members show it and cannot change it
 platform_check(platform_http('appearance.php',$footer,$aToken,'PUT')[0]===403&&platform_http('appearance.php',null,$bToken)[0]===403,'Member could change the site footer');
 platform_check(platform_http('appearance.php',$footer,'root-fixture','PUT')[0]===200,'Save site footer');
 platform_check(platform_http('site.php?tenant='.$aId,null,'')[1]['data']['footer']['copyright_text']===$footer['copyright_text'],'Member pages show the site footer');
 // request box for other sites: a malformed ?station= is refused before any lookup; a member's call sign is shown
 $widget=platform_http('widget.php?station='.rawurlencode('<b>x'),null,'');platform_check($widget[0]===404,'Malformed widget station accepted: '.$widget[0]);
 $widget=platform_http('widget.php?station=VR2ABC',null,'');platform_check($widget[0]===200&&str_contains($widget[2],'VR2ABC'),'Member widget station: '.$widget[0]);
 platform_check(platform_http('appearance.php',$footer+['powered_by'=>'Other'],'root-fixture','PUT')[0]===422,'Fixed footer credit editable');
 $invalidFooter=$footer;$invalidFooter['police_url']='javascript:alert(1)';
 platform_check(platform_http('appearance.php',$invalidFooter,'root-fixture','PUT')[0]===422,'Unsafe footer URL accepted');
 $invalidFooter['police_url']='https://example.test/';platform_check(platform_http('appearance.php',$invalidFooter,'root-fixture','PUT')[0]===422,'Unofficial footer URL accepted');
 $invalidFooter['police_url']='https://beian.mps.gov.cn/#/query/webSearch';platform_check(platform_http('appearance.php',$invalidFooter,'root-fixture','PUT')[0]===200,'Official footer URL rejected');
 platform_check(platform_http('platform.php',['action'=>'registration','enabled'=>true],$aToken,'POST')[0]===403,'Member escalated to root');
 platform_check(platform_http('platform.php',['action'=>'invite'],$aToken,'POST')[0]===403,'Ordinary member invited');
 $card=platform_http('cards.php',['call_sign'=>'VR2ABC','address'=>'Private address','sent_date'=>'2026-01-01'],$aToken,'POST');platform_check($card[0]===201,'Create private card: '.$card[2]);$card=$card[1]['data'];
 platform_check($card['tenant_id']===$aId,'Missing QR tenant');
 platform_check(platform_http('cards.php',null,$bToken)[1]['data']===[],'Cross-tenant list leak');
 platform_check(platform_http('cards.php?id='.$card['id'],null,$bToken)[0]===404,'Cross-tenant card ID leak');
 platform_check(platform_http('cards.php?tenant='.$aId,null,$bToken)[1]['data']===[],'Forged tenant query changed authenticated context');
 platform_check(platform_http('shipments.php?tenant='.$aId,null,$bToken)[1]['data']['cards']===[],'Unified shipment list crossed tenant boundary');
 platform_check(platform_http('notifications.php?action=status&card_ids='.$card['id'].'&tenant='.$aId,null,$bToken)[1]['data']['rows']===[],'Mail status crossed tenant boundary');
 platform_check(platform_http('shipments.php',null,$aToken)[1]['data']['cards'][0]['tenant_id']===$aId,'Unified member QR must retain tenant routing');
 platform_check(platform_http('shipments.php',['action'=>'prepare','plans'=>[['id'=>1,'revision'=>1]]],$bToken,'POST')[0]===409,'A member can prepare another account\'s request');
 $schemaA='qsl_u_'.$aId;
 $pdo->exec("INSERT INTO `".$schemaA."`.qsl_qso_receipts(source,remote_source,qso_id,call_sign,qso_time,station_id,received,incoming_received_at,incoming_grid) VALUES(REPEAT('a',64),REPEAT('b',64),7,'VR2ABC','2026-01-01',1,1,'2026-01-02','OM89')");
 $pdo->exec("INSERT INTO `".$schemaA."`.qsl_qso_images(receipt_id,image_data,thumbnail,width,height) VALUES(1,'private-qso-photo','private-qso-thumb',1,1)");
 platform_check(platform_http('received.php',null,$aToken)[1]['data']['cards'][0]['kind']==='qso','Member QSO gallery missing');
 platform_check(platform_http('received.php?tenant='.$aId,null,$bToken)[1]['data']['cards']===[],'QSO gallery crossed tenant boundary');
 platform_check(platform_http('card-images.php?id=qso:1',null,$aToken)[2]==='private-qso-photo','Member QSO image unavailable');
 platform_check(platform_http('card-images.php?id=qso:1&tenant='.$aId,null,$bToken)[0]===404,'QSO photo crossed tenant boundary');
 platform_check(platform_http('card-images.php?id=qso:1',null,$bToken,'DELETE')[1]['data']['deleted']===false,'Cross-member QSO photo deleted');
 platform_http('platform.php',['action'=>'permissions','id'=>$aId,'permissions'=>['gallery'=>false]],'root-fixture','POST');
 platform_check(platform_http('card-images.php?id=qso:1',null,$aToken)[0]===403,'Disabled gallery still serves QSO image');
 platform_http('platform.php',['action'=>'permissions','id'=>$aId,'permissions'=>['gallery'=>true]],'root-fixture','POST');
 platform_check(platform_http('cards.php',null,$bId.'.'.substr($aToken,33))[0]===401,'Token prefix forgery accepted');
 $public='public.php?token='.$card['public_token'];
 platform_check(platform_http($public.'&tenant='.$aId,null,'')[0]===200,'Public QR route failed');
 platform_check(platform_http($public.'&tenant='.$bId,null,'')[0]===404,'Public QR cross-tenant leak');
 platform_check(platform_http($public,null,'')[0]===404,'Tenant card leaked via legacy public route');
 platform_http('settings.php',['return_address'=>'Owner A'],$aToken,'PUT');
 platform_check(platform_http('settings.php',null,$bToken)[1]['data']['return_address']==='','Shared address leaked');
 // the registered call sign is the member's first station; requests are open until the member closes them
 platform_check(array_column(platform_http('oqrs.php',null,$aToken)[1]['data']['stations'],'station_callsign')===['VR2ABC'],'Member request page has the member\'s own station only');
 platform_check(platform_http('site.php',null,$aToken)[1]['data']['log_available']===true,'Member log available');
 // visitor pages by station call sign: the member whose call sign it is, the site's own call sign = the site itself
 platform_check(platform_http('site.php?station=vr2abc',null,'')[1]['data']['tenant_id']===$aId,'Station call sign did not find the member');
 platform_check(platform_http('site.php?station=BA0ROOT',null,'')[1]['data']['tenant_id']===null,'Own call sign did not mean this site');
 platform_check(platform_http('site.php?station=NOBODY9',null,'')[1]['data']['tenant_id']===null,'Unknown call sign should fall back to this site');
 platform_check(platform_http('site.php?station='.urlencode("x' or 1"),null,'')[0]===404,'Invalid station accepted');
 // the request page's station list: public, call signs only, the site's own station first, members with an open station
 [$ds,$dBody,$dRaw]=platform_http('oqrs.php?action=directory',null,'');
 platform_check($ds===200&&array_column($dBody['data']['stations']??[],'callsign')===['BA0ROOT','VR2ABC'],'Station list: '.$dRaw);
 platform_check(!preg_match('/'.$aId.'|'.$bId.'|member_a|example\.test|private/',$dRaw),'Station list leaks account ids or settings');
 // a member's log is the member's own: neither the other member nor the site itself sees it
 $station=(int)platform_http('stations.php',null,$aToken)[1]['data']['stations'][0]['id'];
 $made=platform_http('qso-log.php',['action'=>'create','qso'=>['station_id'=>$station,'call'=>'JA1ABC','time_on'=>'2026-01-02 03:04','band'=>'20m','mode'=>'FT8']],$aToken,'POST');platform_check($made[0]===200,'Member adds a QSO: '.$made[2]);
 foreach([[$aToken,1],[$bToken,0],['root-fixture',0]] as [$who,$count]){$page=platform_http('logbook.php?keyword=JA1ABC',null,$who);platform_check($page[0]===200&&(int)($page[1]['data']['meta']['total']??-1)===$count,'Log separated per account: '.substr($page[2],0,300));}
 platform_check(platform_http('stations.php',null,$bToken)[0]===200&&platform_http('stations.php',null,'bad')[0]===401,'Stations need the account\'s own sign-in');
 platform_http('platform.php',['action'=>'permissions','id'=>$aId,'permissions'=>['log'=>false]],'root-fixture','POST');
 platform_check(platform_http('logbook.php',null,$aToken)[0]===403&&platform_http('stations.php',null,$aToken)[0]===403&&platform_http('site.php',null,$aToken)[1]['data']['log_available']===false,'Log switched off for a member');
 platform_http('platform.php',['action'=>'permissions','id'=>$aId,'permissions'=>['log'=>true]],'root-fixture','POST');
 platform_http('platform.php',['action'=>'grant_invite','id'=>$aId,'enabled'=>true],'root-fixture','POST');
 $invite=platform_http('platform.php',['action'=>'invite'],$aToken,'POST');platform_check($invite[0]===201,'Authorized invitation failed');$code=$invite[1]['data']['code'];
 $account['username']='invited';$account['invite']=$code;$account['password']='1234567!';
 $registered=platform_http('register.php',$account,'','POST');platform_check($registered[0]===201&&$registered[1]['data']['status']==='active','Invite did not bypass review: '.$registered[2]);
 $account['username']='reuse';platform_check(platform_http('register.php',$account,'','POST')[0]===422,'Invite replay accepted');
 platform_http('platform.php',['action'=>'registration','enabled'=>true],'root-fixture','POST');
 unset($account['invite']);$account['username']='pending_member';$pending=platform_http('register.php',$account,'','POST');platform_check($pending[1]['data']['status']==='pending','Public registration bypassed review');
 platform_check(platform_http('auth.php',$account,'','POST')[0]===403,'Pending member logged in');
 // Banning a never-provisioned registrant and lifting the ban must return it to review, not leave it stuck.
 platform_check(platform_http('platform.php',['action'=>'ban','id'=>$pending[1]['data']['id']],'root-fixture','POST')[0]===200,'Pending registrant ban failed');
 platform_check(platform_http('auth.php',$account,'','POST')[0]===403,'Banned registrant logged in');
 platform_check(platform_http('platform.php',['action'=>'enable','id'=>$pending[1]['data']['id']],'root-fixture','POST')[0]===200,'Lifting ban on unprovisioned registrant failed');
 platform_http('platform.php',['action'=>'approve','id'=>$pending[1]['data']['id']],'root-fixture','POST');platform_check(platform_http('auth.php',$account,'','POST')[0]===200,'Approved member could not log in');
 $invite=platform_http('platform.php',['action'=>'invite'],$aToken,'POST')[1]['data']['code'];
 platform_http('platform.php',['action'=>'grant_invite','id'=>$aId,'enabled'=>false],'root-fixture','POST');
 $account['username']='revoked';$account['invite']=$invite;platform_check(platform_http('register.php',$account,'','POST')[0]===422,'Revoked issuer invite accepted');
 platform_http('platform.php',['action'=>'disable','id'=>$aId],'root-fixture','POST');platform_check(platform_http('cards.php',null,$aToken)[0]===403,'Disabled user kept access');
 platform_check(platform_http('site.php?session=1',null,$aToken)[0]===403,'Disabled session probe accepted');
 platform_http('platform.php',['action'=>'enable','id'=>$aId],'root-fixture','POST');platform_check(platform_http('cards.php',null,$aToken)[0]===401,'Reenabled account resurrected session');
 platform_check(platform_http('site.php?session=1',null,$aToken)[0]===401,'Revoked session probe accepted');
 $list=platform_http('platform.php')[1]['data'];
 platform_check(count($list['invites'])===2 && $list['invites'][0]['code']!==null,'Admin invite visibility/decryption');
 $used=array_values(array_filter($list['invites'],fn($i)=>$i['used_by']))[0];
 platform_check($used['issuer_name']==='member_a' && $used['recipient_callsign']==='VR2ABC','Invite attribution missing');
 platform_check(platform_http('platform.php',['action'=>'delete_invite','token_hash'=>$used['token_hash']],$bToken,'POST')[0]===403,'Other member deleted invite');
 platform_check(platform_http('platform.php',['action'=>'permissions','id'=>$bId,'permissions'=>['cards'=>false]],$bToken,'POST')[0]===403,'Member changed permissions');
 platform_http('platform.php',['action'=>'permissions','id'=>$bId,'permissions'=>['cards'=>false]],'root-fixture','POST');
 platform_check(platform_http('cards.php',null,$bToken)[0]===403,'Disabled feature allowed');
 platform_check(platform_http('shipments.php',null,$bToken)[0]===403,'Disabled shipment feature allowed');
 platform_check(platform_http('account.php',null,$bToken)[0]===200,'Feature switch blocked entire account');
 platform_http('platform.php',['action'=>'permissions','id'=>$bId,'permissions'=>['cards'=>true]],'root-fixture','POST');
 $new=platform_http('platform.php',['action'=>'invite'],'root-fixture','POST')[1]['data']['code'];$hash=hash('sha256',$new);
 platform_http('platform.php',['action'=>'invite_policy','enabled'=>false,'days'=>2],'root-fixture','POST');
 $account['username']='paused_invite';$account['invite']=$new;
 $pdo->exec('DELETE FROM `'.$name.'`.qsl_oqrs_rate_limits');
 platform_check(platform_http('register.php',$account,'','POST')[0]===422,'Global invitation stop bypassed');
 platform_http('platform.php',['action'=>'invite_policy','enabled'=>true,'days'=>2],'root-fixture','POST');
 platform_http('platform.php',['action'=>'ban_invite','token_hash'=>$hash],'root-fixture','POST');
 platform_check(platform_http('register.php',$account,'','POST')[0]===422,'Banned invite used');
 platform_http('platform.php',['action'=>'unban_invite','token_hash'=>$hash],'root-fixture','POST');
 platform_check(platform_http('platform.php',['action'=>'invite_expiry','token_hash'=>$hash,'expires_at'=>gmdate('Y-m-d\TH:i',time()+86400)],'root-fixture','POST')[0]===200,'Expiry update failed');
 platform_http('platform.php',['action'=>'delete_invite','token_hash'=>$hash],'root-fixture','POST');
 platform_check(platform_http('register.php',$account,'','POST')[0]===422,'Deleted invite used');
 platform_check(platform_http('platform.php',['action'=>'ban','id'=>$bId,'until'=>gmdate('Y-m-d\TH:i',time()+86400)],'root-fixture','POST')[0]===200,'Temporary ban failed');
 platform_check(platform_http('cards.php',null,$bToken)[0]===403,'Banned user kept access');
 $pdo->exec("UPDATE `".$name."`.qsl_platform_users SET ban_until=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE) WHERE id='".$bId."'");
 platform_check(platform_http('cards.php',null,$bToken)[0]===401,'Ban expiry revived old session');
 platform_check(platform_http('auth.php',['username'=>'member_b','password'=>'FixturePassword!123'],'','POST')[0]===200,'Expired ban did not lift');
 platform_check(platform_http('platform.php',['action'=>'delete_user','id'=>$bId,'confirm_username'=>'wrong'],'root-fixture','POST')[0]===422,'Deletion confirmation ignored');
 platform_check(platform_http('platform.php',['action'=>'delete_user','id'=>$bId,'confirm_username'=>'member_b'],'root-fixture','POST')[0]===200,'Delete user failed');
 platform_check(platform_http('auth.php',['username'=>'member_b','password'=>'FixturePassword!123'],'','POST')[0]===403,'Deleted account logged in');
 platform_check(platform_http('platform.php',['action'=>'enable','id'=>$bId],'root-fixture','POST')[0]===422,'Deleted account restored');
 platform_check(platform_http('platform-audit.php',null,'')[0]===401,'Anonymous audit access');
 $freshA=platform_http('auth.php',['username'=>'member_a','password'=>'FixturePassword!123'],'','POST')[1]['data']['token'];
 platform_check(platform_http('platform-audit.php',null,$freshA)[0]===403,'Member read platform audit');
 platform_check(platform_http('platform-audit.php?tenant='.$aId,null,$freshA)[0]===403,'Tenant audit bypass');
 platform_check(platform_http('platform-audit.php',[],'root-fixture','POST')[0]===405,'Audit write endpoint accepted');
 foreach(['action=unknown','action[]=ban','user=invalid','before=-1','before=1%20OR%201=1'] as $invalid)platform_check(platform_http('platform-audit.php?'.$invalid)[0]===422,'Audit filter accepted: '.$invalid);
 $audit=platform_http('platform-audit.php');platform_check($audit[0]===200,'Audit endpoint failed');
 $allAudit=$pdo->query('SELECT * FROM `'.$name.'`.qsl_platform_audit ORDER BY id')->fetchAll();
 $actions=array_column($allAudit,'action');
 platform_check(count(array_filter($actions,fn($action)=>$action==='ban_expired'))===1,'Ban expiry audit missing or duplicated');
 foreach(['create','register','approve','invite','use_invite','invite_policy','registration','ban','delete_user','permissions','grant_invite','enable','disable','invite_expiry','ban_invite','unban_invite','delete_invite'] as $expected)platform_check(in_array($expected,$actions,true),'Missing audit action: '.$expected);
 $serialized=json_encode($allAudit);
 foreach(['FixturePassword!123','root-fixture',$code,$new,$aToken,$bToken] as $secret)platform_check(!str_contains($serialized,$secret),'Secret in audit');
 $filter=platform_http('platform-audit.php?action=permissions&user='.$aId)[1]['data'];platform_check(count($filter['items'])===4&&array_unique(array_column($filter['items'],'actor'))===['root'],'Only authorized switches (gallery, log) should be audited');
 $deleted=platform_http('platform-audit.php?action=delete_user&user='.$bId)[1]['data']['items'];
 platform_check(count($deleted)===1&&$deleted[0]['target_name']==='member_b','Deleted account lost audit or rejected operation audited');
 $count=count($allAudit);
 $pdo->exec("CREATE TRIGGER `".$name."`.audit_reject BEFORE INSERT ON `".$name."`.qsl_platform_audit FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture failure'");
 platform_check(platform_http('platform.php',['action'=>'permissions','id'=>$aId,'permissions'=>['cards'=>false]],'root-fixture','POST')[0]===503,'Audit failure did not fail operation');
 $pdo->exec('DROP TRIGGER `'.$name.'`.audit_reject');
 $aRow=$pdo->query("SELECT permissions FROM `".$name."`.qsl_platform_users WHERE id='".$aId."'")->fetchColumn();
 platform_check((json_decode($aRow?:'{}',true)['cards']??true)===true,'Audit failure did not roll back permissions');
 platform_check((int)$pdo->query('SELECT COUNT(*) FROM `'.$name.'`.qsl_platform_audit')->fetchColumn()===$count,'Failed transaction left audit');
 $fixture=$pdo->prepare('INSERT INTO `'.$name.'`.qsl_platform_audit (actor,action,target,details,created_at) VALUES (?,?,?,?,UTC_TIMESTAMP())');
 for($i=0;$i<55;$i++)$fixture->execute(['root','permissions',$aId,'{"permissions":{"cards":true}}']);
 $page1=platform_http('platform-audit.php?action=permissions&user='.$aId)[1]['data'];
 platform_check(count($page1['items'])===50&&$page1['next_before']!==null,'Audit page size/cursor');
 $fixture->execute(['root','permissions',$aId,'{"permissions":{"cards":true}}']);
 $page2=platform_http('platform-audit.php?action=permissions&user='.$aId.'&before='.$page1['next_before'])[1]['data'];
 platform_check(count($page2['items'])===9&&$page2['next_before']===null,'Concurrent insert disturbed cursor page');
 platform_check(!array_intersect(array_column($page1['items'],'id'),array_column($page2['items'],'id')),'Audit repeated items');
 echo "PASS: audit permissions, secret exclusion, action coverage, rollback on audit failure, deleted account attribution, keyset pagination with concurrent insert.\n";
 echo "PASS: tenant isolation, invitations/bans/permissions, a log and stations per account, feature gating. Local fixtures only.\n";
} catch(Throwable $e) {echo file_get_contents($root.'/server.log');throw $e;} finally {
 if(is_resource($server)){proc_terminate($server);proc_close($server);}
 try {foreach($pdo->query('SELECT id FROM `'.$name.'`.qsl_platform_users') as $row)if(preg_match('/^[a-f0-9]{32}$/D',$row['id']))$pdo->exec('DROP DATABASE IF EXISTS `qsl_u_'.$row['id'].'`');}catch(Throwable $e){}
 $pdo->exec('DROP DATABASE IF EXISTS `'.$name.'`');
 if(is_dir($root)&&strpos(realpath($root),realpath(sys_get_temp_dir()).DIRECTORY_SEPARATOR.'qsl_platform_test_')===0){foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST)as$item)$item->isDir()?rmdir($item->getPathname()):unlink($item->getPathname());rmdir($root);}
}
