<?php
declare(strict_types=1);
require_once __DIR__.'/credential-vault.php';
require_once __DIR__.'/oqrs.php';
function migration_verify_connection(#[SensitiveParameter] array $data): array {
    $remote=oqrs_db($data['oqrs']);
    if((int)$remote->query('SELECT 1')->fetchColumn()!==1)throw new RuntimeException('DATABASE_PROBE_FAILED');
    $ids=array_map('intval',$data['oqrs']['station_ids']??[]);
    if(!$ids)throw new RuntimeException('STATION_SCOPE_EMPTY');
    $s=$remote->prepare('SELECT station_id FROM station_profile WHERE station_id IN ('.implode(',',array_fill(0,count($ids),'?')).')');$s->execute($ids);
    if(array_diff($ids,array_map('intval',$s->fetchAll(PDO::FETCH_COLUMN))))throw new RuntimeException('STATION_SCOPE_MISMATCH');
    $w=$data['wavelog'];$base=rtrim($w['base_url']??'','/');if($base==='')$base=rtrim($w['site_url'],'/').'/api/v2';
    if(parse_url($base,PHP_URL_SCHEME)!=='https')throw new RuntimeException('HTTPS_REQUIRED');
    $api=[];$sample=null;
    foreach(['token','qso'] as $resource){
        $url=$base.'/'.$resource.($resource==='qso'?'?'.http_build_query(['station_id'=>implode(',',$ids),'per_page'=>1]):'');
        $curl=curl_init($url);
        curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>25,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Accept: application/json','Authorization: Bearer '.$w['token']]]);
        if(empty($data['trusted'])){
            require_once __DIR__.'/integration-settings.php';$host=parse_url($base,PHP_URL_HOST);$ip=integration_public_ips($host)[0];curl_setopt($curl,CURLOPT_RESOLVE,[$host.':'.(parse_url($base,PHP_URL_PORT)?:443).':'.(str_contains($ip,':')?'['.$ip.']':$ip)]);
        }
        $raw=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_HTTP_CODE);$errno=curl_errno($curl);curl_close($curl);
        if($raw===false)throw new RuntimeException('API_TRANSPORT_ERROR_'.$errno);
        $body=json_decode($raw,true);if($status!==200||!is_array($body)||!isset($body['data']))throw new RuntimeException('API_'.$resource.'_HTTP_'.$status);
        if($resource==='qso'){
            foreach($body['data'] as $row)if(!in_array((int)($row['station_id']??0),$ids,true))throw new RuntimeException('API_STATION_SCOPE_MISMATCH');
            $sample=$body['data'][0]??null;
        }
        $api[$resource]=$status;
    }
    if($sample){
        $table=$data['oqrs']['qso_table']??'TABLE_HRD_CONTACTS_V01';if(!preg_match('/^[A-Za-z0-9_]+$/D',$table))throw new RuntimeException('QSO_TABLE_INVALID');
        $s=$remote->prepare('SELECT COL_CALL,COL_TIME_ON,station_id FROM `'.$table.'` WHERE COL_PRIMARY_KEY=?');$s->execute([$sample['id']]);$row=$s->fetch();
        if(!$row||strtoupper($row['COL_CALL'])!==strtoupper($sample['call'])||(int)$row['station_id']!==(int)$sample['station_id']||substr($row['COL_TIME_ON'],0,10)!==substr($sample['qso_date'],0,10))throw new RuntimeException('API_DATABASE_IDENTITY_MISMATCH');
    }
    $ssl=$remote->query("SHOW STATUS LIKE 'Ssl_cipher'")->fetch(PDO::FETCH_NUM);
    return ['database'=>'connected','station_scope'=>'verified','api'=>$api,'qso_identity'=>$sample?'verified':'no_qso_sample','database_tls'=>!empty($ssl[1])];
}
function migration_atomic_write(string $path,#[SensitiveParameter] string $content): void {
    $temp=dirname($path).'/.credential-stage-'.bin2hex(random_bytes(12)).'.php';$file=@fopen($temp,'x');
    if(!$file)throw new RuntimeException('CANNOT_STAGE_CONFIG');
    try{if(fwrite($file,$content)!==strlen($content)||!fflush($file))throw new RuntimeException('CONFIG_WRITE_FAILED');}finally{fclose($file);}
    @chmod($temp,0600);
    if(!@rename($temp,$path)){@unlink($temp);throw new RuntimeException('CONFIG_REPLACE_FAILED');}
    if(function_exists('opcache_invalidate'))opcache_invalidate($path,true);
}
function migration_config_code(string $path,string $root,#[SensitiveParameter] array $config,bool $partial=false): string {
    $relative=str_replace('\\','/',substr($path,strlen($root)+1));$owner='config:'.$relative;
    $payload=$partial?($config['wavelog']??[]):$config;$envelope=vault_seal($owner,$payload,$root);
    if(vault_open($owner,$envelope,$root)!==$payload)throw new RuntimeException('CONFIG_ROUNDTRIP_FAILED');
    $backend=dirname($path)===$root.DIRECTORY_SEPARATOR.'backend'||dirname($path)===$root.'/backend';
    $lib=$backend?"__DIR__.'/lib/credential-vault.php'":"__DIR__.'/../lib/credential-vault.php'";
    $open='vault_open('.var_export($owner,true).','.var_export($envelope,true).','.($backend?'dirname(__DIR__)':'dirname(__DIR__,2)').')';
    if($partial){$config['wavelog']=[];$return='array_replace('.var_export($config,true).", ['wavelog'=>".$open.'])';}else $return=$open;
    return "<?php\ndeclare(strict_types=1);\nif(!function_exists('vault_open'))require_once ".$lib.";\nreturn ".$return.";\n";
}
