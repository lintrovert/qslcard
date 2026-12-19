<?php
declare(strict_types=1);
require __DIR__.'/../../backend/lib/bootstrap.php';
require __DIR__.'/../../backend/lib/reply-sync.php';
require __DIR__.'/../../backend/lib/request-bundles.php';
handle_cors();header('Cache-Control: no-store');require_admin();
try {
    if(!empty($GLOBALS['platform_tenant'])&&!platform_permissions($GLOBALS['platform_tenant'])['wavelog'])json_response(['error'=>'当前账号没有 Wavelog 权限。'],403);
    $pdo=db();$method=$_SERVER['REQUEST_METHOD'];
    $requestsAllowed=empty($GLOBALS['platform_tenant'])||platform_permissions($GLOBALS['platform_tenant'])['requests'];
    if($method==='GET'){
        $filter=$_GET['filter']??'pending';if(!in_array($filter,['pending','review','declined','replied','all'],true))throw new InvalidArgumentException('排期筛选无效。');
        $keyword=$_GET['keyword']??'';if(!is_string($keyword)||strlen($keyword)>32)throw new InvalidArgumentException('呼号过长。');
        $import=['imported'=>0,'has_more'=>false];$syncError='';
        if(($_GET['sync']??'')==='1'){
            if(!$requestsAllowed)json_response(['error'=>'当前账号没有来卡申请权限。'],403);
            try{$bridge=oqrs_config();if(empty($bridge['enabled']))throw new InvalidArgumentException('请先配置 Wavelog 数据库连接。');$import=reply_import_requests($pdo,$bridge);}
            catch(Throwable $e){if($e instanceof InvalidArgumentException)$syncError=$e->getMessage();else{$problem=receipt_db_problem($e,'QSL 申请同步');$syncError=$problem['message'].' '.$problem['debug'];}}
        }
        $page=max(1,min(100000,(int)($_GET['page']??1)));$where="(received=1 OR origin IN ('request','both','eyeball')) AND bundle_of IS NULL";$params=[];
        if($filter==='pending')$where.=" AND approval='approved' AND replied=0 AND scheduled=1";
        elseif($filter==='review')$where.=" AND approval='pending'";
        elseif($filter==='declined')$where.=" AND approval='declined'";
        elseif($filter==='replied')$where.=' AND replied=1';
        if(trim($keyword)!==''){$where.=" AND call_sign LIKE ? ESCAPE '!'";$params[]='%'.strtr(trim($keyword),['!'=>'!!','%'=>'!%','_'=>'!_']).'%';}
        $s=$pdo->prepare('SELECT COUNT(*) FROM qsl_reply_plans WHERE '.$where);$s->execute($params);$total=(int)$s->fetchColumn();
        $s=$pdo->prepare('SELECT * FROM qsl_reply_plans WHERE '.$where.' ORDER BY planned_date IS NULL,planned_date,id DESC LIMIT 25 OFFSET '.(($page-1)*25));$s->execute($params);
        json_response(['data'=>['rows'=>array_map('reply_public',$s->fetchAll()),'total'=>$total,'page'=>$page,'has_more'=>$page*25<$total,'mail_allowed'=>reply_mail_allowed(),'requests_allowed'=>$requestsAllowed,'import'=>$import,'sync_error'=>$syncError]]);
    }
    if(!in_array($method,['PUT','POST'],true))json_response(['error'=>'不支持的请求方法。'],405);
    $input=read_json();$bundled=null;$id=filter_var($input['id']??null,FILTER_VALIDATE_INT);if(!$id||$id<1)throw new InvalidArgumentException('排期编号无效。');
    $s=$pdo->prepare('SELECT * FROM qsl_reply_plans WHERE id=?');$s->execute([$id]);$peek=$s->fetch();if(!$peek)json_response(['error'=>'找不到该回卡安排。'],404);
    reply_plan_lock($pdo,$peek);
    $pdo->beginTransaction();$s=$pdo->prepare('SELECT *,notice_attempted_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 5 MINUTE) AS stale FROM qsl_reply_plans WHERE id=? FOR UPDATE');$s->execute([$id]);$row=$s->fetch();
    if(!$row)throw new ReplyPlanConflict('记录已变更，请刷新。');
    $qso=['_plan_id'=>$id,'COL_PRIMARY_KEY'=>$row['qso_id'],'COL_CALL'=>$row['call_sign'],'COL_TIME_ON'=>$row['qso_time'],'station_id'=>$row['station_id'],'COL_BAND'=>$row['band'],'COL_MODE'=>$row['mode']];
    if($method==='PUT'){
        if(!is_array($input['reply_plan']??null))throw new InvalidArgumentException('请填写回卡资料。');
        reply_save($pdo,$qso,$row['source'],$row['remote_source'],(bool)$row['received'],$input['reply_plan']);
    } else {
        $action=$input['action']??'';
        if(in_array($action,['approve','decline','ship','sync','incoming','restore','delete','bundle'],true)){
            if(($input['revision']??null)!==(int)$row['revision'])throw new ReplyPlanConflict('记录已在其他页面更新，请刷新后重试。');
            // a QSO mailed in another request's envelope is handled through that request (request-bundles.php)
            if($row['bundle_of'])throw new ReplyPlanConflict('该 QSO 已并入另一申请一并寄出，请在那条申请中操作。');
            if($action==='bundle'||($action==='approve'&&array_key_exists('bundle',$input))){
                if($row['origin']!=='receipt'&&!$requestsAllowed)throw new InvalidArgumentException('当前账号没有申请审核权限。');
                request_plan_for($pdo,$id);$bundled=request_bundle_save($pdo,$row,$input['bundle']??null);
            }
            if($action==='delete'){
                if(!$requestsAllowed)throw new InvalidArgumentException('当前账号没有申请审核权限。');
                request_plan_for($pdo,$id);$removed=request_delete($pdo,$row);
                business_audit($pdo,'plan_delete','plan',(string)$id,['call_sign'=>$row['call_sign'],'count'=>$removed['wavelog_requests']]);
                $pdo->commit();json_response(['data'=>['deleted'=>true,'wavelog_requests'=>$removed['wavelog_requests']]]);
            }
            if($action==='restore'){if(!$requestsAllowed)throw new InvalidArgumentException('当前账号没有申请审核权限。');request_restore($pdo,$row);}
            if(in_array($action,['approve','decline'],true)){
                if(!$requestsAllowed)throw new InvalidArgumentException('当前账号没有申请审核权限。');
                if(!in_array($row['origin'],['request','both','eyeball'],true)||$row['replied'])throw new ReplyPlanConflict('已回卡或非申请记录不能审核。');
                $approved=$action==='approve';
                $pdo->prepare("UPDATE qsl_reply_plans SET approval=?,replied=0,scheduled=?,sync_status=?,sync_error='',notice_status=IF(?=0 AND notice_status='pending','none',notice_status),revision=revision+1 WHERE id=?")->execute([$approved?'approved':'declined',(int)$approved,$approved?'pending':'none',(int)$approved,$id]);
                request_bundle_follow($pdo,$id);
            }elseif($action==='ship'){
                if($row['approval']!=='approved'||!$row['scheduled']||$row['replied'])throw new ReplyPlanConflict('只有待回卡记录可以确认寄出。');
                if(!$row['qso_id']&&$row['origin']!=='eyeball')throw new InvalidArgumentException('请先在 Wavelog 匹配正确 QSO，并同步申请。');
                if(empty($input['sent_date']))throw new InvalidArgumentException('请填写实际寄出日期。');
                $data=array_merge($row,['replied'=>true,'scheduled'=>false,'dispatched_date'=>$input['sent_date'],'send_notice'=>false]);
                reply_save($pdo,$qso,$row['source'],$row['remote_source'],(bool)$row['received'],$data);
                request_bundle_follow($pdo,$id);   // the envelope's other QSOs are mailed with it
            }elseif($action==='incoming'){
                // Eyeball requests have no QSO (so no receipt page): the other station's card is confirmed here, with its date
                if($row['origin']!=='eyeball')throw new InvalidArgumentException('QSO 卡的来卡请在 QSO 收卡页登记。');
                $received=$input['received']??null;if(!is_bool($received))throw new InvalidArgumentException('来卡状态格式不正确。');
                $date=null;
                if($received){
                    $date=$input['received_date']??'';
                    if(!is_string($date)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)||!checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)))throw new InvalidArgumentException('请填写有效的收到日期。');
                    if($date>gmdate('Y-m-d',time()+86400))throw new InvalidArgumentException('收到日期不能晚于今天。');
                }
                $pdo->prepare('UPDATE qsl_reply_plans SET received=?,revision=revision+1 WHERE id=?')->execute([(int)$received,$id]);
                $link=$pdo->prepare('SELECT card_id FROM qsl_reply_cards WHERE plan_id=?');$link->execute([$id]);$linked=(int)$link->fetchColumn();
                // a received Eyeball card gets its record now (as a print preview would): it then shows in received cards and
                // the gallery, and its photos can be added
                if(!$linked&&$received){
                    require_once __DIR__.'/../../backend/lib/shipment-requests.php';require_once __DIR__.'/../../backend/lib/notifications.php';
                    $pdo->prepare('INSERT INTO qsl_cards(record_no,call_sign,sent_date,address,incoming_card_received,status,public_token) VALUES(?,?,?,?,1,?,?)')->execute([generate_record_no($pdo),$row['call_sign'],$row['replied']?$row['dispatched_date']:null,trim($row['recipient_name']."\n".$row['address']),$row['replied']?'sent':'pending',generate_public_token($pdo)]);
                    $linked=(int)$pdo->lastInsertId();
                    $pdo->prepare('INSERT INTO qsl_reply_cards(plan_id,card_id) VALUES(?,?)')->execute([$id,$linked]);
                    $fresh=$pdo->prepare('SELECT * FROM qsl_reply_plans WHERE id=?');$fresh->execute([$id]);shipment_notice_draft($pdo,$fresh->fetch(),$linked);
                    business_audit($pdo,'card_create','card',(string)$linked,['call_sign'=>$row['call_sign'],'fields'=>['incoming_card_received']]);
                }
                if($linked){
                    $pdo->prepare('UPDATE qsl_cards SET incoming_card_received=? WHERE id=?')->execute([(int)$received,$linked]);
                    $pdo->prepare('INSERT INTO qsl_incoming_details(card_id,incoming_received_at) VALUES(?,?) ON DUPLICATE KEY UPDATE incoming_received_at=VALUES(incoming_received_at)')->execute([$linked,$date?$date.' 00:00:00':null]);
                }
            }elseif($action==='sync'){
                $pdo->prepare("UPDATE qsl_reply_plans SET sync_status='pending',sync_error='' WHERE id=?")->execute([$id]);
                $pdo->prepare("UPDATE qsl_reply_plans SET sync_status='pending',sync_error='' WHERE bundle_of=? AND sync_status='failed'")->execute([$id]);
            }
        }else{
            if(!reply_mail_allowed())throw new InvalidArgumentException('邮件服务或通知权限未启用。');
            if(!$row['received']||$row['replied']||!$row['scheduled']||$row['approval']!=='approved')throw new ReplyPlanConflict('此记录不需要回卡，不能发送回卡安排邮件。');
            if($action==='retry'){
                if(!in_array($row['notice_status'],['failed','unknown','sending'],true)||($row['notice_status']==='sending'&&!$row['stale']))throw new ReplyPlanConflict('邮件已提交或仍在发送，不能重试。');
                if(in_array($row['notice_status'],['unknown','sending'],true)&&($input['confirm_unknown']??false)!==true)throw new ReplyPlanConflict('发送结果不确定，请先核查收件箱或服务日志，再确认重试。');
                $pdo->prepare("UPDATE qsl_reply_plans SET notice_status='pending' WHERE id=?")->execute([$id]);
            }elseif($action!=='dispatch'||$row['notice_status']!=='pending')throw new ReplyPlanConflict('没有待发送的妥收邮件。');
        }
    }
    $link=$pdo->prepare('SELECT card_id FROM qsl_reply_cards WHERE plan_id=?');$link->execute([$id]);$cardId=$link->fetchColumn();
    if($cardId){$plan=$pdo->prepare('SELECT replied,dispatched_date FROM qsl_reply_plans WHERE id=?');$plan->execute([$id]);$saved=$plan->fetch();if($saved['replied'])$pdo->prepare("UPDATE qsl_cards SET status=IF(status='received','received','sent'),sent_date=COALESCE(?,sent_date) WHERE id=?")->execute([$saved['dispatched_date'],$cardId]);}
    $after=$pdo->prepare('SELECT * FROM qsl_reply_plans WHERE id=?');$after->execute([$id]);$after=$after->fetch();
    $tracked=['approval','received','replied','scheduled','planned_date','recipient_name','address','email','notes','dispatched_date','notice_status','sync_status'];
    $changed=business_audit_changed($row,array_intersect_key($after,array_flip($tracked)));
    $auditAction=$method==='PUT'?'plan_update':(['approve'=>'plan_approve','decline'=>'plan_decline','ship'=>'plan_ship','sync'=>'plan_sync','incoming'=>'plan_update','restore'=>'plan_restore','bundle'=>'plan_bundle'][$input['action']??'']??'plan_notice');
    business_audit($pdo,$auditAction,'plan',(string)$id,['call_sign'=>$row['call_sign'],'fields'=>$changed]+($auditAction==='plan_ship'?['sent_date'=>(string)$after['dispatched_date']]:[])+($bundled?['count'=>$bundled['count'],'kind'=>'bundle_'.$bundled['cards']]:[]));
    $pdo->commit();reply_dispatch_after_response($pdo,$id);
    if(($input['action']??'')==='ship'&&$after['replied']){
        require_once __DIR__.'/../../backend/lib/visitor-mails.php';
        $link=$pdo->prepare('SELECT card_id FROM qsl_reply_cards WHERE plan_id=?');$link->execute([$id]);$card=$link->fetchColumn();$target=$card?'card:'.(int)$card:'plan:'.$id;
        try{visitor_mail_schedule($pdo,'card_mailed',$target);visitor_mail_schedule($pdo,'receipt_reminder',$target,(string)$after['dispatched_date']);}catch(Throwable $e){error_log('Visitor mails not queued: '.get_class($e));}
    }
    // just approved: the applicant hears that their request has been received (never "approved"), once
    if(($input['action']??'')==='approve'&&$row['approval']!=='approved'&&$after['approval']==='approved'){require_once __DIR__.'/../../backend/lib/request-mails.php';$members=$pdo->prepare('SELECT id FROM qsl_reply_plans WHERE bundle_of=?');$members->execute([$id]);request_mail_applicants_after_response($pdo,array_merge([$id],array_map('intval',$members->fetchAll(PDO::FETCH_COLUMN))));}
    $s=$pdo->prepare('SELECT * FROM qsl_reply_plans WHERE id=?');$s->execute([$id]);$out=reply_public($s->fetch());
    $link=$pdo->prepare('SELECT card_id FROM qsl_reply_cards WHERE plan_id=?');$link->execute([$id]);$out['card_id']=($c=$link->fetchColumn())?(int)$c:null;   // e.g. for adding a received Eyeball card's photos
    json_response(['data'=>$out]);
}catch(Throwable $e){
    if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();
    if($e instanceof ReplyPlanConflict)json_response(['error'=>$e->getMessage()],409);
    if($e instanceof InvalidArgumentException)json_response(['error'=>$e->getMessage()],422);
    error_log('QSL reply plan operation failed');json_response(['error'=>'回卡安排暂时不可用，请刷新后重试。'],503);
}
