<?php
declare(strict_types=1);
require_once __DIR__.'/wavelog.php';
require_once __DIR__.'/oqrs.php';
require_once __DIR__.'/local-cache.php';

function wavelog_database_scope(array $config): string {
    $database=$config['database']??(require $config['database_config']);
    return hash('sha256',json_encode([$GLOBALS['platform_tenant']['id']??'root',qsl_cache_database_key(app_config()['db']),qsl_cache_database_key($database),$config['station_ids']??[],$config['qso_table']??'TABLE_HRD_CONTACTS_V01',wavelog_source()],JSON_THROW_ON_ERROR));
}

function wavelog_database_invalidate(array $config): void {
    if(!function_exists('app_config'))return;
    qsl_cache_write('wavelog-generation',wavelog_database_scope($config),['value'=>bin2hex(random_bytes(16))],600);
}

function wavelog_database_query(PDO $pdo, array $config, string $resource, array $query, string $keyword): array {
    if(!in_array($resource,['qso','confirmation'],true))throw new InvalidArgumentException('不支持的日志类型。');
    $ids=array_values(array_filter(array_unique(array_map('intval',$config['station_ids']??[])),static fn($id)=>$id>0));
    if(!$ids)throw new InvalidArgumentException('尚未配置可读取的台站。');
    if(isset($query['station_id'])) {
        $requested=[];
        foreach(preg_split('/[\s,]+/',trim((string)$query['station_id']),-1,PREG_SPLIT_NO_EMPTY) as $value){$id=filter_var($value,FILTER_VALIDATE_INT);if(!$id||$id<1)throw new InvalidArgumentException('台站编号无效。');$requested[]=$id;}
        $requested=array_values(array_unique($requested));if(!$requested)throw new InvalidArgumentException('台站编号无效。');
        if(array_diff($requested,$ids))throw new InvalidArgumentException('请求的台站不在授权范围内。');
        $ids=$requested;
    }
    $table=$config['qso_table']??'TABLE_HRD_CONTACTS_V01';
    if(!is_string($table)||!preg_match('/^[A-Za-z0-9_]+$/D',$table))throw new InvalidArgumentException('QSO 表名无效。');
    $where=['q.station_id IN ('.implode(',',array_fill(0,count($ids),'?')).')'];$params=$ids;
    $bounds=[];
    foreach(['qso_since','qso_until'] as $key) {
        if(!isset($query[$key]))continue;
        $value=$query[$key];
        if(!is_string($value)||!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}(?:[ T][0-9]{2}:[0-9]{2})?$/D',$value))throw new InvalidArgumentException('通联时间格式应为 YYYY-MM-DD 或 YYYY-MM-DD HH:mm。');
        $value=str_replace('T',' ',$value);$hasTime=strlen($value)===16;$format=$hasTime?'Y-m-d H:i':'Y-m-d';
        $date=DateTimeImmutable::createFromFormat('!'.$format,$value,new DateTimeZone('UTC'));
        if(!$date||$date->format($format)!==$value)throw new InvalidArgumentException('请填写有效的通联日期和时间。');
        $bound=$key==='qso_since'?$date:$date->modify($hasTime?'+1 minute':'+1 day');$bounds[$key]=$bound;
        $where[]='q.COL_TIME_ON '.($key==='qso_since'?'>= ?':'< ?');
        $params[]=$bound->format('Y-m-d H:i:s');
    }
    if(isset($bounds['qso_since'],$bounds['qso_until'])&&$bounds['qso_since']>=$bounds['qso_until'])throw new InvalidArgumentException('起始通联时间不能晚于结束时间。');
    if(isset($query['band'])){$where[]='q.COL_BAND=?';$params[]=$query['band'];}
    if(isset($query['mode'])){$where[]='(q.COL_MODE=? OR q.COL_SUBMODE=?)';$params[]=$query['mode'];$params[]=$query['mode'];}
    $keyword=$keyword!==''?$keyword:trim((string)($query['callsign']??''));
    if($keyword!==''){$where[]="q.COL_CALL LIKE ? ESCAPE '!'";$params[]='%'.strtr($keyword,['!'=>'!!','%'=>'!%','_'=>'!_']).'%';}
    if($resource==='confirmation')$where[]="q.COL_QSL_RCVD IN ('Y','V')";
    $page=max(1,min(100000,(int)($query['page']??1)));$perPage=max(1,min(100,(int)($query['per_page']??25)));$offset=($page-1)*$perPage;
    $from=' FROM `'.$table.'` q WHERE '.implode(' AND ',$where);
    $s=$pdo->prepare('SELECT COUNT(*)'.$from);$s->execute($params);$total=(int)$s->fetchColumn();
    $columns='q.COL_PRIMARY_KEY AS id,q.station_id,q.COL_TIME_ON AS qso_date,q.COL_CALL AS `call`,q.COL_FREQ AS frequency_hz,q.COL_FREQ_RX AS frequency_rx_hz,q.COL_BAND AS band,q.COL_MODE AS mode,q.COL_SUBMODE AS submode,q.COL_RST_SENT AS rst_sent,q.COL_RST_RCVD AS rst_rcvd,q.COL_GRIDSQUARE AS gridsquare';
    if($resource==='confirmation')$columns.=',q.COL_QSLRDATE AS confirmation_date';
    $s=$pdo->prepare('SELECT '.$columns.$from.' ORDER BY q.COL_TIME_ON DESC,q.COL_PRIMARY_KEY DESC LIMIT '.$perPage.' OFFSET '.$offset);$s->execute($params);$rows=$s->fetchAll();
    foreach($rows as &$row){$row['id']=(int)$row['id'];$row['station_id']=(int)$row['station_id'];if($resource==='confirmation'){$row['qso_id']=$row['id'];$row['type']='qsl';}}unset($row);
    return ['data'=>$rows,'meta'=>['page'=>$page,'per_page'=>$perPage,'count'=>count($rows),'total'=>$total,'total_pages'=>(int)ceil($total/$perPage),'has_more'=>$offset+$perPage<$total]];
}

