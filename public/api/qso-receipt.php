<?php
declare(strict_types=1);
require __DIR__.'/../../backend/lib/bootstrap.php';
require __DIR__.'/../../backend/lib/wavelog-receipt.php';
require __DIR__.'/../../backend/lib/qso-gallery.php';
require __DIR__.'/../../backend/lib/wavelog-database.php';
require __DIR__.'/../../backend/lib/reply-plans.php';
require __DIR__.'/../../backend/lib/qso-log-queue.php';
handle_cors();header('Cache-Control: no-store');require_admin();
$remoteCommitted=false;
try {
    $method=$_SERVER['REQUEST_METHOD'];
    if(!in_array($method,['GET','POST'],true))json_response(['error'=>'不支持的请求方法。'],405);
    $input=$method==='GET'?$_GET:read_json();
    $id=filter_var($input['qso_id']??null,FILTER_VALIDATE_INT);
    if(!$id||$id<1)throw new InvalidArgumentException('QSO 编号无效。');
    if(isset($input['source'])&&$input['source']!==wavelog_source())throw new InvalidArgumentException('Wavelog 来源已改变。该图片仍保存在本站，请恢复对应来源配置后再编辑。');
    $bridge=oqrs_config();$pdo=db();$gallery=qso_gallery_allowed();
    // Wavelog unreachable: read from the local log and queue receipt changes (written back after reconnecting).
    $offline=false;
    try{$remote=oqrs_db($bridge);}catch(PDOException $error){if(!qso_log_is_unreachable($error))throw $error;$offline=true;$remote=null;}
    if($method==='POST'){
        qso_gallery_lock($pdo,wavelog_source(),$id);
        if($offline){$pdo->beginTransaction();$row=qso_log_mirror_qso($pdo,$bridge,$id,true);}
        else{$remote->beginTransaction();$row=receipt_qso($remote,$bridge,$id,true);}
        if(!is_bool($input['received']??null)||($input['confirm_callsign']??'')!==$row['COL_CALL'])throw new InvalidArgumentException('请确认呼号和收卡状态。');
        $kind=$input['kind']??'';$date=$input['received_date']??date('Y-m-d');
        if(!is_string($kind)||!is_string($date))throw new InvalidArgumentException('收卡类型或日期无效。');
        if($kind==='paper'&&!$pdo->inTransaction())$pdo->beginTransaction();
        if($kind==='paper' && $gallery){
            $local=qso_gallery_local($pdo,$row,receipt_source($bridge));
            $grid=$input['incoming_grid']??$local['incoming_grid'];
            if(!is_string($grid))throw new InvalidArgumentException('网格格式无效。');
            $details=incoming_details(['incoming_received_at'=>$date,'incoming_grid'=>$grid]);
            qso_gallery_save($pdo,$row,receipt_source($bridge),$input['received'],$details);
        }
        if($kind==='paper'){
            $reply=$input['reply_plan']??null;
            if($reply!==null&&!is_array($reply))throw new InvalidArgumentException('回卡资料格式无效。');
            $replyId=reply_save($pdo,$row,wavelog_source(),receipt_source($bridge),$input['received'],$reply);
        } elseif(isset($input['reply_plan']))throw new InvalidArgumentException('回卡排期仅用于 QSL 卡。');
        $audit=['call_sign'=>$row['COL_CALL'],'kind'=>$kind,'received'=>$input['received']]+($kind==='paper'&&isset($reply)?['fields'=>['reply_plan']]:[]);
        if($offline){
            qso_log_queue_receipt($pdo,$bridge,$row,$kind,$input['received'],$date);
            business_audit($pdo,'receipt_offline_queued','qso',(string)$id,$audit);
            $pdo->commit();
            if(!empty($replyId))reply_dispatch_after_response($pdo,$replyId,false);
            $row=qso_log_mirror_qso($pdo,$bridge,$id);
        } else {
            receipt_update($remote,$bridge,$id,$kind,$input['received'],$date);
            business_audit($pdo,'receipt_update','qso',(string)$id,$audit);
            $row=receipt_qso($remote,$bridge,$id);$remote->commit();$remoteCommitted=true;
            wavelog_database_invalidate($bridge);
            qso_log_receipt_supersede($pdo,$bridge,$id,$kind);
            if($pdo->inTransaction())$pdo->commit();
            if(!empty($replyId))reply_dispatch_after_response($pdo,$replyId);
        }
    } else $row=$offline?qso_log_mirror_qso($pdo,$bridge,$id):receipt_qso($remote,$bridge,$id);
    $row['offline']=$offline;
    $row['queued']=qso_log_receipt_pending($pdo,$bridge,$id);
    $row['gallery_allowed']=$gallery;
    $row['source']=wavelog_source();
    $row['local_receipt']=$gallery?qso_gallery_local($pdo,$row,receipt_source($bridge)):null;
    $row['reply_allowed']=reply_allowed();$row['reply_mail_allowed']=reply_mail_allowed();
    $row['reply_plan']=reply_allowed()?reply_get($pdo,wavelog_source(),$id):null;
    json_response(['data'=>$row]);
} catch(Throwable $error) {
    if(isset($remote)&&$remote&&$remote->inTransaction())$remote->rollBack();
    if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();
    if($remoteCommitted)json_response(['error'=>'Wavelog 收卡状态已保存，但本站图库或回卡安排保存/读取失败。请刷新核对后重试。','code'=>'LOCAL_RECEIPT_RETRY'],503);
    if($error instanceof ReplyPlanConflict)json_response(['error'=>$error->getMessage()],409);
    if($error instanceof InvalidArgumentException)json_response(['error'=>$error->getMessage()],422);
    $problem=receipt_db_problem($error,'QSO 收卡与本站图库');
    json_response(['error'=>$problem['message'].' '.$problem['debug'],'code'=>$problem['code']],503);
}
