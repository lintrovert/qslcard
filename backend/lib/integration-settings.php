<?php
declare(strict_types=1);
require_once __DIR__.'/credential-vault.php';
function integration_owner(): string {return $GLOBALS['platform_tenant']['id']??'root';}
function integration_row(string $owner): ?array {
    $s=platform_db()->prepare('SELECT owner,mode,envelope,updated_at FROM qsl_integrations WHERE owner=?');$s->execute([$owner]);return $s->fetch()?:null;
}
function integration_stations($value): array {
    if(is_string($value))$value=preg_split('/[\s,]+/',trim($value),-1,PREG_SPLIT_NO_EMPTY);
    if(!is_array($value)||!$value||count($value)>100)throw new InvalidArgumentException('请填写 1–100 个台站编号，以逗号分隔。');
    $ids=[];foreach($value as $id){$n=filter_var($id,FILTER_VALIDATE_INT);if($n===false||$n<1||$n>2147483647)throw new InvalidArgumentException('台站编号须为正整数。');$ids[]=$n;}return array_values(array_unique($ids));
}
function integration_validate(#[SensitiveParameter] array $input,bool $trusted=false): array {
    $mode=$input['mode']??'none';
    if(!in_array($mode,['none','own','requested'],true))throw new InvalidArgumentException('Wavelog 配置方式无效。');
    if($mode!=='own')return ['mode'=>$mode,'data'=>null];
    $limits=['site_url'=>1000,'base_url'=>1000,'token'=>512,'host'=>253,'database'=>64,'username'=>128,'password'=>1024,'callsign'=>32];$out=[];
    foreach($limits as $key=>$limit){$v=$input[$key]??'';if(!is_string($v)||strlen($v)>$limit||str_contains($v,"\0"))throw new InvalidArgumentException('Wavelog 字段格式无效：'.$key);$out[$key]=in_array($key,['password','token'],true)?$v:trim($v);}
    foreach(['site_url','base_url'] as $field){if($field==='base_url'&&$out[$field]==='')$out[$field]=rtrim($out['site_url'],'/').'/api/v2';$u=parse_url($out[$field]);if(!$u||($u['scheme']??'')!=='https'||empty($u['host'])||isset($u['user'])||isset($u['pass'])||isset($u['query'])||isset($u['fragment'])||preg_match('/[\x00-\x20\\\\]/',$out[$field]))throw new InvalidArgumentException('Wavelog 地址须为不含账号、查询串或片段的 HTTPS 地址。');}
    if(strtolower(parse_url($out['site_url'],PHP_URL_HOST))!==strtolower(parse_url($out['base_url'],PHP_URL_HOST)))throw new InvalidArgumentException('API 地址必须与 Wavelog 站点使用相同主机。');
    if(!preg_match('/^wl2_[A-Za-z0-9_-]+$/D',$out['token']))throw new InvalidArgumentException('请填写 Wavelog API v2 密钥（wl2_ 开头）。');
    if(!preg_match('/^[A-Za-z0-9.-]+$/D',$out['host'])||!preg_match('/^[A-Za-z0-9_-]+$/D',$out['database'])||$out['username']==='')throw new InvalidArgumentException('数据库主机、库名或账号格式无效。');
    $port=filter_var($input['port']??3306,FILTER_VALIDATE_INT);if(!$port||$port<1||$port>65535)throw new InvalidArgumentException('数据库端口无效。');
    if(!$trusted){foreach([$out['host'],parse_url($out['site_url'],PHP_URL_HOST)] as $host)if(strtolower(rtrim($host,'.'))==='localhost'||(filter_var($host,FILTER_VALIDATE_IP)&&!integration_is_public_ip($host)))throw new InvalidArgumentException('普通账号不能连接本机、私网或保留地址，请联系主管理员。');}
    return ['mode'=>'own','data'=>['wavelog'=>['site_url'=>rtrim($out['site_url'],'/'),'base_url'=>rtrim($out['base_url'],'/'),'token'=>$out['token'],'callsign'=>strtoupper($out['callsign'])],
        'oqrs'=>['enabled'=>true,'station_ids'=>integration_stations($input['station_ids']??[]),'database'=>['host'=>$out['host'],'port'=>$port,'database'=>$out['database'],'username'=>$out['username'],'password'=>$out['password']],'qso_table'=>'TABLE_HRD_CONTACTS_V01'], 'trusted'=>$trusted]];
}
function integration_write(string $owner,#[SensitiveParameter] array $prepared,string $actor): void {
    if($owner!=='root'&&!preg_match('/^[a-f0-9]{32}$/D',$owner))throw new InvalidArgumentException('账号编号无效。');
    $envelope=$prepared['data']===null?null:vault_seal($owner,$prepared['data']);
    $pdo=platform_db();$pdo->prepare('INSERT INTO qsl_integrations(owner,mode,envelope,updated_at) VALUES(?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE mode=VALUES(mode),envelope=VALUES(envelope),updated_at=VALUES(updated_at)')->execute([$owner,$prepared['mode'],$envelope]);
    $pdo->prepare('INSERT INTO qsl_integration_audit(actor,owner,action,created_at) VALUES(?,?,?,UTC_TIMESTAMP())')->execute([$actor,$owner,'save_'.$prepared['mode']]);
    if(function_exists('qsl_public_cache_bump'))qsl_public_cache_bump();   // stations and request page follow the new bridge at once
}
function integration_legacy(string $owner): array {
    if($owner!=='root'){
        $path=__DIR__.'/../tenant-config/'.$owner.'.php';$data=is_file($path)?require $path:[];
    }else{
        $root=$GLOBALS['platform_root_config'];$path=__DIR__.'/../oqrs.config.php';
        $data=['wavelog'=>$root['wavelog']??[],'oqrs'=>is_file($path)?require $path:[],'trusted'=>true];
    }
    if(!empty($data['oqrs']['database_config'])&&is_readable($data['oqrs']['database_config'])){$data['oqrs']['database']=require $data['oqrs']['database_config'];unset($data['oqrs']['database_config']);}
    return $data;
}
function integration_load(string $owner): array {
    $row=integration_row($owner);
    if(!$row)return integration_legacy($owner);
    if(!in_array($row['mode'],['own','shared'],true))return [];
    $data=vault_open($owner,$row['envelope']);
    if($row['mode']==='shared'){
        $root=integration_load('root');$allowed=$root['oqrs']['station_ids']??[];
        $ids=array_values(array_intersect($data['station_ids']??[],$allowed));
        if(!$ids||count($ids)!==count($data['station_ids']??[]))return [];
        $root['oqrs']['station_ids']=$ids;$root['wavelog']['station_ids']=$ids;$root['shared']=true;return $root;
    }
    return $data;
}
function integration_ready(array $data): bool {
    $w=$data['wavelog']??[];$o=$data['oqrs']??[];$d=$o['database']??[];
    return !empty($w['site_url'])&&!empty($w['token'])&&!empty($d['host'])&&!empty($d['database'])&&!empty($d['username'])&&!empty($o['station_ids']);
}
function integration_metadata(string $owner): array {
    $r=integration_row($owner);$mode=$r['mode']??'none';
    if(!$r)$mode=integration_ready(integration_legacy($owner))?'legacy':'none';
    return ['mode'=>$mode,'configured'=>in_array($mode,['own','shared','legacy'],true),'updated_at'=>$r['updated_at']??null];
}
function integration_context(): void {
    if(defined('QSL_RECOVERY_CONTEXT')&&QSL_RECOVERY_CONTEXT)return;
    if(basename($_SERVER['SCRIPT_NAME']??'')==='cards.php'&&($_SERVER['REQUEST_METHOD']??'GET')==='GET')return;
    // the QRZ widget naming its station (/widgets/qcr/BA1TEST) needs no Wavelog bridge: no database work at all
    if(basename($_SERVER['SCRIPT_NAME']??'')==='widget.php'&&is_string($_GET['station']??null)&&preg_match('/^[A-Za-z0-9][A-Za-z0-9\/]{1,31}$/D',$_GET['station']))return;
    if(in_array(basename($_SERVER['SCRIPT_NAME']??''),['auth.php','account.php','account-security.php','account-sessions.php','security-events.php','settings.php','appearance.php','map-settings.php','card-images.php','received.php','email-verification.php','password-reset.php','public.php'],true))return;
    $owner=integration_owner();$data=integration_load($owner);$ready=integration_ready($data);
    $GLOBALS['integration_ready']=$ready;$GLOBALS['integration_active']=$data;
    $GLOBALS['config']['wavelog']=$ready?($data['wavelog']+['managed'=>true,'trusted'=>!empty($data['trusted'])]):[];
    if($ready){$GLOBALS['config']['wavelog']['station_ids']=$data['oqrs']['station_ids'];$GLOBALS['active_oqrs']=$data['oqrs']+['trusted'=>!empty($data['trusted'])];}else $GLOBALS['active_oqrs']=['enabled'=>false,'station_ids'=>[]];
    // (the request page's station list answers even when this site itself has no Wavelog: members may)
    $directory=basename($_SERVER['SCRIPT_NAME']??'')==='oqrs.php'&&($_GET['action']??'')==='directory';
    if(in_array(basename($_SERVER['SCRIPT_NAME']??''),['wavelog.php','widgets.php','oqrs.php','request-options.php','eqsl-proofs.php','qso-receipt.php','reply-plans.php'],true)&&!$ready&&!$directory)json_response(['error'=>'尚未配置 Wavelog，请在账号设置填写，或联系主管理员授权。','code'=>'WAVELOG_NOT_CONFIGURED'],404);
}
function integration_is_public_ip(string $ip): bool {
    if(!defined('FILTER_FLAG_GLOBAL_RANGE')||!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_GLOBAL_RANGE|FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE))return false;
    $packed=inet_pton($ip);
    if($packed===false)return false;
    return strlen($packed)===4 ? ord($packed[0])<224 : (ord($packed[0])&0xe0)===0x20;
}
function integration_public_ips(string $host): array {
    $ips=filter_var($host,FILTER_VALIDATE_IP)?[$host]:array_column(dns_get_record($host,DNS_A|DNS_AAAA)?:[],'ip');
    if(!filter_var($host,FILTER_VALIDATE_IP))foreach(dns_get_record($host,DNS_AAAA)?:[] as $row)if(isset($row['ipv6']))$ips[]=$row['ipv6'];
    $ips=array_values(array_unique($ips));if(!$ips)throw new RuntimeException('Integration DNS unavailable');
    foreach($ips as $ip)if(!integration_is_public_ip($ip))throw new RuntimeException('Integration private address rejected');
    return $ips;
}
