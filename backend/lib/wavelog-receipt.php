<?php
declare(strict_types=1);
require_once __DIR__.'/oqrs.php';
function receipt_source(array $config): string {
    $c=$config['database']??(require $config['database_config']);return hash('sha256',json_encode([$c['host'],$c['port'],$c['database']]));
}
function receipt_problem(string $code,string $message,string $debug): array {
    return ['code'=>$code,'message'=>$message,'debug'=>$debug];
}
function receipt_db_problem(Throwable $error,string $context,bool $connecting=false): array {
    $driver=$error instanceof PDOException?(int)($error->errorInfo[1]??0):0;
    $state=(string)$error->getCode();
    error_log('Wavelog receipt debug: context='.$context.' SQLSTATE='.$state.' driver='.$driver);
    if(in_array($driver,[1044,1045,1142,1143,1227],true))return receipt_problem('DB_ACCESS_DENIED','数据库拒绝访问或当前账号缺少读取权限。','Debug：检查 Wavelog 数据库账号、密码、允许来源以及 '.$context.' 的 SELECT 权限。');
    if($driver===1049)return receipt_problem('DB_NOT_FOUND','配置的 Wavelog 数据库不存在。','Debug：检查 Wavelog 数据库配置中的 database 名称。');
    if($state==='42S02'||$driver===1146)return receipt_problem('TABLE_NOT_FOUND',$context.' 所需数据表不存在。','Debug：核对连接的是 Wavelog 原库、表名大小写及版本；检查 '.$context.' 表结构。');
    if($state==='42S22'||$driver===1054)return receipt_problem('COLUMN_NOT_FOUND',$context.' 缺少所需字段，表结构不兼容。','Debug：检查 '.$context.' 字段与当前 Wavelog 版本，勿直接新建空表来消除提示。');
    if($connecting||in_array($driver,[2002,2003,2005,2006,2013,2026],true)||str_starts_with($state,'08'))return receipt_problem('DB_CONNECTION_FAILED','无法建立或维持 Wavelog 数据库连接。','Debug：检查 Wavelog 数据库 host / port、服务运行状态、防火墙、来源白名单及 TLS 设置；查看 PHP 错误日志。');
    return receipt_problem('DB_QUERY_FAILED',$context.' 查询失败。','Debug：查看 PHP 错误日志中的 Wavelog receipt debug，核对 SQLSTATE、数据库权限和表结构。');
}
function receipt_unavailable(array $problem): array {
    $out=['errors'=>[]];foreach(['paper_image','eqsl_image','paper_received','eqsl_received'] as $key){$out[$key]=null;$out['errors'][$key]=$problem;}return $out;
}
function receipt_indicators(PDO $remote,array $config,array $ids): array {
    $ids=array_values(array_filter(array_unique(array_map('intval',$ids)),fn($id)=>$id>0));if(!$ids)return [];
    $stations=array_values(array_filter(array_map('intval',$config['station_ids']??[]),fn($id)=>$id>0));
    if(!$stations)return array_fill_keys($ids,receipt_unavailable(receipt_problem('STATION_SCOPE_EMPTY','尚未配置可读取的台站。','Debug：检查当前账号 Wavelog 配置的 station_ids 白名单。')));
    $table=$config['qso_table']??'TABLE_HRD_CONTACTS_V01';
    if(!is_string($table)||!preg_match('/^[A-Za-z0-9_]+$/D',$table))return array_fill_keys($ids,receipt_unavailable(receipt_problem('QSO_TABLE_INVALID','QSO 表名配置无效。','Debug：检查 qso_table 配置，仅允许字母、数字和下划线。')));
    $where=' WHERE q.COL_PRIMARY_KEY IN ('.implode(',',array_fill(0,count($ids),'?')).') AND q.station_id IN ('.implode(',',array_fill(0,count($stations),'?')).')';
    $params=array_merge($ids,$stations);
    try {
        $s=$remote->prepare("SELECT q.COL_PRIMARY_KEY,q.COL_CALL,q.COL_TIME_ON,q.COL_QSL_RCVD,q.COL_EQSL_QSL_RCVD,EXISTS(SELECT 1 FROM qsl_images p WHERE p.qsoid=q.COL_PRIMARY_KEY) AS paper_image,EXISTS(SELECT 1 FROM eQSL_images e WHERE e.qso_id=q.COL_PRIMARY_KEY) AS eqsl_image FROM `".$table.'` q'.$where);$s->execute($params);
        $fast=array_fill_keys($ids,receipt_unavailable(receipt_problem('QSO_NOT_IN_SCOPE','本账号授权台站中找不到对应 QSO 编号。','Debug：核对 QSO 是否已删除、API 与数据库是否为同一站点，以及 station_ids 是否包含该记录所属台站。')));
        foreach($s->fetchAll() as $row)$fast[(int)$row['COL_PRIMARY_KEY']]=['paper_image'=>(bool)$row['paper_image'],'eqsl_image'=>(bool)$row['eqsl_image'],'paper_received'=>in_array($row['COL_QSL_RCVD'],['Y','V'],true),'eqsl_received'=>in_array($row['COL_EQSL_QSL_RCVD'],['Y','V'],true),'errors'=>[],'identity'=>['call'=>$row['COL_CALL'],'time'=>$row['COL_TIME_ON']]];
        return $fast;
    }catch(PDOException $error){}
    $result=array_fill_keys($ids,receipt_unavailable(receipt_problem('QSO_NOT_IN_SCOPE','本账号授权台站中找不到对应 QSO 编号。','Debug：核对 QSO 是否已删除、API 与数据库是否为同一站点，以及 station_ids 是否包含该记录所属台站。')));
    try{
        $s=$remote->prepare('SELECT q.COL_PRIMARY_KEY,q.COL_CALL,q.COL_TIME_ON FROM `'.$table.'` q'.$where);$s->execute($params);
        foreach($s->fetchAll() as $row)$result[(int)$row['COL_PRIMARY_KEY']]=['paper_image'=>null,'eqsl_image'=>null,'paper_received'=>null,'eqsl_received'=>null,'errors'=>[],'identity'=>['call'=>$row['COL_CALL'],'time'=>$row['COL_TIME_ON']]];
    }catch(Throwable $e){return array_fill_keys($ids,receipt_unavailable(receipt_db_problem($e,'QSO 主表')));}
    // Isolate each query so a missing image table cannot hide valid receipt flags.
    foreach([
        'paper_image'=>['EXISTS(SELECT 1 FROM qsl_images p WHERE p.qsoid=q.COL_PRIMARY_KEY)','qsl_images.qsoid'],
        'eqsl_image'=>['EXISTS(SELECT 1 FROM eQSL_images e WHERE e.qso_id=q.COL_PRIMARY_KEY)','eQSL_images.qso_id'],
        'paper_received'=>['q.COL_QSL_RCVD','QSO.COL_QSL_RCVD'],
        'eqsl_received'=>['q.COL_EQSL_QSL_RCVD','QSO.COL_EQSL_QSL_RCVD'],
    ] as $key=>[$expression,$context]){
        try{
            $s=$remote->prepare('SELECT q.COL_PRIMARY_KEY,'.$expression.' AS value FROM `'.$table.'` q'.$where);$s->execute($params);
            foreach($s->fetchAll() as $row){$id=(int)$row['COL_PRIMARY_KEY'];if(!isset($result[$id]['identity']))continue;$result[$id][$key]=str_ends_with($key,'_image')?(bool)$row['value']:in_array($row['value'],['Y','V'],true);}
        }catch(Throwable $e){$problem=receipt_db_problem($e,$context);foreach($result as &$row)if(isset($row['identity']))$row['errors'][$key]=$problem;unset($row);}
    }
    return $result;
}
function receipt_qso(PDO $remote,array $config,int $id,bool $lock=false): array {
    $ids=array_map('intval',$config['station_ids']??[]);if(!$ids)throw new InvalidArgumentException('尚未配置可操作台站白名单。');
    $table=$config['qso_table']??'TABLE_HRD_CONTACTS_V01';if(!preg_match('/^[A-Za-z0-9_]+$/D',$table))throw new RuntimeException('Invalid QSO table');
    $s=$remote->prepare('SELECT COL_PRIMARY_KEY,COL_CALL,COL_TIME_ON,COL_GRIDSQUARE,COL_FREQ,COL_FREQ_RX,COL_BAND,COL_MODE,COL_SUBMODE,station_id,COL_QSL_SENT,COL_QSL_RCVD,COL_QSLRDATE,COL_EQSL_QSL_RCVD,COL_EQSL_QSLRDATE FROM `'.$table.'` WHERE COL_PRIMARY_KEY=? AND station_id IN ('.implode(',',array_fill(0,count($ids),'?')).')'.($lock?' FOR UPDATE':''));$s->execute(array_merge([$id],$ids));$row=$s->fetch();
    if(!$row)throw new InvalidArgumentException('QSO 不存在或不属于可操作台站。');return $row;
}
function receipt_update(PDO $remote,array $config,int $id,string $kind,bool $received,string $date): void {
    if(!in_array($kind,['paper','eqsl'],true))throw new InvalidArgumentException('收卡类型无效。');
    $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date,new DateTimeZone('UTC'));if(!$parsed||$parsed->format('Y-m-d')!==$date)throw new InvalidArgumentException('收卡日期无效。');
    // One day of slack for stations ahead of UTC (e.g. UTC+8 just after midnight).
    if($received&&$date>gmdate('Y-m-d',time()+86400))throw new InvalidArgumentException('收卡日期不能晚于今天。');
    $table=$config['qso_table']??'TABLE_HRD_CONTACTS_V01';receipt_qso($remote,$config,$id);
    $status=$kind==='paper'?'COL_QSL_RCVD':'COL_EQSL_QSL_RCVD';$dateField=$kind==='paper'?'COL_QSLRDATE':'COL_EQSL_QSLRDATE';
    $stations=array_map('intval',$config['station_ids']);
    $remote->prepare('UPDATE `'.$table.'` SET '.$status.'=?,'.$dateField.'=? WHERE COL_PRIMARY_KEY=? AND station_id IN ('.implode(',',array_fill(0,count($stations),'?')).')')->execute(array_merge([$received?'Y':'N',$received?$date.' 00:00:00':null,$id],$stations));
}
function receipt_approve(PDO $local,array $proof,array $input): array {
    $config=oqrs_config();if(receipt_source($config)!==$proof['source'])throw new InvalidArgumentException('Wavelog 来源已改变，请核对后再审核。');
    $id=filter_var($input['qso_id']??$proof['qso_id'],FILTER_VALIDATE_INT);if(!$id||$id<1)throw new InvalidArgumentException('请填写对应的 Wavelog QSO 编号。');
    $remote=oqrs_db($config);
    $lock='qsl-eqsl-approve-'.$id;$s=$remote->prepare('SELECT GET_LOCK(?,10)');$s->execute([$lock]);if((int)$s->fetchColumn()!==1)throw new RuntimeException('Approval busy');
    try{
        $remote->beginTransaction();$row=receipt_qso($remote,$config,$id,true);
        if(strtoupper($row['COL_CALL'])!==$proof['callsign']||(int)$row['station_id']!==(int)$proof['station_id']||$row['COL_BAND']!==$proof['band']||!in_array($proof['mode'],[$row['COL_MODE'],$row['COL_SUBMODE']],true)||abs(strtotime($row['COL_TIME_ON'].' UTC')-strtotime($proof['qso_utc'].' UTC'))>3000)throw new InvalidArgumentException('QSO 的呼号、台站、波段、模式或时间与申请不符。');
        receipt_update($remote,$config,$id,'eqsl',true,$input['received_date']??gmdate('Y-m-d'));
        $remote->commit();
        require_once __DIR__.'/wavelog-database.php';wavelog_database_invalidate($config);
    }catch(Throwable $e){if($remote->inTransaction())$remote->rollBack();throw $e;}
    finally{$remote->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);}
    $local->prepare('UPDATE qsl_eqsl_targets SET qso_id=?,approved_at=UTC_TIMESTAMP() WHERE proof_id=?')->execute([$id,$proof['id']]);
    // Wavelog is already updated; a failed plan does not undo that. Approving again retries (the plan step is idempotent).
    try{$plan=eqsl_reply_plan($local,$proof,$row);}
    catch(Throwable $e){error_log('eQSL reply plan failed: '.get_class($e).' '.$e->getCode());$plan=['plan_id'=>null,'plan_created'=>false,'plan_error'=>'eQSL 已确认收妥，但未能转入卡片寄送；请稍后再点“重新确认收妥”重试。'];}
    return ['approved'=>true]+$plan;
}

