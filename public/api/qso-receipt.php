<?php
declare(strict_types=1);
// One QSO's receipt (收卡与图片): GET the QSO, its receipt marks, this site's receipt (images, arrival date, grid) and
// its reply plan; POST sets a paper or eQSL card received / not received (with date), saves the receipt details and
// the reply plan. The marks are kept in the log itself (QSL_RCVD / EQSL_QSL_RCVD with their dates).
require __DIR__.'/../../backend/lib/bootstrap.php';
require __DIR__.'/../../backend/lib/logbook.php';
require __DIR__.'/../../backend/lib/qso-gallery.php';
require __DIR__.'/../../backend/lib/eqsl-images.php';
require __DIR__.'/../../backend/lib/reply-plans.php';
handle_cors();header('Cache-Control: no-store');require_admin();
$view=static function(array $q): array {
    return ['qso_id'=>$q['qso_id'],'station_id'=>$q['station_id'],'call_sign'=>$q['call_sign'],'time_on'=>$q['time_on'],'band'=>$q['band'],'mode'=>$q['mode'],'submode'=>$q['submode'],
        'freq_hz'=>$q['freq_hz'],'freq_rx_hz'=>$q['freq_rx_hz'],'gridsquare'=>$q['gridsquare'],'qsl_sent'=>$q['qsl_sent'],'qsl_rcvd'=>$q['qsl_rcvd'],'qsl_rcvd_date'=>$q['qsl_rcvd_date'],
        'eqsl_rcvd'=>$q['eqsl_rcvd'],'eqsl_rcvd_date'=>$q['eqsl_rcvd_date']];
};
try {
    if(!logbook_allowed())json_response(['error'=>'当前账号无通联日志权限。'],403);
    $method=$_SERVER['REQUEST_METHOD'];
    if(!in_array($method,['GET','POST'],true))json_response(['error'=>'不支持的请求方法。'],405);
    $input=$method==='GET'?$_GET:read_json();
    $id=filter_var($input['qso_id']??null,FILTER_VALIDATE_INT);
    if(!$id||$id<1)throw new InvalidArgumentException('QSO 编号无效。');
    $pdo=db();$gallery=qso_gallery_allowed();$replyId=null;$changed=false;
    if($method==='POST'){
        qso_gallery_lock($pdo,qso_log_key($pdo),$id);
        $pdo->beginTransaction();
        $row=logbook_qso($pdo,$id,true);
        if(!$row)throw new InvalidArgumentException('QSO 不存在。');
        if(!is_bool($input['received']??null)||($input['confirm_callsign']??'')!==$row['call_sign'])throw new InvalidArgumentException('请确认呼号和收卡状态。');
        $kind=$input['kind']??'';$date=$input['received_date']??gmdate('Y-m-d');
        if(!is_string($kind)||!is_string($date))throw new InvalidArgumentException('收卡类型或日期无效。');
        if($kind==='paper'&&$gallery){
            $local=qso_gallery_local($pdo,$row);
            $grid=$input['incoming_grid']??$local['incoming_grid'];
            if(!is_string($grid))throw new InvalidArgumentException('网格格式无效。');
            qso_gallery_save($pdo,$row,$input['received'],incoming_details(['incoming_received_at'=>$date,'incoming_grid'=>$grid]));
        }
        if($kind==='paper'){
            $reply=$input['reply_plan']??null;
            if($reply!==null&&!is_array($reply))throw new InvalidArgumentException('回卡资料格式无效。');
            $replyId=reply_save($pdo,$row,$input['received'],$reply);
        } elseif(isset($input['reply_plan']))throw new InvalidArgumentException('回卡排期仅用于 QSL 卡。');
        logbook_receipt($pdo,$id,$kind,$input['received'],$date);
        business_audit($pdo,'receipt_update','qso',(string)$id,['call_sign'=>$row['call_sign'],'kind'=>$kind,'received'=>$input['received']]+($kind==='paper'&&isset($reply)?['fields'=>['reply_plan']]:[]));
        $pdo->commit();
        if($replyId)reply_dispatch_after_response($pdo,$replyId);
    }
    $row=logbook_qso($pdo,$id);
    if(!$row)throw new InvalidArgumentException('QSO 不存在。');
    $out=$view($row);
    $out['station_callsign']=station_names($pdo)[$row['station_id']]??'';
    $out['gallery_allowed']=$gallery;
    $out['local_receipt']=$gallery?qso_gallery_local($pdo,$row):null;
    $out['eqsl_images']=$gallery?eqsl_images($pdo,$id):[];
    $out['reply_allowed']=reply_allowed();$out['reply_mail_allowed']=reply_mail_allowed();
    $out['reply_plan']=reply_allowed()?reply_get($pdo,qso_log_key($pdo),$id):null;
    json_response(['data'=>$out]);
} catch(Throwable $error) {
    if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();
    if($error instanceof ReplyPlanConflict)json_response(['error'=>$error->getMessage()],409);
    if($error instanceof InvalidArgumentException)json_response(['error'=>$error->getMessage()],422);
    error_log('QSO receipt failed: '.get_class($error));
    json_response(['error'=>'收卡记录暂时无法读取或保存，请检查数据库连接。'],503);
}
