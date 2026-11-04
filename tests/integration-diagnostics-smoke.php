<?php
declare(strict_types=1);
require __DIR__.'/../backend/lib/integration-diagnostics.php';
$name='qsl_diagnostics_test_'.bin2hex(random_bytes(6));$count=0;
$pdo=new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4',getenv('QSL_TEST_DB_USER')?:'root',getenv('QSL_TEST_DB_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
function diag_check(bool $ok,string $name): void {global $count;$count++;if(!$ok)throw new RuntimeException($name);}
function diag_item(array $report,string $id): array {foreach($report['checks'] as $item)if($item['id']===$id)return $item;throw new RuntimeException('Missing check '.$id);}
try{
 $pdo->exec('CREATE DATABASE `'.$name.'`');$pdo->exec('USE `'.$name.'`');
 $pdo->exec('CREATE TABLE station_profile(station_id INT,oqrs INT)');$pdo->exec('INSERT INTO station_profile VALUES(1,1)');
 $pdo->exec('CREATE TABLE TABLE_HRD_CONTACTS_V01(COL_PRIMARY_KEY BIGINT,COL_CALL VARCHAR(32),COL_TIME_ON DATETIME,station_id INT,COL_BAND VARCHAR(10),COL_MODE VARCHAR(12),COL_SUBMODE VARCHAR(12),COL_QSL_RCVD VARCHAR(2),COL_QSLRDATE DATETIME,COL_EQSL_QSL_RCVD VARCHAR(2),COL_EQSL_QSLRDATE DATETIME)');
 $pdo->exec("INSERT INTO TABLE_HRD_CONTACTS_V01 VALUES(1,'TEST1','2026-01-01 12:00:00',1,'20m','SSB',NULL,'N',NULL,'Y',NULL)");
 $pdo->exec('CREATE TABLE qsl_images(qsoid BIGINT)');$pdo->exec('CREATE TABLE eQSL_images(qso_id BIGINT)');
 $pdo->exec('CREATE TABLE oqrs(id INT,`date` DATE,`time` TIME,band VARCHAR(10),mode VARCHAR(12),requestcallsign VARCHAR(32),station_id INT,note TEXT,email TEXT,qslroute CHAR(1),status INT,qsoid BIGINT)');
 $data=['wavelog'=>['token'=>'wl2_do_not_return','site_url'=>'https://example.test'],'oqrs'=>['station_ids'=>[1],'database'=>['password'=>'do-not-return-db-password']]];
 $connect=fn($c)=>$pdo;$sample=['id'=>1,'call'=>'TEST1','qso_date'=>'2026-01-01 12:00:00','station_id'=>1];
 $fetch=fn($data,$resource)=>['data'=>$resource==='token'?['id'=>1]:[$sample]];
 $before=$pdo->query('SELECT * FROM TABLE_HRD_CONTACTS_V01')->fetchAll();
 $r=integration_diagnose($data,$connect,$fetch);
 diag_check($r['ok']&&count($r['checks'])===11,'Success checklist');
 diag_check(diag_item($r,'identity')['status']==='pass','Identity verified');
 diag_check(diag_item($r,'write_permissions')['status']==='skip','Write permission not falsely claimed');
 diag_check(diag_item($r,'database_tls')['status']==='warn','Unencrypted connection warning');
 diag_check(!str_contains(json_encode($r),'do_not_return')&&!str_contains(json_encode($r),'do-not-return-db-password'),'Secrets leaked');
 $pdo->exec('RENAME TABLE qsl_images TO hidden_images');$r=integration_diagnose($data,$connect,$fetch);
 diag_check(!$r['ok']&&diag_item($r,'paper_images')['code']==='TABLE_NOT_FOUND','Missing table');
 diag_check(diag_item($r,'eqsl_images')['status']==='pass'&&diag_item($r,'api_qso')['status']==='pass','Independent checks');$pdo->exec('RENAME TABLE hidden_images TO qsl_images');
 $pdo->exec('ALTER TABLE qsl_images CHANGE qsoid wrong_column BIGINT');$r=integration_diagnose($data,$connect,$fetch);diag_check(diag_item($r,'paper_images')['code']==='COLUMN_NOT_FOUND','Missing column');$pdo->exec('ALTER TABLE qsl_images CHANGE wrong_column qsoid BIGINT');
 $pdo->exec('UPDATE station_profile SET oqrs=0');$r=integration_diagnose($data,$connect,$fetch);diag_check(diag_item($r,'stations')['code']==='OQRS_DISABLED','OQRS disabled');$pdo->exec('UPDATE station_profile SET oqrs=1');
 $bad=$data;$bad['oqrs']['station_ids']=[2];$r=integration_diagnose($bad,$connect,$fetch);diag_check(diag_item($r,'stations')['code']==='STATION_NOT_FOUND','Missing station');diag_check(diag_item($r,'api_qso')['code']==='API_QSO_SCOPE_INVALID','API scope violation');
 $r=integration_diagnose($data,fn()=>throw new RuntimeException('sensitive-failure'),$fetch);diag_check(diag_item($r,'database')['status']==='fail'&&diag_item($r,'api_qso')['status']==='pass','DB failure does not stop API');diag_check(!str_contains(json_encode($r),'sensitive-failure'),'Exception content leaked');
 foreach(['API_HTTP_401','API_HTTP_403','API_HTTP_404','API_TIMEOUT','API_TLS_FAILED','API_RESPONSE_INVALID'] as $code){$r=integration_diagnose($data,$connect,fn()=>['error'=>$code]);diag_check(diag_item($r,'api_token')['code']===$code&&diag_item($r,'database')['status']==='pass','API error mapping '.$code);}
 $r=integration_diagnose($data,$connect,fn()=>['data'=>[]]);diag_check(diag_item($r,'identity')['code']==='NO_QSO_SAMPLE','Empty QSO not false identity success');
 $sample['call']='WRONG';$badFetch=fn($d,$resource)=>['data'=>$resource==='token'?[]:[$sample]];$r=integration_diagnose($data,$connect,$badFetch);diag_check(diag_item($r,'identity')['code']==='IDENTITY_MISMATCH','Different database');
 diag_check($pdo->query('SELECT * FROM TABLE_HRD_CONTACTS_V01')->fetchAll()===$before,'QSO changed');diag_check((int)$pdo->query('SELECT COUNT(*) FROM oqrs')->fetchColumn()===0,'OQRS written');
 echo "PASS: $count independent diagnostic, redaction, scope, missing tables/columns, API errors, TLS, empty QSO and no remote write checks. Temporary database and mock API only.\n";
}finally{$pdo->exec('DROP DATABASE IF EXISTS `'.$name.'`');}
