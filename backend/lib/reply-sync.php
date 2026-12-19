<?php
declare(strict_types=1);
require_once __DIR__.'/reply-plans.php';
require_once __DIR__.'/wavelog-receipt.php';
require_once __DIR__.'/wavelog-database.php';
require_once __DIR__.'/qso-gallery.php';

function reply_table(array $bridge): string {
    $table=$bridge['qso_table']??'TABLE_HRD_CONTACTS_V01';if(!is_string($table)||!preg_match('/^[A-Za-z0-9_]+$/D',$table))throw new InvalidArgumentException('QSO 表名无效。');return '`'.$table.'`';
}
function reply_plan_lock(PDO $pdo,array $row): void {qso_gallery_lock($pdo,$row['source'],$row['qso_id']?(int)$row['qso_id']:-(int)$row['id']);}
function reply_sync(PDO $pdo,int $id,?array $bridge=null): void {
    $s=$pdo->prepare('SELECT * FROM qsl_reply_plans WHERE id=?');$s->execute([$id]);$plan=$s->fetch();if(!$plan||$plan['sync_status']!=='pending')return;
    // EYEBALL cards have no QSO: shown and shipped here only, never synced to Wavelog
    if($plan['origin']==='eyeball'){$pdo->prepare("UPDATE qsl_reply_plans SET sync_status='none',sync_error='' WHERE id=?")->execute([$id]);return;}
    $remote=null;$nativeLock=null;
    try {
        if(!empty($GLOBALS['platform_tenant'])&&!platform_permissions($GLOBALS['platform_tenant'])['wavelog'])throw new InvalidArgumentException('Wavelog 功能权限已关闭。');
        reply_plan_lock($pdo,$plan);$s->execute([$id]);$plan=$s->fetch();if($plan['sync_status']!=='pending')return;
        $bridge=$bridge??oqrs_config();if(empty($bridge['enabled'])||receipt_source($bridge)!==$plan['remote_source']||wavelog_source()!==$plan['source'])throw new InvalidArgumentException('Wavelog 来源或配置已改变，请恢复对应配置后重试同步。');
        if(!$plan['qso_id'])throw new InvalidArgumentException('未找到唯一 QSO；请在 Wavelog 为该申请匹配正确 QSO，再同步申请。');
        if(!$plan['replied']&&(!$plan['scheduled']||$plan['approval']!=='approved'||(!$plan['received']&&$plan['origin']==='receipt'))){$pdo->prepare("UPDATE qsl_reply_plans SET sync_status='none' WHERE id=?")->execute([$id]);return;}
        $remote=oqrs_db($bridge);$table=reply_table($bridge);
        $qso=receipt_qso($remote,$bridge,(int)$plan['qso_id']);
        if(strcasecmp($qso['COL_CALL'],$plan['call_sign'])!==0||$qso['COL_TIME_ON']!==$plan['qso_time']||(int)$qso['station_id']!==(int)$plan['station_id'])throw new InvalidArgumentException('QSO 呼号、时间或台站不一致，已停止同步，请核对原日志。');
        $key=[substr($plan['qso_time'],0,10),$plan['band'],$plan['mode'],$plan['call_sign'],(int)$plan['station_id']];
        $nativeLock='qsl-oqrs-'.substr(hash('sha256',json_encode($key)),0,48);$lock=$remote->prepare('SELECT GET_LOCK(?,5)');$lock->execute([$nativeLock]);if((int)$lock->fetchColumn()!==1)throw new RuntimeException('Request sync busy');
        $remote->beginTransaction();$qso=receipt_qso($remote,$bridge,(int)$plan['qso_id'],true);
        if(strcasecmp($qso['COL_CALL'],$plan['call_sign'])!==0||$qso['COL_TIME_ON']!==$plan['qso_time'])throw new InvalidArgumentException('QSO 已变更，请刷新核对。');
        if(!$plan['replied']&&$qso['COL_QSL_SENT']==='Y')throw new InvalidArgumentException('Wavelog 已标记寄出，请核对是否已经回卡；本站不会将其改回请求。');
        $links=$pdo->prepare('SELECT request_id FROM qsl_reply_requests WHERE plan_id=? AND remote_source=?');$links->execute([$id,$plan['remote_source']]);$ids=array_map('intval',$links->fetchAll(PDO::FETCH_COLUMN));
        if(!$ids){
            $find=$remote->prepare("SELECT id FROM oqrs WHERE `date`=? AND band=? AND mode=? AND requestcallsign=? AND station_id=? AND qslroute IN ('D','B') LIMIT 2 FOR UPDATE");$find->execute($key);$ids=array_map('intval',$find->fetchAll(PDO::FETCH_COLUMN));
            if(count($ids)>1)throw new InvalidArgumentException('存在多条同日同波段申请，请先在 Wavelog 整理或匹配申请。');
            if(!$ids){$note='[QSL-REPLY-PLAN]'."\n".($plan['address']!==''?"Postal address:\n".$plan['address']."\n\n":'').$plan['notes'];$remote->prepare('INSERT INTO oqrs (`date`,`time`,band,mode,requestcallsign,station_id,note,email,qslroute,status,qsoid) VALUES(?,?,?,?,?,?,?,?,?,0,?)')->execute([$key[0],substr($plan['qso_time'],11),$plan['band'],$plan['mode'],$plan['call_sign'],$plan['station_id'],htmlspecialchars($note,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),$plan['email'],$plan['qsl_route'],(int)$plan['qso_id']]);$ids=[(int)$remote->lastInsertId()];}
        }
        $native=[];
        foreach($ids as $requestId){
            $find=$remote->prepare('SELECT * FROM oqrs WHERE id=? AND station_id=? FOR UPDATE');$find->execute([$requestId,$plan['station_id']]);$request=$find->fetch();
            if(!$request||strcasecmp($request['requestcallsign'],$plan['call_sign'])!==0||!in_array($request['qslroute'],['D','B'],true)||($request['qsoid']!==null&&(int)$request['qsoid']!==(int)$plan['qso_id']))throw new InvalidArgumentException('Wavelog 申请已删除、改变归属或关联其他 QSO，请核对后重试。');
            if(!$plan['replied']&&(int)$request['status']===2)throw new InvalidArgumentException('Wavelog 请求已经完成，请先同步申请并核对是否已回卡。');
            if($request['qsoid']===null&&abs(strtotime($request['date'].' '.$request['time'].' UTC')-strtotime($plan['qso_time'].' UTC'))>3000)throw new InvalidArgumentException('申请与 QSO 时间超过 50 分钟，不能自动关联。');
            $status=$plan['replied']?2:((int)$request['status']===2?2:((int)$request['status']===3?3:0));
            $remote->prepare('UPDATE oqrs SET status=?,qsoid=? WHERE id=? AND station_id=?')->execute([$status,(int)$plan['qso_id'],$requestId,$plan['station_id']]);$native[$requestId]=$status;
        }
        if($plan['replied'])$remote->prepare("UPDATE $table SET COL_QSLSDATE=IF(? IS NOT NULL,?,IF(COL_QSL_SENT='Y',COL_QSLSDATE,NULL)),COL_QSL_SENT='Y' WHERE COL_PRIMARY_KEY=? AND station_id=?")->execute([$plan['dispatched_date'],$plan['dispatched_date']?$plan['dispatched_date'].' 00:00:00':null,$plan['qso_id'],$plan['station_id']]);
        else $remote->prepare("UPDATE $table SET COL_QSLSDATE=IF(COL_QSL_SENT='R',COL_QSLSDATE,UTC_TIMESTAMP()),COL_QSL_SENT='R' WHERE COL_PRIMARY_KEY=? AND station_id=? AND (COL_QSL_SENT IS NULL OR COL_QSL_SENT<>'Y')")->execute([$plan['qso_id'],$plan['station_id']]);
        $remote->commit();
        foreach($native as $requestId=>$nativeStatus)$pdo->prepare('INSERT INTO qsl_reply_requests(remote_source,request_id,plan_id,native_status) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE native_status=VALUES(native_status)')->execute([$plan['remote_source'],$requestId,$id,$nativeStatus]);
        $pdo->prepare("UPDATE qsl_reply_plans SET sync_status='ok',sync_error='' WHERE id=? AND revision=?")->execute([$id,$plan['revision']]);wavelog_database_invalidate($bridge);
    } catch(Throwable $error){
        if($remote&&$remote->inTransaction())$remote->rollBack();
        if($error instanceof InvalidArgumentException)$message=$error->getMessage();else{$problem=receipt_db_problem($error,'QSL 请求同步');$message=$problem['message'].' '.$problem['debug'];}
        $pdo->prepare("UPDATE qsl_reply_plans SET sync_status='failed',sync_error=? WHERE id=?")->execute([mb_substr($message,0,500),$id]);
    } finally {if($remote&&$nativeLock!==null){try{$remote->prepare('SELECT RELEASE_LOCK(?)')->execute([$nativeLock]);}catch(Throwable $e){}}}
}