// eQSL → shipping: an approved eQSL proof becomes an approved, not yet scheduled reply plan on the shipping page,
// so the paper card goes back like any paper request (print → scheduled → Wavelog sync on dispatch).
// A plan that already exists for the QSO (paper request or receipt) is linked, never overwritten.
function eqsl_reply_plan(PDO $local,array $proof,array $qso): array {
    require_once __DIR__.'/wavelog.php';require_once __DIR__.'/notifications.php';require_once __DIR__.'/reply-sync.php';
    $source=wavelog_source();$qsoId=(int)$qso['COL_PRIMARY_KEY'];
    reply_plan_lock($local,['source'=>$source,'qso_id'=>$qsoId,'id'=>0]);
    $local->beginTransaction();
    try{
        $s=$local->prepare('SELECT qsl_route,address,language,plan_id FROM qsl_eqsl_replies WHERE proof_id=? FOR UPDATE');$s->execute([$proof['id']]);$reply=$s->fetch();
        // Requests from before this feature have no reply row: bureau, no address.
        $route=in_array($reply['qsl_route']??'',['D','B'],true)?$reply['qsl_route']:'B';$address=(string)($reply['address']??'');
        $language=in_array($reply['language']??'',['zh','en','ja','fr','ru'],true)?$reply['language']:notification_language((string)$proof['callsign']);
        $s=$local->prepare('SELECT id,origin FROM qsl_reply_plans WHERE source=? AND qso_id=? FOR UPDATE');$s->execute([$source,$qsoId]);$old=$s->fetch();
        if($old){$planId=(int)$old['id'];$created=false;}
        else{
            $email=filter_var($proof['email'],FILTER_VALIDATE_EMAIL)?(string)$proof['email']:'';
            $local->prepare("INSERT INTO qsl_reply_plans(source,remote_source,qso_id,call_sign,qso_time,station_id,origin,approval,band,mode,qsl_route,received,replied,scheduled,address,email,notes,address_source,notice_language,notice_body,sync_status) VALUES(?,?,?,?,?,?,'eqsl','approved',?,?,?,1,0,0,?,?,?,'request',?,'','none')")
                ->execute([$source,$proof['source'],$qsoId,strtoupper((string)$qso['COL_CALL']),$qso['COL_TIME_ON'],(int)$qso['station_id'],(string)$qso['COL_BAND'],(string)(($qso['COL_SUBMODE']??'')?:$qso['COL_MODE']),$route,$address,$email,mb_substr((string)$proof['message'],0,2000),$language]);
            $planId=(int)$local->lastInsertId();$created=true;
        }
        $local->prepare('INSERT INTO qsl_eqsl_replies(proof_id,qsl_route,address,language,plan_id) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE plan_id=VALUES(plan_id)')->execute([$proof['id'],$route,$address,$language,$planId]);
        if($created)business_audit($local,'eqsl_to_shipment','plan',(string)$planId,['call_sign'=>strtoupper((string)$qso['COL_CALL']),'kind'=>$route]);
        $local->commit();
    }catch(Throwable $e){if($local->inTransaction())$local->rollBack();throw $e;}
    return ['plan_id'=>$planId,'plan_created'=>$created];
}
