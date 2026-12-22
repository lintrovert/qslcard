<?php
declare(strict_types=1);
// eQSL requests: the owner checks the visitor's proof image and approves it. The QSO is then marked eQSL received in
// the log, and the paper card goes back like any paper request: an approved, not yet scheduled reply plan on the
// shipping page (print → scheduled → mailed). A plan that already exists for the QSO is linked, never overwritten.
require_once __DIR__.'/logbook.php';
require_once __DIR__.'/notifications.php';
require_once __DIR__.'/reply-sync.php';

/** Approves an eQSL proof ($input: qso_id when the owner picks another QSO, received_date). */
function receipt_approve(PDO $local,array $proof,array $input): array {
    if($proof['source']!==qso_log_key($local))throw new InvalidArgumentException('这份凭证不属于本账号的日志。');
    $id=filter_var($input['qso_id']??$proof['qso_id'],FILTER_VALIDATE_INT);if(!$id||$id<1)throw new InvalidArgumentException('请填写对应的 QSO 编号。');
    $date=$input['received_date']??gmdate('Y-m-d');if(!is_string($date))throw new InvalidArgumentException('收卡日期无效。');
    qso_gallery_lock($local,$proof['source'],$id);
    $local->beginTransaction();
    try{
        $row=logbook_qso($local,$id,true);
        if(!$row||strtoupper($row['call_sign'])!==$proof['callsign']||$row['station_id']!==(int)$proof['station_id']||$row['band']!==$proof['band']||!in_array($proof['mode'],[$row['mode'],$row['submode']],true)||abs(strtotime($row['time_on'].' UTC')-strtotime($proof['qso_utc'].' UTC'))>LOGBOOK_DUP_SECONDS)
            throw new InvalidArgumentException('QSO 的呼号、台站、波段、模式或时间与申请不符。');
        logbook_receipt($local,$id,'eqsl',true,$date);
        $local->prepare('UPDATE qsl_eqsl_targets SET qso_id=?,approved_at=UTC_TIMESTAMP() WHERE proof_id=?')->execute([$id,$proof['id']]);
        $local->commit();
    }catch(Throwable $e){if($local->inTransaction())$local->rollBack();throw $e;}
    // The mark is saved; a failed plan does not undo it. Approving again retries (the plan step is idempotent).
    try{$plan=eqsl_reply_plan($local,$proof,$row);}
    catch(Throwable $e){error_log('eQSL reply plan failed: '.get_class($e).' '.$e->getCode());$plan=['plan_id'=>null,'plan_created'=>false,'plan_error'=>'eQSL 已确认收妥，但未能转入卡片寄送；请稍后再点“重新确认收妥”重试。'];}
    return ['approved'=>true]+$plan;
}

/** The reply plan of an approved eQSL proof ($qso: logbook_row). */
function eqsl_reply_plan(PDO $local,array $proof,array $qso): array {
    $source=qso_log_key($local);$qsoId=(int)$qso['qso_id'];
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
                ->execute([$source,$source,$qsoId,strtoupper($qso['call_sign']),$qso['time_on'],(int)$qso['station_id'],$qso['band'],logbook_mode($qso),$route,$address,$email,mb_substr((string)$proof['message'],0,2000),$language]);
            $planId=(int)$local->lastInsertId();$created=true;
        }
        $local->prepare('INSERT INTO qsl_eqsl_replies(proof_id,qsl_route,address,language,plan_id) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE plan_id=VALUES(plan_id)')->execute([$proof['id'],$route,$address,$language,$planId]);
        if($created)business_audit($local,'eqsl_to_shipment','plan',(string)$planId,['call_sign'=>strtoupper($qso['call_sign']),'kind'=>$route]);
        $local->commit();
    }catch(Throwable $e){if($local->inTransaction())$local->rollBack();throw $e;}
    return ['plan_id'=>$planId,'plan_created'=>$created];
}
