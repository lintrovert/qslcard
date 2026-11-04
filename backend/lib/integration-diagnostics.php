<?php
declare(strict_types=1);
require_once __DIR__.'/integration-settings.php';
require_once __DIR__.'/wavelog-receipt.php';
function integration_probe_api(#[SensitiveParameter] array $data,string $resource): array {
    $w=$data['wavelog'];$base=rtrim($w['base_url']??'','/');if($base==='')$base=rtrim($w['site_url'],'/').'/api/v2';
    if(parse_url($base,PHP_URL_SCHEME)!=='https')return ['error'=>'API_HTTPS_REQUIRED'];
    $query=$resource==='qso'?'?'.http_build_query(['station_id'=>implode(',',$data['oqrs']['station_ids']),'per_page'=>1]):'';
    $curl=curl_init($base.'/'.$resource.$query);
    try{
        curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>6,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_HTTPHEADER=>['Accept: application/json','Authorization: Bearer '.$w['token']]]);
        if(empty($data['trusted'])){
            try{$host=parse_url($base,PHP_URL_HOST);$ip=integration_public_ips($host)[0];}
            catch(Throwable $e){return ['error'=>'API_ADDRESS_REJECTED'];}
            curl_setopt($curl,CURLOPT_RESOLVE,[$host.':'.(parse_url($base,PHP_URL_PORT)?:443).':'.(str_contains($ip,':')?'['.$ip.']':$ip)]);
        }
        $raw=curl_exec($curl);$errno=curl_errno($curl);$status=(int)curl_getinfo($curl,CURLINFO_HTTP_CODE);
        if($raw===false)return ['error'=>in_array($errno,[35,51,58,60,77,83],true)?'API_TLS_FAILED':($errno===28?'API_TIMEOUT':'API_CONNECTION_FAILED')];
        if($status!==200)return ['error'=>'API_HTTP_'.$status];
        $body=json_decode($raw,true);if(!is_array($body)||!isset($body['data'])||!is_array($body['data']))return ['error'=>'API_RESPONSE_INVALID'];
        return ['data'=>$body['data']];
    }finally{curl_close($curl);}
}
function integration_api_message(string $code): string {
    $messages=[
        'API_HTTP_401'=>'API 密钥无效或已过期，请更换 API v2 密钥。',
        'API_HTTP_403'=>'API 权限不足或台站不属于密钥持有人，请检查 qso:read 权限和台站编号。',
        'API_HTTP_404'=>'API 路径不存在，请检查 /api/v2 或 /index.php/api/v2 地址。',
        'API_HTTP_429'=>'Wavelog 请求限流，请稍后重试。',
        'API_HTTPS_REQUIRED'=>'API 必须使用 HTTPS 地址。',
        'API_TLS_FAILED'=>'HTTPS 证书验证失败，请检查证书链、域名和服务器 CA 配置。',
        'API_TIMEOUT'=>'API 连接超时，请检查网络、地址和 Wavelog 服务状态。',
        'API_CONNECTION_FAILED'=>'无法连接 API，请检查 DNS、网络和服务监听状态。',
        'API_ADDRESS_REJECTED'=>'API 域名无法解析，或解析到不允许的本机/私网地址，请联系主管理员。',
        'API_RESPONSE_INVALID'=>'API 未返回有效 JSON 数据，请检查 API 地址、反向代理及 Wavelog 版本。',
    ];
    return $messages[$code]??'API 返回异常状态，请检查 Wavelog 服务及服务器日志。';
}
function integration_diagnose(#[SensitiveParameter] array $data,?callable $connect=null,?callable $fetch=null): array {
    $connect??=fn($config)=>oqrs_db($config);$fetch??='integration_probe_api';$checks=[];$remote=null;$sample=null;$qsoOk=false;
    $add=function(string $id,string $label,string $status,string $code,string $message)use(&$checks){$checks[]=['id'=>$id,'label'=>$label,'status'=>$status,'code'=>$code,'message'=>$message];};
    $ids=integration_stations($data['oqrs']['station_ids']??[]);$table=$data['oqrs']['qso_table']??'TABLE_HRD_CONTACTS_V01';
    if(!is_string($table)||!preg_match('/^[A-Za-z0-9_]+$/D',$table))throw new InvalidArgumentException('QSO 表名无效。');
    try{$remote=$connect($data['oqrs']+['trusted'=>!empty($data['trusted'])]);$remote->query('SELECT 1');$add('database','数据库连接','pass','DB_CONNECTED','已成功连接数据库。');}
    catch(Throwable $e){$p=receipt_db_problem($e,'数据库连接',true);$add('database','数据库连接','fail',$p['code'],$p['message'].' '.$p['debug']);}
    $queries=[
        'qso_fields'=>['QSO 与收妥字段','SELECT COL_PRIMARY_KEY,COL_CALL,COL_TIME_ON,station_id,COL_BAND,COL_MODE,COL_SUBMODE,COL_QSL_RCVD,COL_QSLRDATE,COL_EQSL_QSL_RCVD,COL_EQSL_QSLRDATE FROM `'.$table.'` WHERE 1=0'],
        'paper_images'=>['QSL卡图片表','SELECT qsoid FROM qsl_images WHERE 1=0'],
        'eqsl_images'=>['eQSL卡图片表','SELECT qso_id FROM eQSL_images WHERE 1=0'],
        'oqrs'=>['QSL卡申请表','SELECT id,`date`,`time`,band,mode,requestcallsign,station_id,note,email,qslroute,status,qsoid FROM oqrs WHERE 1=0'],
    ];
    foreach($queries as $id=>[$label,$sql]){
        if(!$remote){$add($id,$label,'skip','DB_UNAVAILABLE','数据库连接失败，未执行此项。');continue;}
        try{$remote->query($sql);$add($id,$label,'pass','READ_OK','所需字段存在，当前账号可读取。');}
        catch(Throwable $e){$p=receipt_db_problem($e,$label);$add($id,$label,'fail',$p['code'],$p['message'].' '.$p['debug']);}
    }
    if($remote){
        try{
            $s=$remote->prepare('SELECT station_id,oqrs FROM station_profile WHERE station_id IN ('.implode(',',array_fill(0,count($ids),'?')).')');$s->execute($ids);$rows=$s->fetchAll(PDO::FETCH_ASSOC);
            if(array_diff($ids,array_map('intval',array_column($rows,'station_id'))))$add('stations','台站范围','fail','STATION_NOT_FOUND','部分授权台站编号不存在，请核对当前数据库和台站白名单。');
            elseif(array_filter($rows,fn($r)=>(int)$r['oqrs']!==1))$add('stations','台站范围','warn','OQRS_DISABLED','台站存在，但部分台站尚未在 Wavelog 开启 OQRS，不能接收QSL卡申请。');
            else $add('stations','台站范围','pass','STATIONS_OK','所有授权台站存在，且已开启 OQRS。');
        }catch(Throwable $e){$p=receipt_db_problem($e,'station_profile');$add('stations','台站范围','fail',$p['code'],$p['message'].' '.$p['debug']);}
        try{$ssl=$remote->query("SHOW STATUS LIKE 'Ssl_cipher'")->fetch(PDO::FETCH_NUM);$tls=!empty($ssl[1]);$add('database_tls','数据库传输加密',$tls?'pass':'warn',$tls?'DB_TLS_ACTIVE':'DB_TLS_INACTIVE',$tls?'当前数据库连接已启用 TLS。':'当前数据库连接未启用 TLS。凭据落盘加密不保护传输；公网连接应配置 TLS 或使用私网。');}
        catch(Throwable $e){$add('database_tls','数据库传输加密','warn','DB_TLS_UNKNOWN','无法读取 TLS 状态，请在数据库服务端检查连接加密设置。');}
    }else{
        $add('stations','台站范围','skip','DB_UNAVAILABLE','数据库连接失败，未执行此项。');$add('database_tls','数据库传输加密','skip','DB_UNAVAILABLE','数据库连接失败，无法判断传输加密。');
    }
    foreach(['token'=>'API 密钥','qso'=>'API QSO 读取'] as $resource=>$label){
        try{$response=$fetch($data,$resource);}catch(Throwable $e){$response=['error'=>'API_CONNECTION_FAILED'];}
        if(isset($response['error'])){$code=$response['error'];$add('api_'.$resource,$label,'fail',$code,integration_api_message($code));continue;}
        if($resource==='qso'){
            $rows=$response['data']??null;$valid=is_array($rows)&&array_is_list($rows);
            if($valid)foreach($rows as $row)if(!is_array($row)||!in_array((int)($row['station_id']??0),$ids,true)||empty($row['id'])||!is_string($row['call']??null)||!is_string($row['qso_date']??null))$valid=false;
            if(!$valid){$add('api_qso',$label,'fail','API_QSO_SCOPE_INVALID','API 返回的 QSO 缺少身份字段或超出台站白名单，请核对 API 和数据库所属站点。');continue;}
            $sample=$rows[0]??null;$qsoOk=true;
        }
        $add('api_'.$resource,$label,'pass','API_OK',$resource==='token'?'API 密钥验证成功。':'API QSO 读取成功，返回范围符合台站白名单。');
    }
    if($remote&&$sample){
        try{
            $s=$remote->prepare('SELECT COL_CALL,COL_TIME_ON,station_id FROM `'.$table.'` WHERE COL_PRIMARY_KEY=? AND station_id IN ('.implode(',',array_fill(0,count($ids),'?')).')');$s->execute(array_merge([$sample['id']],$ids));$row=$s->fetch(PDO::FETCH_ASSOC);
            $match=$row&&strtoupper($row['COL_CALL'])===strtoupper($sample['call'])&&(int)$row['station_id']===(int)$sample['station_id']&&substr($row['COL_TIME_ON'],0,10)===substr($sample['qso_date'],0,10);
            $add('identity','API 与数据库一致性',$match?'pass':'fail',$match?'IDENTITY_OK':'IDENTITY_MISMATCH',$match?'抽样 QSO 的编号、呼号、日期和台站一致。':'相同编号的抽样 QSO 不一致或不存在，请检查 API 与数据库是否为同一 Wavelog。');
        }catch(Throwable $e){$p=receipt_db_problem($e,'QSO 身份核对');$add('identity','API 与数据库一致性','fail',$p['code'],$p['message'].' '.$p['debug']);}
    }else $add('identity','API 与数据库一致性','skip',$qsoOk&&!$sample?'NO_QSO_SAMPLE':'DEPENDENCY_FAILED',$qsoOk&&!$sample?'API 暂无 QSO，无法进行抽样一致性核对。':'API 或数据库检查未通过，未执行抽样核对。');
    $add('write_permissions','写入权限','skip','READ_ONLY_TEST','本次未执行 INSERT / UPDATE，不代表已验证申请提交或收妥更新权限。');
    return ['ok'=>!array_filter($checks,fn($c)=>$c['status']==='fail'),'checks'=>$checks,'checked_at'=>gmdate('c')];
}
