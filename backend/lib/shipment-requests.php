<?php
declare(strict_types=1);
require_once __DIR__.'/reply-sync.php';

function shipment_request_permissions(): array {
    $permissions=empty($GLOBALS['platform_tenant'])?array_fill_keys(['cards','wavelog','requests','notifications'],true):platform_permissions($GLOBALS['platform_tenant']);
    return $permissions;
}
function shipment_card_select(): string {
    return 'SELECT c.*,n.email AS notification_email,n.language AS notification_language,n.status AS notification_status,n.last_error AS notification_error,n.sent_at AS notification_sent_at,n.attempted_at AS notification_attempted_at,n.attempts AS notification_attempts,(n.status=\'sending\' AND n.attempted_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 5 MINUTE)) AS notification_stale,d.incoming_received_at,d.incoming_grid FROM qsl_cards c LEFT JOIN qsl_card_notifications n ON n.card_id=c.id LEFT JOIN qsl_incoming_details d ON d.card_id=c.id';
}
function shipment_cards(PDO $pdo): array {
    $cards=$pdo->query(shipment_card_select().' ORDER BY c.created_at DESC,c.id DESC')->fetchAll();
    if(!empty($GLOBALS['platform_tenant']['id']))foreach($cards as &$card)$card['tenant_id']=$GLOBALS['platform_tenant']['id'];unset($card);
    return $cards;
}
function shipment_plan_card(PDO $pdo,array $plan): ?int {
    $s=$pdo->prepare('SELECT card_id FROM qsl_reply_cards WHERE plan_id=?');$s->execute([$plan['id']]);$id=$s->fetchColumn();
    if(!$id&&$plan['qso_id']){$s=$pdo->prepare('SELECT card_id FROM qsl_wavelog_links WHERE source=? AND qso_id=?');$s->execute([$plan['source'],$plan['qso_id']]);$id=$s->fetchColumn();}
    return $id?(int)$id:null;
}
function shipment_notice_draft(PDO $pdo,array $plan,int $cardId): void {
    $s=$pdo->prepare('SELECT * FROM qsl_card_notifications WHERE card_id=? FOR UPDATE');$s->execute([$cardId]);$old=$s->fetch();
    if($plan['replied'])return;
    if($old&&$old['status']!=='draft')return;
    $email=trim($plan['email']);if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('申请邮箱格式无效，请先修改。');
    if($old)$pdo->prepare('DELETE FROM qsl_card_notifications WHERE card_id=?')->execute([$cardId]);
    if($email==='')return;
    $language=$plan['address_source']==='request'?$plan['notice_language']:notification_language($plan['call_sign']);
    $key=hash('sha256','reply-plan:'.$plan['source'].':'.$plan['id']);
    $s=$pdo->prepare('SELECT request_id FROM qsl_reply_requests WHERE plan_id=? ORDER BY request_id LIMIT 1');$s->execute([$plan['id']]);$requestId=$s->fetchColumn();
    if($requestId){$bridge=oqrs_config();$db=$bridge['database']??(require $bridge['database_config']);$key=hash('sha256',json_encode([$db['host'],$db['port'],$db['database']]).':'.$requestId);}
    notification_enqueue($pdo,$cardId,['email'=>$email,'language'=>$language,'request_key'=>$key,'subject'=>'','body'=>'']);
}
function shipment_prepare(PDO $pdo,array $items,bool $approve): array {
    $permissions=shipment_request_permissions();if(!$permissions['cards']||!$permissions['wavelog']||empty($GLOBALS['integration_ready']))throw new InvalidArgumentException('未开放申请转寄送功能。');
    if(!$items||count($items)>100)throw new InvalidArgumentException('每批最多 100 条申请。');
    $byId=[];foreach($items as $item){if(!is_array($item)||!is_int($item['id']??null)||$item['id']<1||!is_int($item['revision']??null))throw new InvalidArgumentException('申请编号或版本无效。');$byId[$item['id']]=$item;}
    ksort($byId);$bridge=oqrs_config();$source=wavelog_source();$remoteSource=receipt_source($bridge);$ids=[];
    foreach($byId as $id=>$item){$s=$pdo->prepare('SELECT * FROM qsl_reply_plans WHERE id=?');$s->execute([$id]);$row=$s->fetch();if(!$row)throw new ReplyPlanConflict('申请已删除，请刷新。');reply_plan_lock($pdo,$row);}
    $pdo->beginTransaction();
    try{
        foreach($byId as $id=>$item){
            $s=$pdo->prepare('SELECT * FROM qsl_reply_plans WHERE id=? FOR UPDATE');$s->execute([$id]);$plan=$s->fetch();
            if(!$plan||$plan['source']!==$source||$plan['remote_source']!==$remoteSource||!in_array((int)$plan['station_id'],array_map('intval',$bridge['station_ids']),true))throw new InvalidArgumentException('申请来源或授权台站已改变。');
            if($plan['origin']!=='receipt'&&!$permissions['requests'])throw new InvalidArgumentException('没有申请审核权限。');
            if((int)$plan['revision']!==$item['revision'])throw new ReplyPlanConflict('申请已更新，请刷新后打印。');
            $cardId=shipment_plan_card($pdo,$plan);
            if($plan['approval']==='declined')throw new ReplyPlanConflict('未同意申请不能打印，请先审核。');
            if($approve&&$plan['approval']==='pending'&&!$permissions['requests'])throw new InvalidArgumentException('没有申请审核权限。');
            if(!$cardId){
                if($plan['qso_id']){
                    $qso=receipt_qso(oqrs_db($bridge),$bridge,(int)$plan['qso_id']);
                    if(strcasecmp($qso['COL_CALL'],$plan['call_sign'])!==0||$qso['COL_TIME_ON']!==$plan['qso_time']||(int)$qso['station_id']!==(int)$plan['station_id'])throw new ReplyPlanConflict('QSO 身份已改变，请刷新核对后打印。');
                    $payload=['id'=>(int)$plan['qso_id'],'call'=>$qso['COL_CALL'],'qso_date'=>$qso['COL_TIME_ON'],'station_id'=>(int)$qso['station_id'],'band'=>$qso['COL_BAND'],'mode'=>$qso['COL_MODE'],'gridsquare'=>$qso['COL_GRIDSQUARE']];
                    $pdo->prepare('INSERT INTO wavelog_qsos(source,qso_id,call_sign,payload) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE qso_id=VALUES(qso_id)')->execute([$plan['source'],$plan['qso_id'],$plan['call_sign'],json_encode($payload,JSON_THROW_ON_ERROR)]);
                }
                $pdo->prepare('INSERT INTO qsl_cards(record_no,call_sign,sent_date,address,incoming_card_received,status,public_token) VALUES(?,?,?,?,?,?,?)')->execute([generate_record_no($pdo),$plan['call_sign'],$plan['replied']?$plan['dispatched_date']:null,trim($plan['recipient_name']."\n".$plan['address']),(int)$plan['received'],$plan['replied']?'sent':'pending',generate_public_token($pdo)]);$cardId=(int)$pdo->lastInsertId();
                if($plan['qso_id']){
                    $pdo->prepare('INSERT INTO qsl_wavelog_links(card_id,source,qso_id) VALUES(?,?,?)')->execute([$cardId,$plan['source'],$plan['qso_id']]);
                    qso_gallery_adopt($pdo,$plan['source'],(int)$plan['qso_id'],$cardId,$plan['call_sign']);
                }
            }
            $pdo->prepare('INSERT INTO qsl_reply_cards(plan_id,card_id) VALUES(?,?) ON DUPLICATE KEY UPDATE card_id=VALUES(card_id)')->execute([$id,$cardId]);
            $s=$pdo->prepare('SELECT call_sign,status FROM qsl_cards WHERE id=? FOR UPDATE');$s->execute([$cardId]);$card=$s->fetch();
            if(strcasecmp($card['call_sign'],$plan['call_sign'])!==0)throw new InvalidArgumentException('关联卡片呼号不一致。');
            if($card['status']==='pending')$pdo->prepare('UPDATE qsl_cards SET address=? WHERE id=?')->execute([trim($plan['recipient_name']."\n".$plan['address']),$cardId]);
            shipment_notice_draft($pdo,$plan,$cardId);
            // requests approved by this print: their applicants are told the request was received (shipments.php)
            if($approve&&!$plan['replied']&&$plan['approval']!=='approved')$GLOBALS['shipment_newly_approved'][]=(int)$id;
            if($approve&&!$plan['replied']&&($plan['approval']!=='approved'||!$plan['scheduled']))$pdo->prepare("UPDATE qsl_reply_plans SET approval='approved',scheduled=1,replied=0,sync_status='pending',sync_error='',revision=revision+1 WHERE id=?")->execute([$id]);
            $ids[]=$cardId;
        }
        $pdo->commit();
    }catch(Throwable $e){$pdo->rollBack();throw $e;}
    return $ids;
}
/** WHERE part and parameters for the reply plans this account sees on the card shipping page, or null when none. */
function shipment_plan_scope(): ?array {
    $permissions=shipment_request_permissions();
    if(!$permissions['wavelog']||empty($GLOBALS['integration_ready']))return null;
    $bridge=oqrs_config();$stations=array_map('intval',$bridge['station_ids']);if(!$stations)return null;
    $sql='p.source=? AND p.remote_source=? AND p.station_id IN ('.implode(',',array_fill(0,count($stations),'?')).')';
    if(!$permissions['requests'])$sql.=" AND p.origin='receipt'";
    return [$sql,array_merge([wavelog_source(),receipt_source($bridge)],$stations)];
}
/** Stage of a shipping row that carries a reply plan; the card shipping page and the home page count by this rule. */
function shipment_flow(string $cardStatus,array $plan): string {
    return $cardStatus==='received'?'received':($plan['replied']?'sent':($plan['approval']==='pending'?'review':($plan['approval']==='declined'?'declined':'pending')));
}
/** Rows per stage exactly as shipment_rows() builds them, read from a few narrow columns (for the home page). */
function shipment_stage_counts(PDO $pdo): array {
    $counts=['review'=>0,'pending'=>0,'sent'=>0,'received'=>0,'declined'=>0];
    foreach($pdo->query('SELECT status,COUNT(*) AS n FROM qsl_cards GROUP BY status')->fetchAll() as $row)$counts[$row['status']]=($counts[$row['status']]??0)+(int)$row['n'];
    $scope=shipment_plan_scope();if(!$scope)return $counts;
    $s=$pdo->prepare('SELECT p.id,p.replied,p.approval,COALESCE(rc.card_id,wl.card_id) AS linked_card_id,c.status AS card_status FROM qsl_reply_plans p LEFT JOIN qsl_reply_cards rc ON rc.plan_id=p.id LEFT JOIN qsl_wavelog_links wl ON wl.source=p.source AND wl.qso_id=p.qso_id LEFT JOIN qsl_cards c ON c.id=COALESCE(rc.card_id,wl.card_id) WHERE '.$scope[0].' ORDER BY p.id DESC');
    $s->execute($scope[1]);$rows=[];
    // one row per card (a later plan replaces an earlier one, as in shipment_rows), or per plan without a card
    foreach($s->fetchAll() as $plan){$key=(int)($plan['linked_card_id']??0)?:-(int)$plan['id'];$rows[$key]=[$plan['card_status'],shipment_flow((string)($plan['card_status']??''),$plan)];}
    foreach($rows as [$cardStatus,$flow]){if($cardStatus!==null)$counts[$cardStatus]--;$counts[$flow]=($counts[$flow]??0)+1;}
    return $counts;
}
function shipment_rows(PDO $pdo): array {
    $cards=shipment_cards($pdo);$rows=[];foreach($cards as $card){$card['id']=(int)$card['id'];$rows[$card['id']]=$card;}
    $scope=shipment_plan_scope();if(!$scope)return array_values($rows);
    $s=$pdo->prepare('SELECT p.*,COALESCE(rc.card_id,wl.card_id) AS linked_card_id FROM qsl_reply_plans p LEFT JOIN qsl_reply_cards rc ON rc.plan_id=p.id LEFT JOIN qsl_wavelog_links wl ON wl.source=p.source AND wl.qso_id=p.qso_id WHERE '.$scope[0].' ORDER BY p.id DESC');$s->execute($scope[1]);
    foreach($s->fetchAll() as $plan){
        $cardId=(int)($plan['linked_card_id']??0);$key=$cardId?:-(int)$plan['id'];$card=$rows[$key]??['id'=>$key,'record_no'=>'','call_sign'=>$plan['call_sign'],'address'=>trim($plan['recipient_name']."\n".$plan['address']),'created_at'=>$plan['created_at'],'sent_date'=>$plan['dispatched_date'],'received_date'=>null,'status'=>$plan['replied']?'sent':'pending','incoming_card_received'=>(int)$plan['received']];
        unset($plan['linked_card_id']);$card['plan']=reply_public($plan);
        $card['flow_status']=shipment_flow((string)$card['status'],$plan);
        if(!$plan['replied'])$card['sent_date']=null;
        $card['notification_email']=$card['notification_email']??$plan['email'];$card['notification_status']=$card['notification_status']??($plan['email']!==''&&!$plan['replied']?'draft':'none');$card['notification_error']=$card['notification_error']??'';
        $rows[$key]=$card;
    }
    return array_values($rows);
}