function wavelog_database_page(array $config, string $resource, array $query, string $keyword, bool $refresh=false): array {
    $scope=wavelog_database_scope($config);
    $generation=qsl_cache_read('wavelog-generation',$scope)['data']['value']??'0';
    ksort($query);$key=hash('sha256',json_encode(['frequency-datetime-v2',$scope,$generation,$resource,$query,$keyword],JSON_THROW_ON_ERROR));
    $cached=$refresh?null:qsl_cache_read('wavelog-page',$key);
    if($cached!==null){$body=$cached['data'];$body['meta']['cache']=['hit'=>true,'age'=>max(0,time()-$cached['created']),'ttl'=>30];return $body;}
    $body=wavelog_database_query(oqrs_db($config),$config,$resource,$query,$keyword);
    qsl_cache_write('wavelog-page',$key,$body,30);
    $body['meta']['cache']=['hit'=>false,'age'=>0,'ttl'=>30];return $body;
}

function wavelog_store_page(PDO $pdo, string $source, array $rows): array {
    if(!$rows)return [];
    $ids=[];
    foreach($rows as $row){if(empty($row['id'])||empty($row['call']))throw new RuntimeException('Invalid QSO');$ids[]=(int)$row['id'];}
    $s=$pdo->prepare('SELECT q.qso_id,q.payload,l.card_id FROM wavelog_qsos q LEFT JOIN qsl_wavelog_links l ON l.source=q.source AND l.qso_id=q.qso_id WHERE q.source=? AND q.qso_id IN ('.implode(',',array_fill(0,count($ids),'?')).')');$s->execute(array_merge([$source],$ids));
    $stored=[];foreach($s->fetchAll() as $row)$stored[(int)$row['qso_id']]=$row;
    $changes=[];$params=[];
    foreach($rows as &$row){
        $payload=json_encode($row,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);$old=$stored[(int)$row['id']]??null;
        if(!$old||$old['payload']!==$payload){$changes[]='(?,?,?,?)';array_push($params,$source,$row['id'],$row['call'],$payload);}
        $row['card_id']=$old['card_id']??null;
    }unset($row);
    if($changes)$pdo->prepare('INSERT INTO wavelog_qsos(source,qso_id,call_sign,payload) VALUES '.implode(',',$changes).' ON DUPLICATE KEY UPDATE call_sign=VALUES(call_sign),payload=VALUES(payload),fetched_at=CURRENT_TIMESTAMP')->execute($params);
    return $rows;
}
