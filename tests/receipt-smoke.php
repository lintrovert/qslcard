<?php
declare(strict_types=1);
require __DIR__.'/../backend/lib/wavelog-receipt.php';
$checks=0;
function verify(bool $ok,string $message): void {global $checks;$checks++;if(!$ok)throw new RuntimeException($message);}
function rejected(callable $fn,string $label): void {try{$fn();}catch(InvalidArgumentException $e){verify(true,$label);return;}throw new RuntimeException('Accepted: '.$label);}
$name='qsl_receipt_test_'.bin2hex(random_bytes(6));$localName=$name.'_local';
$root=sys_get_temp_dir().'/'.$name;$server=null;
$user=getenv('QSL_TEST_DB_USER')?:'root';$pass=getenv('QSL_TEST_DB_PASSWORD')?:'';
$pdo=new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4',$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
function request_test(string $path,?array $data=null,bool $admin=false,?string $file=null,?string $method=null): array {
    global $port;
    $c=curl_init('http://127.0.0.1:'.$port.'/public/api/'.$path);
    $headers=$admin?['X-Admin-Token: isolated-test-token']:[];
    if($file!==null)$body=['data'=>json_encode($data),str_starts_with($path,'card-images.php')?'image':(preg_match('/^(cards-bulk|qso-log)\.php/',$path)?'csv':'proof')=>new CURLFile($file,'image/png','proof.png')];
    else {$body=$data===null?null:json_encode($data);$headers[]='Content-Type: application/json';}
    curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_HTTPHEADER=>$headers]);
    if($body!==null)curl_setopt($c,CURLOPT_POSTFIELDS,$body);
    if($method!==null)curl_setopt($c,CURLOPT_CUSTOMREQUEST,$method);
    $raw=curl_exec($c);$status=curl_getinfo($c,CURLINFO_HTTP_CODE);curl_close($c);
    return [$status,json_decode((string)$raw,true),$raw];
}
function clear_limit(): void {global $pdo,$localName;$pdo->exec('DELETE FROM `'.$localName.'`.qsl_oqrs_rate_limits');}
try {
    $pdo->exec('CREATE DATABASE `'.$name.'` CHARACTER SET utf8mb4');$pdo->exec('CREATE DATABASE `'.$localName.'` CHARACTER SET utf8mb4');$pdo->exec('USE `'.$name.'`');
    $pdo->exec('CREATE TABLE station_profile(station_id INT PRIMARY KEY,station_callsign VARCHAR(32),oqrs TINYINT)');
    $pdo->exec("INSERT INTO station_profile VALUES(1,'OWNER',1),(2,'OTHER',1),(3,'CLOSED',0)");
    $pdo->exec('CREATE TABLE TABLE_HRD_CONTACTS_V01(COL_PRIMARY_KEY BIGINT PRIMARY KEY,station_id INT,COL_CALL VARCHAR(32),COL_TIME_ON DATETIME,COL_BAND VARCHAR(10),COL_MODE VARCHAR(12),COL_SUBMODE VARCHAR(12),COL_QSL_RCVD VARCHAR(2),COL_QSLRDATE DATETIME NULL,COL_EQSL_QSL_RCVD VARCHAR(2),COL_EQSL_QSLRDATE DATETIME NULL,COL_QSL_SENT VARCHAR(2),COL_EQSL_QSL_SENT VARCHAR(2)) ENGINE=InnoDB');
    $insert=$pdo->prepare("INSERT INTO TABLE_HRD_CONTACTS_V01 VALUES(?,?,'TEST1',?,'20m','SSB','USB',?,NULL,?,NULL,'R','Y')");
    $insert->execute([1,1,'2025-12-31 16:10:00','N','Y']);$insert->execute([2,1,'2026-02-01 12:00:00','Y','N']);$insert->execute([3,2,'2026-02-01 12:00:00','Y','Y']);
    $pdo->exec('CREATE TABLE qsl_images(id INT PRIMARY KEY,qsoid BIGINT,filename TEXT)');$pdo->exec('CREATE TABLE eQSL_images(id INT PRIMARY KEY,qso_id BIGINT,image_file TEXT)');
    $pdo->exec("INSERT INTO qsl_images VALUES(1,1,'paper.jpg')");$pdo->exec("INSERT INTO eQSL_images VALUES(1,2,'electronic.jpg')");
    $pdo->exec('CREATE TABLE oqrs(id INT AUTO_INCREMENT PRIMARY KEY,`date` DATE,`time` TIME,band VARCHAR(10),mode VARCHAR(12),requestcallsign VARCHAR(32),station_id INT,note TEXT,email TEXT,qslroute VARCHAR(50),status INT,qsoid BIGINT NULL) ENGINE=InnoDB');
    $config=['enabled'=>true,'station_ids'=>[1,3]];
    foreach([2002=>'DB_CONNECTION_FAILED',1045=>'DB_ACCESS_DENIED',1049=>'DB_NOT_FOUND',1142=>'DB_ACCESS_DENIED'] as $driver=>$code){$e=new PDOException('fixture');$e->errorInfo=['HY000',$driver,'fixture'];verify(receipt_db_problem($e,'fixture')['code']===$code,'Diagnostic '.$code);}
    foreach(['0.1357'=>'2190m','1.8'=>'160m','7.3'=>'40m','14.074'=>'20m','54'=>'6m','54.000001'=>'5m','144'=>'2m','435'=>'70cm','1240'=>'23cm','300000'=>'submm'] as $freq=>$band)verify(oqrs_frequency_band((string)$freq)===$band,'Frequency '.$freq);
    foreach(['0','14.350001','143.9','14e0','14 MHz','14.1234567','-7'] as $freq)rejected(fn()=>oqrs_frequency_band($freq),'frequency '.$freq);
    $input=['station_id'=>1,'callsign'=>'TEST1','date'=>'2026-01-01','time'=>'00:10','frequency'=>'14.074','mode'=>'USB','qslroute'=>'E','email'=>'test@example.test','address'=>'','message'=>'Test proof'];
    $data=oqrs_input($input);verify($data['band']==='20m','Derived band');
    $m=oqrs_match($pdo,$config,$data,'auto');verify($m['qso_id']===1&&$m['timezone']==='UTC+8'&&$m['utc']==='2025-12-31 16:10:00','UTC+8 year rollover');
    foreach(['11:10','12:50'] as $time)verify(oqrs_match($pdo,$config,array_replace($data,['date'=>'2026-02-01','time'=>$time]),'UTC')['qso_id']===2,'50-minute boundary');
    verify(!oqrs_match($pdo,$config,array_replace($data,['date'=>'2026-02-01','time'=>'12:51']),'UTC')['matched'],'51 minutes does not match');
    rejected(fn()=>oqrs_match($pdo,$config,array_replace($data,['station_id'=>2]),'UTC'),'tenant station');
    rejected(fn()=>oqrs_match($pdo,$config,array_replace($data,['station_id'=>3]),'UTC'),'disabled station');
    rejected(fn()=>oqrs_match($pdo,$config,array_replace($data,['callsign'=>'ABSENT']),'auto'),'automatic no match');
    $insert->execute([4,1,'2025-12-31 16:20:00','N','N']);rejected(fn()=>oqrs_match($pdo,$config,$data,'auto'),'ambiguous QSO');$pdo->exec('DELETE FROM TABLE_HRD_CONTACTS_V01 WHERE COL_PRIMARY_KEY=4');
    $pdo->exec("ALTER TABLE TABLE_HRD_CONTACTS_V01 ADD COL_GRIDSQUARE VARCHAR(12) DEFAULT 'OM89'");
    $pdo->exec('ALTER TABLE TABLE_HRD_CONTACTS_V01 ADD COL_FREQ BIGINT DEFAULT 14074391, ADD COL_FREQ_RX BIGINT NULL');
    $flags=receipt_indicators($pdo,$config,[1,2,3,999]);
    verify($flags[1]['paper_image']&&!$flags[1]['eqsl_image']&&!$flags[1]['paper_received']&&$flags[1]['eqsl_received'],'Independent indicators one');
    verify(!$flags[2]['paper_image']&&$flags[2]['eqsl_image']&&$flags[2]['paper_received']&&!$flags[2]['eqsl_received'],'Independent indicators two');
    verify($flags[3]['errors']['paper_image']['code']==='QSO_NOT_IN_SCOPE'&&$flags[999]['paper_received']===null,'Missing/scoped QSO diagnostics');
    verify(receipt_indicators($pdo,['station_ids'=>[]],[1])[1]['errors']['eqsl_received']['code']==='STATION_SCOPE_EMPTY','Empty allowlist diagnostics');
    $pdo->exec('RENAME TABLE eQSL_images TO hidden_images');$flags=receipt_indicators($pdo,$config,[1]);
    verify($flags[1]['eqsl_image']===null&&$flags[1]['errors']['eqsl_image']['code']==='TABLE_NOT_FOUND'&&$flags[1]['paper_image']&&$flags[1]['eqsl_received'],'Missing image table isolates failure');$pdo->exec('RENAME TABLE hidden_images TO eQSL_images');
    $pdo->exec('ALTER TABLE qsl_images CHANGE qsoid old_id BIGINT');verify(receipt_indicators($pdo,$config,[1])[1]['errors']['paper_image']['code']==='COLUMN_NOT_FOUND','Missing field diagnostics');$pdo->exec('ALTER TABLE qsl_images CHANGE old_id qsoid BIGINT');
    receipt_update($pdo,$config,1,'paper',true,'2026-01-02');$r=receipt_qso($pdo,$config,1);verify($r['COL_QSL_RCVD']==='Y'&&$r['COL_EQSL_QSL_RCVD']==='Y'&&$r['COL_EQSL_QSLRDATE']===null,'Paper update isolation');
    receipt_update($pdo,$config,1,'eqsl',false,'2026-01-02');$r=receipt_qso($pdo,$config,1);verify($r['COL_QSL_RCVD']==='Y'&&$r['COL_EQSL_QSL_RCVD']==='N','Electronic update isolation');
    rejected(fn()=>receipt_update($pdo,$config,3,'eqsl',true,'2026-01-02'),'Foreign receipt update');
    rejected(fn()=>receipt_update($pdo,$config,1,'eqsl',true,'2026-02-30'),'Invalid receipt date');
    rejected(fn()=>oqrs_submit($pdo,$config,$data),'Electronic native OQRS');
    mkdir($root.'/public/api',0700,true);mkdir($root.'/backend/lib', 0700, true);mkdir($root.'/database');
    require __DIR__.'/vault-fixture.php';copy_vault_fixture($root);
    foreach(glob(__DIR__.'/../database/*.sql') as $file)copy($file,$root.'/database/'.basename($file));
    foreach(['bootstrap.php','schema.php','site-features.php','oqrs.php','notification-language.php','request-options.php','received.php','wavelog-receipt.php','qso-gallery.php','wavelog.php','wavelog-database.php','map-settings.php','notifications.php','notification-translations.php','mail-content.php','reply-mail-translations.php','reply-plans.php','reply-sync.php','public-gallery.php','qso-log.php','qso-log-scheduler.php','wavelog-sync.php','local-cache.php','appearance.php','qso-log-push.php','qso-log-edit.php','qso-log-report.php','business-audit.php','dxcc.php','adif.php','qso-log-queue.php','csv.php','card-bulk.php','receipt-bulk.php','tracking.php','storage-quota.php','shipment-requests.php','visitor-mails.php','request-mails.php','mail-templates.php','request-options.php','audit-archive.php','request-bundles.php'] as $file)copy(__DIR__.'/../backend/lib/'.$file,$root.'/backend/lib/'.$file);
    foreach(['oqrs.php','eqsl-proofs.php','qso-receipt.php','card-images.php','received.php','cards.php','wavelog.php','reply-plans.php','qso-log.php','site.php','cards-bulk.php','tracking.php','public.php'] as $file)copy(__DIR__.'/../public/api/'.$file,$root.'/public/api/'.$file);
    file_put_contents($root.'/backend/tenant-config/.vault-runtime.php','<?php return '.var_export(base64_encode(random_bytes(32)),true).';');
    $pdo->exec("ALTER TABLE TABLE_HRD_CONTACTS_V01 ADD COL_RST_SENT VARCHAR(8) DEFAULT '59', ADD COL_RST_RCVD VARCHAR(8) DEFAULT '59'");
    // The fixture Wavelog database is reached through a local TCP proxy so an outage can be simulated by stopping it.
    $socket=stream_socket_server('tcp://127.0.0.1:0');$proxyPort=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);
    $startProxy=function()use($proxyPort,$root){$p=proc_open([PHP_BINARY,__DIR__.'/tcp-proxy.php',(string)$proxyPort,'3306'],[['pipe','r'],['file',$root.'/proxy.log','a'],['file',$root.'/proxy.log','a']],$pipes);for($i=0;$i<50;$i++){$c=@stream_socket_client('tcp://127.0.0.1:'.$proxyPort,$e,$m,1);if($c){fclose($c);break;}usleep(100000);}return $p;};
    $proxy=$startProxy();
    $db=['host'=>'127.0.0.1','port'=>$proxyPort,'database'=>$name,'username'=>$user,'password'=>$pass];
    file_put_contents($root.'/backend/config.php','<?php return '.var_export(['db'=>array_replace($db,['database'=>$localName,'port'=>3306]),'app'=>['admin_token'=>'isolated-test-token']],true).';');
    file_put_contents($root.'/backend/wavelog-db.config.php','<?php return '.var_export($db,true).';');
    $config['database_config']=$root.'/backend/wavelog-db.config.php';file_put_contents($root.'/backend/oqrs.config.php','<?php return '.var_export($config,true).';');
    $socket=stream_socket_server('tcp://127.0.0.1:0');$port=(int)substr(strrchr(stream_socket_get_name($socket,false),':'),1);fclose($socket);
    $server=proc_open([PHP_BINARY,'-d','extension=gd','-d','upload_tmp_dir='.$root,'-d','upload_max_filesize=8M','-d','post_max_size=10M','-S','127.0.0.1:'.$port,'-t',$root],[['pipe','r'],['file',$root.'/server.log','a'],['file',$root.'/server.log','a']],$pipes,$root);
    for($i=0;$i<30;$i++){if(request_test('oqrs.php')[0]===200)break;usleep(100000);}
    verify(request_test('eqsl-proofs.php')[0]===401,'Proof list authentication');
    verify(request_test('qso-receipt.php?qso_id=1')[0]===401,'Receipt authentication');
    verify(request_test('oqrs.php',$input)[0]===422,'Disabled eQSL server guard');
    $pdo->exec("INSERT INTO `".$localName."`.qsl_request_options (id,eqsl_enabled,eqsl_notice) VALUES(1,1,'Test notice')");
    $match=request_test('oqrs.php?action=match',$input);verify($match[0]===200&&!isset($match[1]['data']['qso_id'])&&$match[1]['data']['timezone']==='UTC+8','Match privacy and time zone');
    verify(request_test('oqrs.php',$input)[0]===422,'UTC+8 requires confirmation');
    $input['timezone']='UTC+8';$input['confirmed_utc']='2025-12-31 16:10:00';
    verify(request_test('oqrs.php',$input)[0]===422,'Proof required');clear_limit();
    $im=imagecreatetruecolor(8,8);imagepng($im,$root.'/proof.png');imagedestroy($im);
    file_put_contents($root.'/bad.png','<script>invalid image</script>');
    verify(request_test('oqrs.php',$input,false,$root.'/bad.png')[0]===422,'Reject corrupt/spoofed image');
    verify(request_test('oqrs.php',array_replace($input,['email'=>'']),false,$root.'/proof.png')[0]===422,'Electronic email required');
    verify(request_test('oqrs.php',array_replace($input,['reply_route'=>'D']),false,$root.'/proof.png')[0]===422,'Direct paper reply needs an address');
    verify(request_test('oqrs.php',array_replace($input,['reply_route'=>'E']),false,$root.'/proof.png')[0]===422,'Paper reply route is D or B');clear_limit();
    $input['reply_route']='D';$input['address']="1-2-3 Test Street\nTokyo";
    $accepted=request_test('oqrs.php',$input,false,$root.'/proof.png');verify($accepted[0]===200,'Electronic multipart accepted: '.json_encode($accepted[1]));
    verify((int)$pdo->query('SELECT COUNT(*) FROM oqrs')->fetchColumn()===0,'No native OQRS write');
    verify(request_test('oqrs.php',array_replace($input,['message'=>'overwrite']),false,$root.'/proof.png')[0]===200,'Duplicate accepted');
    verify((int)$pdo->query('SELECT COUNT(*) FROM `'.$localName.'`.qsl_eqsl_proofs')->fetchColumn()===1&&$pdo->query('SELECT message FROM `'.$localName.'`.qsl_eqsl_proofs')->fetchColumn()==='Test proof','Duplicate immutable');clear_limit();
    $list=request_test('eqsl-proofs.php',null,true);verify($list[0]===200&&count($list[1]['data'])===1,'Admin review list');$proof=$list[1]['data'][0];
    verify(request_test('eqsl-proofs.php?id='.$proof['id'])[0]===401,'Private proof bytes');$image=request_test('eqsl-proofs.php?id='.$proof['id'],null,true);verify($image[0]===200&&substr($image[2],0,2)==="\xff\xd8",'Normalized JPEG');
    $approval=['id'=>$proof['id'],'qso_id'=>2,'confirm_received'=>true,'received_date'=>'2026-01-02'];
    verify(request_test('eqsl-proofs.php',$approval,true)[0]===422,'Reject mismatched approval');$approval['qso_id']=1;
    verify($proof['reply_route']==='D'&&$proof['reply_address']==="1-2-3 Test Street\nTokyo"&&$proof['plan_id']===null,'Proof list shows paper reply route');
    $approved=request_test('eqsl-proofs.php',$approval,true);verify($approved[0]===200&&$approved[1]['data']['plan_created']===true,'Approve electronic receipt');$r=receipt_qso($pdo,$config,1);
    // eQSL → shipping: one approved, unscheduled plan with the visitor's route, address, e-mail and language.
    $plan=$pdo->query("SELECT * FROM `".$localName."`.qsl_reply_plans WHERE origin='eqsl'")->fetchAll();
    verify(count($plan)===1&&(int)$plan[0]['qso_id']===1&&$plan[0]['qsl_route']==='D'&&$plan[0]['address']==="1-2-3 Test Street\nTokyo"&&$plan[0]['email']==='test@example.test'&&$plan[0]['approval']==='approved'&&(int)$plan[0]['scheduled']===0&&(int)$plan[0]['received']===1&&$plan[0]['replied']!==null&&(int)$plan[0]['replied']===0&&$plan[0]['address_source']==='request'&&$plan[0]['notes']==='Test proof','eQSL approval creates a shipping plan');
    verify((int)$pdo->query("SELECT plan_id FROM `".$localName."`.qsl_eqsl_replies")->fetchColumn()===(int)$plan[0]['id']&&(int)$pdo->query("SELECT COUNT(*) FROM `".$localName."`.qsl_business_audit WHERE action='eqsl_to_shipment'")->fetchColumn()===1,'Proof linked to plan, audited');
    $again=request_test('eqsl-proofs.php',$approval,true);verify($again[0]===200&&$again[1]['data']['plan_created']===false&&(int)$again[1]['data']['plan_id']===(int)$plan[0]['id']&&(int)$pdo->query("SELECT COUNT(*) FROM `".$localName."`.qsl_reply_plans")->fetchColumn()===1,'Re-approval does not duplicate the plan');
    // Later cases exercise the paper-request flow on the same QSO from a clean plan table.
    $pdo->exec("UPDATE `".$localName."`.qsl_eqsl_replies SET plan_id=NULL");$pdo->exec("DELETE FROM `".$localName."`.qsl_reply_plans WHERE origin='eqsl'");
    verify($r['COL_EQSL_QSL_RCVD']==='Y'&&$r['COL_QSL_RCVD']==='Y'&&$r['COL_EQSL_QSLRDATE']==='2026-01-02 00:00:00','Approval receipt flags');
    verify((int)$pdo->query('SELECT COUNT(*) FROM eQSL_images')->fetchColumn()===1&&(int)$pdo->query('SELECT COUNT(*) FROM qsl_images')->fetchColumn()===1,'No Wavelog image writes');
    $change=['qso_id'=>1,'confirm_callsign'=>'WRONG','kind'=>'paper','received'=>false,'received_date'=>'2026-01-03'];verify(request_test('qso-receipt.php',$change,true)[0]===422,'Call confirmation');
    $change['confirm_callsign']='TEST1';verify(request_test('qso-receipt.php',$change,true)[0]===200,'Manual paper receipt');$r=receipt_qso($pdo,$config,1);verify($r['COL_QSL_RCVD']==='N'&&$r['COL_QSLRDATE']===null&&$r['COL_EQSL_QSL_RCVD']==='Y','Manual paper isolation');
    $sent=$pdo->query('SELECT COL_QSL_SENT,COL_EQSL_QSL_SENT FROM TABLE_HRD_CONTACTS_V01 WHERE COL_PRIMARY_KEY=1')->fetch();verify($sent===['COL_QSL_SENT'=>'R','COL_EQSL_QSL_SENT'=>'Y'],'Sent flags unchanged');
    $initial=request_test('qso-receipt.php?qso_id=2',null,true);verify($initial[0]===200&&$initial[1]['data']['local_receipt']['incoming_grid']==='OM89','Default four-character QSO grid');
    verify(request_test('qso-receipt.php?qso_id=3',null,true)[0]===422,'Foreign QSO rejected before local writes');
    verify(request_test('qso-receipt.php?qso_id=1&source=wrong',null,true)[0]===422,'Historical source guard');
    $change['received']=true;$change['incoming_grid']='om89xp';
    $good=request_test('qso-receipt.php',$change,true);verify($good[0]===200,'Save gallery receipt: '.json_encode($good[1]));
    $local=$good[1]['data']['local_receipt'];$receiptId=$local['id'];
    verify($local['received']&&$local['incoming_grid']==='OM89XP','Local receipt and normalized six-character grid');
    verify((int)$pdo->query('SELECT COUNT(*) FROM `'.$localName.'`.qsl_cards')->fetchColumn()===0,'Receiving does not create sent cards');
    verify((int)$pdo->query('SELECT COUNT(*) FROM `'.$localName.'`.qsl_card_notifications')->fetchColumn()===0,'No notification or QR record');
    $again=request_test('qso-receipt.php',$change,true);verify($again[1]['data']['local_receipt']['id']===$receiptId,'Repeated save is idempotent');
    verify(request_test('qso-receipt.php',array_replace($change,['incoming_grid'=>'OM89ZZ']),true)[0]===422,'Invalid grid rejected');
    verify(request_test('qso-receipt.php',array_replace($change,['received_date'=>'2026-02-30']),true)[0]===422,'Invalid date rolls back');
    verify(receipt_qso($pdo,$config,1)['COL_QSLRDATE']==='2026-01-03 00:00:00','Invalid details leave native receipt unchanged');
    $uploadPath='card-images.php?receipt_id='.$receiptId;
    verify(request_test($uploadPath,null,false,$root.'/proof.png')[0]===401,'Anonymous QSO image upload blocked');
    verify(request_test($uploadPath,null,true,$root.'/bad.png')[0]===422,'Corrupt QSO photo rejected');
    $upload=request_test($uploadPath,null,true,$root.'/proof.png');verify($upload[0]===201,'QSO image uploaded: '.json_encode($upload[1]));$imageId=$upload[1]['data']['id'];
    verify(str_starts_with($imageId,'qso:'),'QSO image namespace');
    verify(request_test('card-images.php?id='.urlencode($imageId))[0]===401,'QSO image bytes private');
    $bytes=request_test('card-images.php?id='.urlencode($imageId).'&size=thumb',null,true);verify($bytes[0]===200&&getimagesizefromstring($bytes[2])[2]===IMAGETYPE_JPEG,'QSO thumbnail normalized');
    for($i=1;$i<6;$i++)verify(request_test($uploadPath,null,true,$root.'/proof.png')[0]===201,'Upload image '.($i+1));
    verify(request_test($uploadPath,null,true,$root.'/proof.png')[0]===422,'Six-image limit');
    $gallery=request_test('received.php',null,true)[1]['data']['cards'];verify(count($gallery)===1&&count($gallery[0]['images'])===6&&$gallery[0]['kind']==='qso','QSO images in gallery');
    $off=request_test('qso-receipt.php',array_replace($change,['received'=>false]),true);verify($off[0]===200,'Cancel received');
    verify(count(request_test('received.php',null,true)[1]['data']['cards'])===0,'Cancelled receipt hidden');
    verify(request_test($uploadPath,null,true,$root.'/proof.png')[0]===422,'Unreceived upload blocked');
    verify(request_test('card-images.php?id='.urlencode($imageId),null,true)[0]===200,'Cancelled receipt retains photos');
    verify(request_test('card-images.php?id='.urlencode($imageId),null,true,null,'DELETE')[0]===200,'Delete QSO photo');
    verify(request_test('card-images.php?id='.urlencode($imageId),null,true)[0]===404,'Deleted QSO photo unavailable');
    $change['incoming_grid']='OM89XP00';$eight=request_test('qso-receipt.php',$change,true);verify($eight[0]===200,'Eight-character grid: '.$eight[0].' '.$eight[2]);
    $pdo->exec("UPDATE TABLE_HRD_CONTACTS_V01 SET COL_CALL='CHANGED' WHERE COL_PRIMARY_KEY=1");
    verify(request_test('qso-receipt.php',array_replace($change,['confirm_callsign'=>'CHANGED']),true)[0]===422,'Changed QSO identity cannot overwrite photos');
    $pdo->exec("UPDATE TABLE_HRD_CONTACTS_V01 SET COL_CALL='TEST1' WHERE COL_PRIMARY_KEY=1");
    $eqsl=request_test('qso-receipt.php',array_replace($change,['kind'=>'eqsl','received'=>false]),true);verify($eqsl[0]===200,'eQSL changes remain independent');
    verify(count(request_test('received.php',null,true)[1]['data']['cards'])===1,'eQSL change leaves paper gallery intact');
    verify(request_test('wavelog.php')[0]===401,'Cached log still requires authentication');
    $page=request_test('wavelog.php?keyword=test',null,true);verify($page[0]===200,'Database-only log without API credentials: '.json_encode($page[1]));
    verify((int)$page[1]['data']['rows'][0]['frequency_hz']===14074391,'QSO endpoint includes database Hz');
    verify(count($page[1]['data']['rows'])===2&&!$page[1]['data']['meta']['cache']['hit'],'Cold page excludes foreign station');
    $page=request_test('wavelog.php?keyword=test',null,true);verify($page[1]['data']['meta']['cache']['hit'],'Repeated page hits encrypted local cache');
    $pdo->exec("UPDATE TABLE_HRD_CONTACTS_V01 SET COL_QSL_RCVD='N' WHERE COL_PRIMARY_KEY=1");
    $page=request_test('wavelog.php?keyword=test',null,true);$byId=array_column($page[1]['data']['rows'],null,'id');
    verify($page[1]['data']['meta']['cache']['hit']&&!$byId[1]['receipt_indicators']['paper_received'],'Native receipt status stays live on cache hit');
    verify(request_test('wavelog.php?keyword=test&refresh=1',null,true)[1]['data']['meta']['cache']['hit']===false,'Explicit refresh bypasses cache');
    verify(request_test('wavelog.php?station_id=2',null,true)[0]===422,'Database log station escape rejected');
    verify(request_test('qso-receipt.php',$change,true)[0]===200,'Receipt update invalidates cached pages');
    $page=request_test('wavelog.php?keyword=test',null,true);verify(!$page[1]['data']['meta']['cache']['hit'],'Write invalidates page immediately');
    $byId=array_column($page[1]['data']['rows'],null,'id');verify($byId[1]['receipt_indicators']['paper_received'],'Updated receipt visible immediately');
    // Local full log: on-demand sync, then the log keeps reading this site's copy while Wavelog is unreachable
    verify(request_test('qso-log.php',['action'=>'sync'])[0]===401,'Mirror sync requires login');
    $sync=request_test('qso-log.php',['action'=>'sync'],true);verify($sync[0]===200&&$sync[1]['data']['result']['total']>0&&$sync[1]['data']['last_run']['status']==='ok','Mirror sync: '.json_encode($sync[1]));
    $live=request_test('wavelog.php?keyword=test&refresh=1',null,true);
    $pdo->exec('RENAME TABLE `'.$name.'`.TABLE_HRD_CONTACTS_V01 TO `'.$name.'`.hrd_offline_fixture');
    try{
        $off=request_test('wavelog.php?keyword=test&refresh=1',null,true);
        verify($off[0]===200&&!isset($off[1]['data']['meta']['offline'])&&$off[1]['data']['meta']['total']===$live[1]['data']['meta']['total'],'Log keeps reading this site\'s copy: '.json_encode([$off[0],$off[1]['data']['meta'],$live[1]['data']['meta']]));
        verify(array_column($off[1]['data']['rows'],'call')===array_column($live[1]['data']['rows'],'call')&&isset($off[1]['data']['rows'][0]['receipt_indicators']),'Offline rows match live rows and keep row shape');
        verify(request_test('qso-log.php',['action'=>'sync'],true)[0]===503&&request_test('qso-log.php',null,true)[1]['data']['total']>0,'Failed sync keeps local mirror');
    } finally { $pdo->exec('RENAME TABLE `'.$name.'`.hrd_offline_fixture TO `'.$name.'`.TABLE_HRD_CONTACTS_V01'); }
    $back=request_test('wavelog.php?keyword=test&refresh=1',null,true);verify($back[0]===200&&array_column($back[1]['data']['rows'],'call')===array_column($live[1]['data']['rows'],'call'),'Same log when Wavelog is back');
    // Offline receipt queue: Wavelog unreachable -> edits saved locally and queued; written back on the next sync; this site wins on conflict
    verify(request_test('qso-log.php',['action'=>'pull'],true)[0]===200,'Mirror refreshed before outage');
    $before=receipt_qso($pdo,$config,1);verify($before['COL_QSL_RCVD']==='Y'&&$before['COL_EQSL_QSL_RCVD']==='N','Receipt state before outage');
    proc_terminate($proxy);proc_close($proxy);   // Wavelog database goes away; its configuration is unchanged
    try{
        $offGet=request_test('qso-receipt.php?qso_id=1',null,true);verify($offGet[0]===200&&$offGet[1]['data']['offline']===true&&$offGet[1]['data']['COL_QSL_RCVD']==='Y'&&$offGet[1]['data']['COL_CALL']==='TEST1','Offline receipt read from local log: '.json_encode($offGet[1]));
        $offE=request_test('qso-receipt.php',['qso_id'=>1,'confirm_callsign'=>'TEST1','kind'=>'eqsl','received'=>true,'received_date'=>'2026-01-04'],true);
        verify($offE[0]===200&&$offE[1]['data']['offline']&&$offE[1]['data']['COL_EQSL_QSL_RCVD']==='Y'&&count($offE[1]['data']['queued'])===1,'Offline eQSL change queued: '.json_encode($offE[1]));
        $offP=request_test('qso-receipt.php',array_replace($change,['received'=>false]),true);verify($offP[0]===200&&count($offP[1]['data']['queued'])===2,'Offline paper change queued');
        verify(request_test('qso-receipt.php',['qso_id'=>1,'confirm_callsign'=>'WRONG','kind'=>'eqsl','received'=>true,'received_date'=>'2026-01-04'],true)[0]===422,'Offline call confirmation still required');
        verify(request_test('qso-receipt.php?qso_id=3',null,true)[0]===422,'Offline foreign QSO rejected');
        $offPage=request_test('wavelog.php?keyword=test&refresh=1',null,true);verify($offPage[0]===200&&empty($offPage[1]['data']['meta']['offline'])&&count($offPage[1]['data']['rows'])>0,'Log read from this site\'s copy while Wavelog is away');
        verify(request_test('qso-log.php',null,true)[1]['data']['receipt_pending']===2,'Status shows queued changes');
    } finally { $proxy=$startProxy(); }
    $still=receipt_qso($pdo,$config,1);verify($still['COL_QSL_RCVD']==='Y'&&$still['COL_EQSL_QSL_RCVD']==='N','Nothing written to Wavelog while offline');
    $pdo->exec("UPDATE TABLE_HRD_CONTACTS_V01 SET COL_QSL_RCVD='V' WHERE COL_PRIMARY_KEY=1");   // someone edited paper in Wavelog meanwhile
    $back=request_test('qso-log.php',['action'=>'pull'],true);verify($back[0]===200&&$back[1]['data']['result']['receipts']===['applied'=>2,'discarded'=>0]&&$back[1]['data']['receipt_pending']===0&&$back[1]['data']['receipt_discarded']===0,'Replay on reconnect: '.json_encode($back[1]['data']['result']??$back[1]));
    $after=receipt_qso($pdo,$config,1);verify($after['COL_EQSL_QSL_RCVD']==='Y'&&$after['COL_EQSL_QSLRDATE']==='2026-01-04 00:00:00'&&$after['COL_QSL_RCVD']!=='V'&&$after['COL_QSL_RCVD']!=='Y','Both written back; the conflicting field takes this site\'s value: '.json_encode($after));
    $lists=request_test('qso-log.php?receipts=1',null,true)[1]['data'];verify(!$lists['pending']&&!$lists['discarded'],'Nothing left waiting or discarded');
    $audit=$pdo->query("SELECT action,details FROM `".$localName."`.qsl_business_audit WHERE action LIKE 'receipt_offline%' ORDER BY id")->fetchAll();
    verify(array_column($audit,'action')===['receipt_offline_queued','receipt_offline_queued','receipt_offline_applied','receipt_offline_applied'],'Offline outcomes audited: '.json_encode($audit));
    $mirror=$pdo->query("SELECT qsl_rcvd,eqsl_rcvd FROM `".$localName."`.qsl_log_qsos WHERE remote_id=1")->fetch();verify($mirror===['qsl_rcvd'=>$after['COL_QSL_RCVD'],'eqsl_rcvd'=>'Y'],'Mirror refreshed from Wavelog after replay: '.json_encode([$mirror,$after]));
    verify(request_test('qso-receipt.php?qso_id=1',null,true)[1]['data']['offline']===false,'Online again');
    verify(request_test('qso-receipt.php',$change,true)[0]===200,'Restore paper receipt online for the following cases');
    // PHP-native schedule: an ordinary page request (site.php) runs the sync after responding, at most once per interval
    $pdo->exec('DELETE FROM `'.$localName.'`.qsl_log_sync_runs');array_map('unlink',glob($root.'/backend/cache/qso-log-tick-*'));
    verify(request_test('site.php')[0]===200,'Site info still served');
    $run=$pdo->query('SELECT status,finished_at FROM `'.$localName.'`.qsl_log_sync_runs')->fetch();verify($run&&$run['status']==='ok','Page request triggered background sync: '.json_encode($run).' log: '.implode(' | ',array_slice(array_filter(explode("\n",(string)@file_get_contents($root.'/server.log')),fn($l)=>preg_match('/Background|Fatal|scheduling/',$l)),-4)).' cache: '.json_encode(is_dir($root.'/backend/cache')));
    request_test('site.php');verify($pdo->query('SELECT finished_at FROM `'.$localName.'`.qsl_log_sync_runs')->fetchColumn()===$run['finished_at'],'No second sync within the interval');
    $cardInput=['call_sign'=>'TEST1','sent_date'=>'2026-01-01','address'=>'Isolated fixture address','wavelog_qso_id'=>1,'incoming_card_received'=>false];
    $created=request_test('cards.php',$cardInput,true);verify($created[0]===201,'Create linked card: '.json_encode($created[1]));$cardId=$created[1]['data']['id'];
    verify((int)$created[1]['data']['incoming_card_received']===1&&$created[1]['data']['incoming_grid']==='OM89XP00','Existing receipt adopted during linking');
    $gallery=request_test('received.php',null,true)[1]['data']['cards'];verify(count($gallery)===1&&count($gallery[0]['images'])===5&&$gallery[0]['id']===$cardId,'Linked receipt and images appear once');
    verify((int)$pdo->query('SELECT COUNT(*) FROM `'.$localName.'`.qsl_qso_receipts')->fetchColumn()===0,'Standalone receipt transferred without leftovers');
    $linked=request_test('qso-receipt.php',$change,true);verify($linked[0]===200&&$linked[1]['data']['local_receipt']['type']==='card','Linked QSO reuses card');
    verify(request_test('card-images.php?card_id='.$cardId,null,true,$root.'/proof.png')[0]===201,'Linked images still supported');
    verify((int)$pdo->query('SELECT COUNT(*) FROM eQSL_images')->fetchColumn()===1&&(int)$pdo->query('SELECT COUNT(*) FROM qsl_images')->fetchColumn()===1,'No native image upload');
    $paper=array_replace($input,['qslroute'=>'B']);verify(request_test('oqrs.php',$paper)[0]===200,'Paper native request');$native=$pdo->query('SELECT * FROM oqrs')->fetch();verify($native['band']==='20m'&&$native['date']==='2025-12-31'&&$native['time']==='16:10:00'&&$native['qsoid']===null,'Paper UTC and band mapping');
    require __DIR__.'/reply-plan-cases.php';
    clear_limit();
    $bandInput=['station_id'=>1,'callsign'=>'BANDTEST','date'=>'2026-01-01','time'=>'00:10','band'=>'40m','timezone'=>'UTC+8','mode'=>'FT8','qslroute'=>'B','confirmed_utc'=>'2025-12-31 16:10:00'];
    $bandMatch=request_test('oqrs.php?action=match',$bandInput);verify($bandMatch[0]===200&&$bandMatch[1]['data']['band']==='40m'&&$bandMatch[1]['data']['utc']==='2025-12-31 16:10:00','Band-only match uses same UTC conversion');
    $unconfirmed=$bandInput;unset($unconfirmed['confirmed_utc']);verify(request_test('oqrs.php',$unconfirmed)[0]===422,'Band-only UTC+8 confirmation required');
    verify(request_test('oqrs.php',$bandInput)[0]===200,'Band-only native request');
    $native=$pdo->query("SELECT * FROM oqrs WHERE requestcallsign='BANDTEST'")->fetch();verify($native['band']==='40m'&&$native['date']==='2025-12-31'&&!str_contains($native['note'],'Frequency:'),'Native band request does not invent frequency');
    verify(request_test('oqrs.php?action=match',array_replace($bandInput,['band'=>'999m']))[0]===422,'Unsupported band rejected');
    verify(request_test('oqrs.php?action=match',array_replace($bandInput,['date'=>'202611-11-11']))[0]===422,'Six digit year rejected');
    $electronic=array_replace($bandInput,['qslroute'=>'E','email'=>'band@example.test']);
    verify(request_test('oqrs.php',$electronic,false,$root.'/proof.png')[0]===200,'Band-only eQSL accepts proof');
    $proof=$pdo->query("SELECT frequency FROM `".$localName."`.qsl_eqsl_proofs WHERE callsign='BANDTEST'")->fetch();verify($proof['frequency']==='','Band-only proof leaves unknown frequency empty');
    $proofs=request_test('eqsl-proofs.php',null,true)[1]['data'];$bandProof=array_values(array_filter($proofs,fn($p)=>$p['callsign']==='BANDTEST'))[0];verify($bandProof['band']==='40m'&&$bandProof['frequency']==='','Admin proof exposes band');
    // ---- Bulk tools: shipping records from selected QSOs, shipping-record CSV, received-cards CSV
    $L='`'.$localName.'`';$cardCount=fn()=>(int)$pdo->query("SELECT COUNT(*) FROM $L.qsl_cards")->fetchColumn();
    $pdo->exec("DELETE FROM $L.wavelog_qsos WHERE qso_id=2");   // only known from the local log mirror now
    verify(request_test('cards-bulk.php',['action'=>'qsos','qso_ids'=>[2],'sent_date'=>'2026-03-01','address'=>'Bureau'])[0]===401,'Bulk create requires login');
    $before=$cardCount();
    $bulk=request_test('cards-bulk.php',['action'=>'qsos','qso_ids'=>[2,1,999,3],'sent_date'=>'2026-03-01','address'=>'经卡片局（QSL Bureau）','commit'=>false],true);
    $r=$bulk[1]['data']??[];verify($bulk[0]===200&&[$r['new'],$r['duplicates'],$r['invalid']]===[1,1,2]&&$cardCount()===$before,'Bulk preview: one new, linked QSO is a duplicate, unknown/foreign invalid, nothing written: '.json_encode($bulk[1]));
    verify(request_test('cards-bulk.php',['action'=>'qsos','qso_ids'=>[2],'sent_date'=>'2026-03-01','address'=>'','commit'=>false],true)[1]['data']['invalid']===1,'Address required');
    verify(request_test('cards-bulk.php',['action'=>'qsos','qso_ids'=>[2],'sent_date'=>'2099-01-01','address'=>'x','commit'=>false],true)[1]['data']['invalid']===1,'Future sent date rejected');
    $bulk=request_test('cards-bulk.php',['action'=>'qsos','qso_ids'=>[2,1],'sent_date'=>'2026-03-01','address'=>'经卡片局（QSL Bureau）','commit'=>true],true);$r=$bulk[1]['data'];
    verify($r['committed']&&count($r['created'])===1&&$r['created'][0]['call_sign']==='TEST1'&&$cardCount()===$before+1,'Bulk commit creates one record: '.json_encode($r));
    $newCard=$pdo->query("SELECT c.*,l.qso_id FROM $L.qsl_cards c JOIN $L.qsl_wavelog_links l ON l.card_id=c.id WHERE c.id=".(int)$r['created'][0]['id'])->fetch();
    verify($newCard&&(int)$newCard['qso_id']===2&&$newCard['status']==='sent'&&$newCard['address']==='经卡片局（QSL Bureau）'&&strlen($newCard['public_token'])===32&&str_starts_with($newCard['record_no'],'QSL-'),'Linked record with token and number');
    verify(request_test('cards-bulk.php',['action'=>'qsos','qso_ids'=>[2],'sent_date'=>'2026-03-01','address'=>'x','commit'=>true],true)[1]['data']['duplicates']===1&&$cardCount()===$before+1,'Second bulk run skips the linked QSO');
    verify(str_contains((string)$pdo->query("SELECT details FROM $L.qsl_business_audit WHERE action='card_bulk_create' ORDER BY id DESC LIMIT 1")->fetchColumn(),'"count":1'),'Bulk creation audited');
    $csv="\u{FEFF}呼号,寄出日期,寄送地址,留言,QSO编号\r\nja2aaa,2026/03/02,\"Line 1, City\nLine 2\",TNX,\r\nJA2AAA,2026-03-02,\"Line 1, City\nLine 2\",,\r\nBAD!,2026-03-02,x,,\r\nJA3BBB,2026-02-30,x,,\r\nJA4CCC,20260303,x,,1\r\n\r\nJA5DDD,2026-03-03,,,\r\n";
    file_put_contents($root.'/cards.csv',$csv);
    $pre=request_test('cards-bulk.php',['action'=>'csv'],true,$root.'/cards.csv');$r=$pre[1]['data']??[];
    verify($pre[0]===200&&[$r['parsed'],$r['new'],$r['duplicates'],$r['invalid']]===[6,1,1,4]&&$cardCount()===$before+1,'CSV preview counts (in-file duplicate, bad call/date, QSO call mismatch, missing address): '.json_encode($pre[1]));
    $lines=array_column($r['problems'],'record');verify($lines===[3,4,5,6,8],'Problems report CSV line numbers: '.json_encode($r['problems']));
    $done=request_test('cards-bulk.php',['action'=>'csv','commit'=>true],true,$root.'/cards.csv');verify($done[1]['data']['committed']&&$cardCount()===$before+2,'CSV commit');
    verify($pdo->query("SELECT address FROM $L.qsl_cards WHERE call_sign='JA2AAA'")->fetchColumn()==="Line 1, City\nLine 2",'Quoted multi-line address kept');
    verify(request_test('cards-bulk.php',['action'=>'csv','commit'=>true],true,$root.'/cards.csv')[1]['data']['new']===0,'Re-importing the same CSV adds nothing');
    file_put_contents($root.'/gbk.csv',mb_convert_encoding("呼号,寄出日期,寄送地址\r\nJA6EEE,2026-03-04,东京都\r\n",'GB18030','UTF-8'));
    $gbk=request_test('cards-bulk.php',['action'=>'csv','commit'=>true],true,$root.'/gbk.csv');verify($gbk[1]['data']['committed']&&$pdo->query("SELECT address FROM $L.qsl_cards WHERE call_sign='JA6EEE'")->fetchColumn()==='东京都','Excel GBK CSV decoded');
    file_put_contents($root.'/nohead.csv',"foo,bar\r\n1,2\r\n");verify(request_test('cards-bulk.php',['action'=>'csv'],true,$root.'/nohead.csv')[0]===422,'Missing required columns rejected');
    // Received cards CSV, matched against the local log
    $pdo->exec("INSERT INTO TABLE_HRD_CONTACTS_V01 (COL_PRIMARY_KEY,station_id,COL_CALL,COL_TIME_ON,COL_BAND,COL_MODE,COL_SUBMODE,COL_QSL_RCVD,COL_EQSL_QSL_RCVD,COL_QSL_SENT,COL_EQSL_QSL_SENT) VALUES (5,1,'TEST1','2026-02-01 12:30:00','40m','CW','','N','N','N','N')");
    verify(request_test('qso-log.php',['action'=>'pull'],true)[0]===200,'Pull before received CSV');
    file_put_contents($root.'/rcvd.csv',"Call,Date,Time,Band,Mode,Type,Received\r\nTEST1,2026-02-01,12:20,20m,,eQSL,2026-03-01\r\nTEST1,2026-02-01,12:20,,,eQSL,\r\nTEST1,2026-02-01,1200,20m,,QSL,\r\nNOBODY,2026-02-01,12:00,,,,\r\nTEST1,2026-02-01,12:40,40m,CW,纸质,2026-03-05\r\nTEST1,2026-02-01,12:20,20m,,electronic,\r\n");
    $pre=request_test('qso-log.php',['action'=>'receipts_csv'],true,$root.'/rcvd.csv');$r=$pre[1]['data']['report']??[];
    verify($pre[0]===200&&[$r['parsed'],$r['new'],$r['duplicates'],$r['invalid']]===[6,2,2,2],'Received CSV preview (unique match, ambiguous, already received, no match, in-file duplicate): '.json_encode($pre[1]));
    verify(str_contains(json_encode($r['problems'],JSON_UNESCAPED_UNICODE),'匹配到 2 条')&&$r['matches'][0]['qso_time']==='2026-02-01 12:00:00','Ambiguity explained; match shown');
    verify(receipt_qso($pdo,$config,2)['COL_EQSL_QSL_RCVD']==='N','Preview writes nothing');
    $done=request_test('qso-log.php',['action'=>'receipts_csv','commit'=>true],true,$root.'/rcvd.csv');$r=$done[1]['data']['report'];
    verify($r['committed']&&!$r['offline']&&$r['replay']===['applied'=>2,'discarded'=>0],'Received CSV written back immediately: '.json_encode($r));
    $q2=receipt_qso($pdo,$config,2);$q5=receipt_qso($pdo,$config,5);
    verify($q2['COL_EQSL_QSL_RCVD']==='Y'&&$q2['COL_EQSL_QSLRDATE']==='2026-03-01 00:00:00'&&$q5['COL_QSL_RCVD']==='Y'&&$q5['COL_QSLRDATE']==='2026-03-05 00:00:00','Wavelog receipt flags set');
    verify((int)$pdo->query("SELECT COUNT(*) FROM $L.qsl_qso_receipts WHERE qso_id=5 AND received=1")->fetchColumn()===1,'Paper receipt added to the local QSL gallery');
    verify(str_contains((string)$pdo->query("SELECT details FROM $L.qsl_business_audit WHERE action='receipt_bulk' ORDER BY id DESC LIMIT 1")->fetchColumn(),'"count":2'),'Bulk receipt audited');
    // ---- Tracking through the real endpoints: record API, public page, CSV carrier/number columns
    $made=request_test('cards.php',['call_sign'=>'JA7TRK','sent_date'=>'2026-03-06','address'=>'x','tracking'=>['tracking_no'=>'rr123456789cn']],true);
    verify($made[0]===201&&$made[1]['data']['tracking_carrier']==='chinapost'&&$made[1]['data']['tracking_no']==='RR123456789CN','Record saved with detected carrier: '.json_encode($made[1]));
    $tid=(int)$made[1]['data']['id'];$token=$made[1]['data']['public_token'];
    $pub=request_test('public.php?token='.$token);verify($pub[0]===200&&$pub[1]['data']['tracking']===null,'Visitor tracking off by default and never looked up: nothing shown');
    $pdo->exec("INSERT INTO `".$localName."`.qsl_tracking_settings (id,provider,interval_hours,secret,public_tracking) VALUES (1,'none',12,'',1) ON DUPLICATE KEY UPDATE public_tracking=1");
    $pub=request_test('public.php?token='.$token);verify($pub[0]===200&&$pub[1]['data']['tracking']['tracking_no']==='RR123456789CN'&&$pub[1]['data']['tracking']['live']===true&&!array_filter($pub[1]['data']['tracking']['events'],fn($e)=>str_contains($e['description'],'手动')),'Visitor tracking on: shown, without the owner\'s own entries');
    $pdo->exec("UPDATE `".$localName."`.qsl_tracking_settings SET public_tracking=0");
    verify(request_test('tracking.php?card_id='.$tid)[0]===401,'Tracking API requires login');
    $upd=request_test('tracking.php',['action'=>'save','card_id'=>$tid,'carrier'=>'chinapost','tracking_no'=>'RR123456789CN','status'=>'delivered'],true);
    verify($upd[0]===200&&$upd[1]['data']['tracking']['status']==='delivered'&&count($upd[1]['data']['tracking']['events'])===2,'Manual status update via API');
    verify(request_test('tracking.php',['action'=>'refresh','card_id'=>$tid],true)[0]===422,'Lookup refused while automatic lookup is off');
    verify(request_test('tracking.php?settings=1',null,true)[1]['data']['provider']==='none','Manual mode by default');
    verify(request_test('tracking.php',['action'=>'bulk_status','card_ids'=>[$tid],'status'=>'returned'],true)[1]['data']['updated']===1,'Bulk status');
    file_put_contents($root.'/trk.csv',"呼号,寄出日期,寄送地址,承运商,运单号\r\nJA8AAA,2026-03-07,x,,\r\nJA8BBB,2026-03-07,x,,SF1234567890123\r\nJA8CCC,2026-03-07,x,香港邮政,\r\nJA8DDD,2026-03-07,x,飞鸽,\r\n");
    $trk=request_test('cards-bulk.php',['action'=>'csv','commit'=>true],true,$root.'/trk.csv');verify($trk[0]===200&&$trk[1]['data']['new']===3&&$trk[1]['data']['invalid']===1,'CSV with carrier columns: '.json_encode($trk[1]));
    $carriers=$pdo->query("SELECT c.call_sign,t.carrier,t.tracking_no FROM $L.qsl_cards c JOIN $L.qsl_card_tracking t ON t.card_id=c.id WHERE c.call_sign LIKE 'JA8%' ORDER BY c.call_sign")->fetchAll(PDO::FETCH_NUM);
    verify($carriers===[['JA8AAA','cn_letter',''],['JA8BBB','sf','SF1234567890123'],['JA8CCC','hkpost','']],'CSV defaults to ordinary letter, detects from number, accepts names: '.json_encode($carriers,JSON_UNESCAPED_UNICODE));
    echo "PASS: $checks assertions; isolated receipt/gallery, reply approval/scheduling, native request/completion sync, offline receipt queue with write-back (this site wins conflicts), bulk records from QSOs and CSV (UTF-8/GBK, quoted fields, line-numbered problems, duplicates), received-cards CSV matching and write-back, mail safeguards. No live QSO writes.\n";
} catch(Throwable $e){if(is_file($root.'/server.log'))fwrite(STDERR,substr(file_get_contents($root.'/server.log'),-3000));throw $e;}
finally {
    if(is_resource($server)){proc_terminate($server);proc_close($server);}
    if(isset($proxy)&&is_resource($proxy)){proc_terminate($proxy);proc_close($proxy);}
    $pdo->exec('DROP DATABASE IF EXISTS `'.$name.'`');$pdo->exec('DROP DATABASE IF EXISTS `'.$localName.'`');
    if(is_dir($root)&&str_starts_with(realpath($root),realpath(sys_get_temp_dir()).DIRECTORY_SEPARATOR.'qsl_receipt_test_')){
        $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $item)$item->isDir()?rmdir($item->getPathname()):unlink($item->getPathname());rmdir($root);
    }
}