function reply_import_requests(PDO $pdo,array $bridge): array {
    $remote=oqrs_db($bridge);$table=reply_table($bridge);$source=wavelog_source();$remoteSource=receipt_source($bridge);$stations=array_values(array_filter(array_map('intval',$bridge['station_ids']??[]),fn($id)=>$id>0));if(!$stations)throw new InvalidArgumentException('没有授权台站。');
    $scope=hash('sha256',json_encode([$source,$remoteSource,$stations]));$s=$pdo->prepare('SELECT last_id,refresh_id FROM qsl_reply_import_cursors WHERE scope=?');$s->execute([$scope]);$state=$s->fetch();$cursor=(int)($state['last_id']??0);$refreshCursor=(int)($state['refresh_id']??0);
    $seen=$pdo->prepare("SELECT r.request_id FROM qsl_reply_requests r JOIN qsl_reply_plans p ON p.id=r.plan_id WHERE r.remote_source=? AND p.source=? AND (p.replied=0 OR p.replied IS NULL) AND r.request_id>? ORDER BY r.request_id LIMIT 25");$seen->execute([$remoteSource,$source,$refreshCursor]);$refresh=array_map('intval',$seen->fetchAll(PDO::FETCH_COLUMN));
    if(!$refresh&&$refreshCursor){$seen->execute([$remoteSource,$source,0]);$refresh=array_map('intval',$seen->fetchAll(PDO::FETCH_COLUMN));}
    $where="o.qslroute IN ('D','B') AND o.station_id IN (".implode(',',array_fill(0,count($stations),'?')).') AND o.id>?';$params=array_merge($stations,[$cursor]);
    $read=function(string $where,array $params)use($remote,$table): array {
        $sql="SELECT r.*,q.COL_PRIMARY_KEY AS matched_id,q.COL_CALL AS matched_call,q.COL_TIME_ON AS matched_time,q.COL_QSL_RCVD AS matched_received FROM (SELECT o.*,COALESCE(o.qsoid,(SELECT IF(COUNT(*)=1,MIN(m.COL_PRIMARY_KEY),NULL) FROM $table m WHERE m.station_id=o.station_id AND m.COL_CALL=o.requestcallsign AND m.COL_BAND=o.band AND (m.COL_MODE=o.mode OR m.COL_SUBMODE=o.mode) AND m.COL_TIME_ON BETWEEN DATE_SUB(TIMESTAMP(o.`date`,o.`time`),INTERVAL 50 MINUTE) AND DATE_ADD(TIMESTAMP(o.`date`,o.`time`),INTERVAL 50 MINUTE))) AS candidate_id FROM oqrs o WHERE $where ORDER BY o.id LIMIT 100) r LEFT JOIN $table q ON q.COL_PRIMARY_KEY=r.candidate_id AND q.station_id=r.station_id AND q.COL_CALL=r.requestcallsign";
        $s=$remote->prepare($sql);$s->execute($params);return $s->fetchAll();
    };
    $new=$read($where,$params);$rows=$new;
    if($refresh)$rows=array_merge($rows,$read("o.qslroute IN ('D','B') AND o.station_id IN (".implode(',',array_fill(0,count($stations),'?')).') AND o.id IN ('.implode(',',array_fill(0,count($refresh),'?')).')',array_merge($stations,$refresh)));
    $pdo->beginTransaction();
    try {
        foreach($rows as $request){
            $s=$pdo->prepare('SELECT p.* FROM qsl_reply_requests r JOIN qsl_reply_plans p ON p.id=r.plan_id WHERE r.remote_source=? AND r.request_id=? FOR UPDATE');$s->execute([$remoteSource,$request['id']]);$old=$s->fetch();
            $mapped=(bool)$old;
            if(!$old&&$request['matched_id']){$s=$pdo->prepare('SELECT * FROM qsl_reply_plans WHERE source=? AND qso_id=? FOR UPDATE');$s->execute([$source,$request['matched_id']]);$old=$s->fetch();}
            if($old){
                if($old['source']!==$source||$old['remote_source']!==$remoteSource||strcasecmp($old['call_sign'],$request['requestcallsign'])!==0||(int)$old['station_id']!==(int)$request['station_id'])continue;
                $id=(int)$old['id'];
                if(!$old['qso_id']&&$request['matched_id']){$collision=$pdo->prepare('SELECT id FROM qsl_reply_plans WHERE source=? AND qso_id=?');$collision->execute([$source,$request['matched_id']]);if(!$collision->fetchColumn())$pdo->prepare('UPDATE qsl_reply_plans SET qso_id=?,qso_time=?,received=?,revision=revision+1 WHERE id=?')->execute([$request['matched_id'],$request['matched_time'],(int)in_array($request['matched_received'],['Y','V'],true),$id]);}
                if((int)$request['status']===2&&!$old['replied']){
                    $pdo->prepare("UPDATE qsl_reply_plans SET replied=1,scheduled=0,approval='approved',sync_status='ok',revision=revision+1 WHERE id=?")->execute([$id]);
                    // Completed in Wavelog: the linked card has been mailed too (date unknown, so sent_date is left as is).
                    $pdo->prepare("UPDATE qsl_cards c JOIN qsl_reply_cards r ON r.card_id=c.id SET c.status='sent' WHERE r.plan_id=? AND c.status='pending'")->execute([$id]);
                    // its envelope went with it: the other QSOs are mailed too (request-bundles.php)
                    require_once __DIR__.'/request-bundles.php';request_bundle_follow($pdo,$id);
                }
                // a QSO added to an envelope that the station now requests itself: a request from now on (still in that envelope)
                if(!$mapped&&$old['origin']==='extra')$pdo->prepare("UPDATE qsl_reply_plans SET origin='request',revision=revision+1 WHERE id=?")->execute([$id]);
                if(!$mapped&&$old['origin']==='receipt')$pdo->prepare("UPDATE qsl_reply_plans SET origin='both',approval=IF(replied=1,'approved','pending'),scheduled=IF(replied=1,0,scheduled),revision=revision+1 WHERE id=?")->execute([$id]);
            } else {
                $note=html_entity_decode((string)$request['note'],ENT_QUOTES|ENT_HTML5,'UTF-8');$address='';if(preg_match('/Postal address:\r?\n(.*?)(?:\r?\n\r?\n|$)/s',$note,$m))$address=mb_substr(trim($m[1]),0,2000);
                $done=(int)$request['status']===2;$approval=$done?'approved':((int)$request['status']===4?'declined':'pending');
                $pdo->prepare("INSERT INTO qsl_reply_plans(source,remote_source,qso_id,call_sign,qso_time,station_id,origin,approval,band,mode,qsl_route,received,replied,scheduled,address,email,notes,address_source,notice_body,sync_status) VALUES(?,?,?,?,?,?,'request',?,?,?,?,?, ?,0,?,?,?,'request','','ok')")->execute([$source,$remoteSource,$request['matched_id'],$request['requestcallsign'],$request['matched_time']?:$request['date'].' '.$request['time'],$request['station_id'],$approval,$request['band'],$request['mode'],$request['qslroute'],(int)in_array($request['matched_received'],['Y','V'],true),(int)$done,$address,filter_var($request['email'],FILTER_VALIDATE_EMAIL)?$request['email']:'',mb_substr($note,0,2000)]);$id=(int)$pdo->lastInsertId();
                $language=preg_match('/^\[QSL-NOTIFY-LANG:(zh|en|ja|fr|ru)\]\r?\n/',$note,$match)?$match[1]:notification_language($request['requestcallsign']);
                $pdo->prepare('UPDATE qsl_reply_plans SET notice_language=? WHERE id=?')->execute([$language,$id]);
            }
            $pdo->prepare('INSERT INTO qsl_reply_requests(remote_source,request_id,plan_id,native_status) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE native_status=VALUES(native_status)')->execute([$remoteSource,$request['id'],$id,$request['status']]);
        }
        $pdo->prepare('INSERT INTO qsl_reply_import_cursors(scope,last_id,refresh_id) VALUES(?,?,?) ON DUPLICATE KEY UPDATE last_id=GREATEST(last_id,VALUES(last_id)),refresh_id=VALUES(refresh_id)')->execute([$scope,$new?max(array_column($new,'id')):$cursor,$refresh?max($refresh):0]);
        $pdo->commit();return ['imported'=>count($new),'has_more'=>count($new)===100];
    }catch(Throwable $e){$pdo->rollBack();throw $e;}
}
