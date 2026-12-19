<?php
declare(strict_types=1);
require __DIR__.'/../../backend/lib/bootstrap.php';
require __DIR__.'/../../backend/lib/shipment-requests.php';
handle_cors();header('Cache-Control: no-store');require_admin();
try{
    $pdo=db();$permissions=shipment_request_permissions();if(!$permissions['cards'])json_response(['error'=>'没有卡片寄送权限。'],403);
    $ready=!empty($GLOBALS['integration_ready'])&&$permissions['wavelog'];$syncError='';
    if($_SERVER['REQUEST_METHOD']==='GET'){
        // one request's details: its QSO, the call sign's other QSOs (for its envelope), address and message (request-bundles.php)
        if(isset($_GET['details'])){$id=filter_var($_GET['details'],FILTER_VALIDATE_INT);if(!$ready||!$id||$id<1)throw new InvalidArgumentException('申请编号无效。');json_response(['data'=>request_details($pdo,(int)$id)]);}
        // this site's own data only: new and changed card requests come in through the background Wavelog sync
        // (backend/lib/wavelog-sync.php); its last problem, if any, is shown with the list
        if($ready&&$permissions['requests']){require_once __DIR__.'/../../backend/lib/wavelog-sync.php';$syncError=wavelog_sync_error(oqrs_config());}
        json_response(['data'=>['cards'=>shipment_rows($pdo),'requests_allowed'=>$ready&&$permissions['requests'],'sync_error'=>$syncError,'mail_enabled'=>notification_active($pdo)&&$permissions['notifications']]]);
    }
    if($_SERVER['REQUEST_METHOD']!=='POST')json_response(['error'=>'不支持的请求方法。'],405);
    $input=read_json();$action=$input['action']??'';
    if($action==='edit'){
        $id=filter_var($input['id']??null,FILTER_VALIDATE_INT);if(!$ready||!$id||$id<1)throw new InvalidArgumentException('申请不可编辑。');
        $s=$pdo->prepare('SELECT * FROM qsl_reply_plans WHERE id=?');$s->execute([$id]);$plan=$s->fetch();
        if(!$plan||$plan['source']!==wavelog_source()||$plan['remote_source']!==receipt_source(oqrs_config())||!in_array((int)$plan['station_id'],array_map('intval',oqrs_config()['station_ids']),true))throw new InvalidArgumentException('申请不属于当前授权来源。');
        if($plan['origin']!=='receipt'&&!$permissions['requests'])throw new InvalidArgumentException('没有申请权限。');
        reply_plan_lock($pdo,$plan);$pdo->beginTransaction();$s=$pdo->prepare('SELECT * FROM qsl_reply_plans WHERE id=? FOR UPDATE');$s->execute([$id]);$plan=$s->fetch();
        if(($input['revision']??null)!==(int)$plan['revision'])throw new ReplyPlanConflict('资料已更新，请刷新。');
        if($plan['replied'])throw new ReplyPlanConflict('已寄出记录不能更改收件资料。');
        if($plan['bundle_of'])throw new ReplyPlanConflict('该 QSO 已并入另一申请一并寄出，请在那条申请中操作。');
        $values=[];foreach(['recipient_name'=>128,'address'=>2000,'email'=>254,'planned_date'=>10] as $key=>$max){$v=$input[$key]??'';if(!is_string($v)||mb_strlen($v)>$max||str_contains($v,"\0"))throw new InvalidArgumentException('收件资料格式无效。');$values[$key]=trim($v);}
        if($values['email']!==''&&!filter_var($values['email'],FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('邮箱格式不正确。');
        $date=$values['planned_date'];if($date!==''){$d=DateTimeImmutable::createFromFormat('!Y-m-d',$date);if(!$d||$d->format('Y-m-d')!==$date||!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',$date))throw new InvalidArgumentException('计划日期无效。');}
        $pdo->prepare('UPDATE qsl_reply_plans SET recipient_name=?,address=?,email=?,planned_date=?,revision=revision+1 WHERE id=?')->execute([$values['recipient_name'],$values['address'],$values['email'],$date?:null,$id]);
        $changed=business_audit_changed($plan,['recipient_name'=>$values['recipient_name'],'address'=>$values['address'],'email'=>$values['email'],'planned_date'=>$date?:null]);
        $cardId=shipment_plan_card($pdo,$plan);if($cardId){$plan=array_replace($plan,$values);$pdo->prepare("UPDATE qsl_cards SET address=? WHERE id=? AND status='pending'")->execute([trim($plan['recipient_name']."\n".$plan['address']),$cardId]);shipment_notice_draft($pdo,$plan,$cardId);}
        // the cards of its envelope's other QSOs go to the same address
        $pdo->prepare("UPDATE qsl_cards c JOIN qsl_reply_cards r ON r.card_id=c.id JOIN qsl_reply_plans p ON p.id=r.plan_id SET c.address=? WHERE p.bundle_of=? AND c.status='pending'")->execute([trim($values['recipient_name']."\n".$values['address']),$id]);
        business_audit($pdo,'shipment_edit','plan',(string)$id,['call_sign'=>$plan['call_sign'],'fields'=>$changed]);
        $pdo->commit();json_response(['data'=>['saved'=>true]]);
    }
    if(!in_array($action,['prepare','print'],true))throw new InvalidArgumentException('操作无效。');
    if($action==='print'&&!is_bool($input['qr']??false))throw new InvalidArgumentException('二维码打印选项无效。');
    $ids=shipment_prepare($pdo,$input['plans']??[],$action==='print');
    business_audit($pdo,$action==='print'?'shipment_print':'shipment_prepare','card','',['count'=>count($ids),'ids'=>array_slice($ids,0,100)]+($action==='print'?['kind'=>($input['qr']??false)===true?'qr':'address']:[]));
    if($action==='print'){
        if(($input['qr']??false)===true&&$permissions['notifications']&&notification_active($pdo)){
            $mailIds=[];
            foreach($ids as $cardId){$s=$pdo->prepare('SELECT p.replied FROM qsl_reply_cards r JOIN qsl_reply_plans p ON p.id=r.plan_id WHERE r.card_id=?');$s->execute([$cardId]);if((int)$s->fetchColumn()===1)continue;notification_schedule($pdo,$cardId);$mailIds[]=$cardId;}
            register_shutdown_function(static function()use($pdo,$mailIds){if(function_exists('fastcgi_finish_request'))fastcgi_finish_request();foreach($mailIds as $cardId){try{notification_dispatch($pdo,$cardId);}catch(Throwable $e){error_log('Shipment notification requires retry');}}});
        }
        foreach($input['plans'] as $plan)reply_dispatch_after_response($pdo,$plan['id']);
        // requests this print approved: "request received" mail to each applicant (several QSOs of one applicant = one mail)
        if(!empty($GLOBALS['shipment_newly_approved'])){require_once __DIR__.'/../../backend/lib/request-mails.php';request_mail_applicants_after_response($pdo,$GLOBALS['shipment_newly_approved']);}
    }
    $rows=shipment_rows($pdo);json_response(['data'=>array_values(array_filter($rows,fn($row)=>in_array((int)$row['id'],$ids,true)))]);
}catch(Throwable $e){if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();if($e instanceof ReplyPlanConflict)json_response(['error'=>$e->getMessage()],409);if($e instanceof InvalidArgumentException)json_response(['error'=>$e->getMessage()],422);error_log('Shipment request bridge failed: '.get_class($e).' '.$e->getCode());json_response(['error'=>'申请与寄送记录关联失败，请刷新并检查后台日志。'],503);}
