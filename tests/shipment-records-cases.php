<?php
// What a shipping record mails (QSO card, Eyeball card, item), records without a request, marking them mailed, and
// deleting records, received cards, tracking, messages and eQSL proofs. Runs inside notifications-smoke.php after
// request-details-cases.php ($pdo, $root, notice_http, verify_notice, $visitor, $planOf, $act).
foreach(['shipment-records.php','public-gallery.php'] as $lib)require_once __DIR__.'/../backend/lib/'.$lib;
$rowOf=function(int $id)use($pdo){return $pdo->query('SELECT * FROM qsl_cards WHERE id='.$id)->fetch();};
$listed=function(?int $card,?int $plan=null){foreach(notice_http('shipments.php')[1]['data']['cards'] as $row)if($plan!==null?(int)($row['plan']['id']??0)===$plan:(int)$row['id']===$card)return $row;return null;};
$received=function(string $call){return array_values(array_filter(notice_http('received.php')[1]['data']['cards'],fn($c)=>$c['call_sign']===$call));};
$image=function(int $card)use($pdo){$pdo->prepare('INSERT INTO qsl_card_images(card_id,image_data,thumbnail,width,height) VALUES(?,?,?,10,10)')->execute([$card,'full','thumb']);return (int)$pdo->lastInsertId();};
$new=fn(array $body)=>notice_http('cards.php',$body+['address'=>'Record road 9'],'POST');

// ---- records of the three kinds, without a request
foreach([['qso','R1QSO'],['eyeball','R2EYE'],['item','R3ITEM']] as [$kind,$call]){
    $made=$new(['call_sign'=>$call,'kind'=>$kind,'status'=>'pending','incoming_card_received'=>$kind!=='qso','incoming_received_at'=>'2026-03-01']);verify_notice($made[0]===201&&$made[1]['data']['status']==='pending'&&$made[1]['data']['sent_date']===null&&$made[1]['data']['card_kind']===$kind,'Record waiting to be mailed: '.$kind.' '.$made[2]);
    $row=$listed((int)$made[1]['data']['id']);verify_notice($row&&$row['kind']===$kind&&$row['kind_fixed']===false&&$row['status']==='pending','Listed as '.$kind);$ids[$kind]=(int)$made[1]['data']['id'];
}
verify_notice($new(['call_sign'=>'R4BAD','kind'=>'parcel','status'=>'pending'])[0]===422&&$new(['call_sign'=>'R4BAD','kind'=>'item','qso_id'=>410,'status'=>'pending'])[0]===422,'Unknown kinds and items with a QSO refused');
verify_notice($new(['call_sign'=>'R4BAD'])[0]!==201,'Without "waiting" the mailing date is required');
verify_notice(count($received('R2EYE'))===1&&$received('R2EYE')[0]['eyeball']===true&&$received('R2EYE')[0]['eyeball_request']===false&&!$received('R3ITEM')&&!(int)$rowOf($ids['item'])['incoming_card_received'],'An Eyeball card is a received card, an item never');
$edit=notice_http('cards.php?id='.$ids['item'],['call_sign'=>'R3ITEM','address'=>'Record road 10'],'PUT');verify_notice($edit[0]===200&&$edit[1]['data']['status']==='pending'&&$edit[1]['data']['card_kind']==='item','Editing a waiting record keeps it waiting');

// ---- mailed: not before a date is given; the QSO is marked in the log
fixture_qso($pdo,430,1,'R5LOG','2026-02-11 09:00','20m','FT8',['RST_SENT'=>'59']);
$made=$new(['call_sign'=>'R5LOG','kind'=>'qso','qso_id'=>430,'status'=>'pending']);verify_notice($made[0]===201,'Record for a QSO of the log');$linked=(int)$made[1]['data']['id'];
verify_notice($listed($linked)['kind_fixed']===true&&notice_http('shipments.php',['action'=>'kind','card'=>$linked,'kind'=>'item'],'POST')[0]===422&&notice_http('cards.php?id='.$linked,['call_sign'=>'R5LOG','address'=>'x','kind'=>'eyeball'],'PUT')[0]===422,'A record of a QSO stays a QSO card');
foreach([null,'','2999-01-01'] as $date)verify_notice(notice_http('shipments.php',['action'=>'ship','card'=>$linked,'sent_date'=>$date],'POST')[0]===422,'Mailing date needed');
verify_notice(notice_http('shipments.php',['action'=>'ship','card'=>$linked,'sent_date'=>'2026-03-02'],'POST')[0]===200&&$rowOf($linked)['status']==='sent'&&$rowOf($linked)['sent_date']==='2026-03-02','Mailed');
$q=logbook_qso($pdo,430);verify_notice($q['qsl_sent']==='Y'&&($q['adif']['QSLSDATE']??'')==='20260302','Marked sent in the log');
verify_notice(notice_http('shipments.php',['action'=>'ship','card'=>$linked,'sent_date'=>'2026-03-03'],'POST')[0]===409,'Mailed once');

// ---- an Eyeball request: mailed without waiting for the other card, made an item afterwards, and back
$pdo->exec("INSERT INTO qsl_reply_plans(source,remote_source,qso_id,call_sign,qso_time,station_id,origin,approval,qsl_route,received,replied,scheduled,address,email,notes,address_source,notice_language,notice_body) SELECT source,remote_source,NULL,'R6EYE',UTC_TIMESTAMP(),1,'eyeball','pending','D',0,0,0,'Eye street 3','','Eyeball：对方已寄出卡片（平信，无单号）','request','en','' FROM qsl_reply_plans WHERE qso_id=420");
$eye=(int)$pdo->lastInsertId();$revision=fn(int $id)=>(int)$pdo->query('SELECT revision FROM qsl_reply_plans WHERE id='.$id)->fetchColumn();
verify_notice($listed(null,$eye)['kind']==='eyeball'&&$act($eye,['action'=>'approve'])[0]===200&&$act($eye,['action'=>'ship','sent_date'=>'2026-03-04'])[0]===200,'Mailed although the other card has not arrived');
verify_notice($act($eye,['action'=>'incoming','received'=>true,'received_date'=>'2026-03-05'])[0]===200&&count($received('R6EYE'))===1,'Its card arrives later');
$eyeCard=(int)$received('R6EYE')[0]['id'];$hidden=$image($eyeCard);
verify_notice(notice_http('shipments.php',['action'=>'kind','plan'=>$eye,'revision'=>0,'kind'=>'item'],'POST')[0]===409&&notice_http('shipments.php',['action'=>'kind','plan'=>$eye,'revision'=>$revision($eye),'kind'=>'x'],'POST')[0]===422&&notice_http('shipments.php',['action'=>'kind','plan'=>$eye,'revision'=>$revision($eye),'kind'=>'item'],'POST',false)[0]===401,'Kind changes are checked');
$before=$revision($eye);$r=notice_http('shipments.php',['action'=>'kind','plan'=>$eye,'revision'=>$before,'kind'=>'item'],'POST');verify_notice($r[0]===200&&$r[1]['data']['revision']===$before+1&&$listed(null,$eye)['kind']==='item'&&!$received('R6EYE')&&!array_filter(public_gallery_items($pdo),fn($i)=>$i['call_sign']==='R6EYE')&&public_gallery_image($pdo,'c'.$hidden,true)===null,'As an item it leaves the received list and the public gallery');
$token=$rowOf($eyeCard)['public_token'];$pdo->exec("UPDATE qsl_cards SET incoming_card_received=0,return_address='Give it back 1' WHERE id=".$eyeCard);$page=notice_http('public.php?token='.$token,['visitor_message'=>'Got it, thanks'],'POST',false);
verify_notice($page[0]===200&&$page[1]['data']['item']===true&&!isset($page[1]['data']['return_address']),'Nothing is asked back for an item');$pdo->exec('UPDATE qsl_cards SET incoming_card_received=1 WHERE id='.$eyeCard);
verify_notice(shipment_target_is_item($pdo,'card:'.$eyeCard)&&shipment_target_is_item($pdo,'plan:'.$eye),'No automatic mail about a "QSL card" for an item');
verify_notice(notice_http('shipments.php',['action'=>'kind','plan'=>$eye,'revision'=>$revision($eye),'kind'=>'eyeball'],'POST')[0]===200&&count($received('R6EYE'))===1&&count(array_filter(public_gallery_items($pdo),fn($i)=>$i['call_sign']==='R6EYE'&&$i['eyeball']))===1,'And back to an Eyeball card');

// ---- deleting a received card: photos and date go, our shipping record stays
$pdo->prepare("INSERT INTO qsl_gallery_hidden(kind,image_id) VALUES('card',?)")->execute([$hidden]);
verify_notice(notice_http('received.php?id='.$eyeCard,null,'DELETE',false)[0]===401&&notice_http('received.php?id=0',null,'DELETE')[0]===422&&notice_http('received.php?id=qso:999999',null,'DELETE')[0]===422,'Deleting received cards is checked');
verify_notice(notice_http('received.php?id='.$eyeCard,null,'DELETE')[0]===200&&!$received('R6EYE')&&$listed(null,$eye)&&(int)$rowOf($eyeCard)['incoming_card_received']===0&&!(int)$pdo->query('SELECT received FROM qsl_reply_plans WHERE id='.$eye)->fetchColumn()
    &&(int)$pdo->query('SELECT (SELECT COUNT(*) FROM qsl_card_images WHERE card_id='.$eyeCard.')+(SELECT COUNT(*) FROM qsl_incoming_details WHERE card_id='.$eyeCard.')+(SELECT COUNT(*) FROM qsl_gallery_hidden WHERE kind=\'card\' AND image_id='.$hidden.')')->fetchColumn()===0,'Received Eyeball card deleted, the shipping record stays');
verify_notice(notice_http('received.php?id='.$eyeCard,null,'DELETE')[0]===422,'Deleted once');

// ---- deleting the record of a QSO gives the received card back to the QSO, photos and "hidden" mark included
$pdo->exec('UPDATE qsl_cards SET incoming_card_received=1 WHERE id='.$linked);$pdo->exec("REPLACE INTO qsl_incoming_details(card_id,incoming_received_at,incoming_grid) VALUES($linked,'2026-03-06 00:00:00','PM95')");$photo=$image($linked);$pdo->prepare("INSERT INTO qsl_gallery_hidden(kind,image_id) VALUES('card',?)")->execute([$photo]);
$pdo->exec("REPLACE INTO qsl_card_tracking(card_id,carrier,tracking_no,status) VALUES($linked,'cn_letter','AB123','in_transit')");
verify_notice(notice_http('tracking.php',['action'=>'clear','card_id'=>$linked],'POST')[0]===200&&(int)$pdo->query('SELECT COUNT(*) FROM qsl_card_tracking WHERE card_id='.$linked)->fetchColumn()===0,'Tracking cleared');
verify_notice(notice_http('shipments.php',['action'=>'delete','items'=>[['card'=>$linked]]],'POST',false)[0]===401&&notice_http('shipments.php',['action'=>'delete','items'=>[]],'POST')[0]===422&&notice_http('shipments.php',['action'=>'delete','items'=>[['card'=>'5']]],'POST')[0]===422,'Deleting records is checked');
verify_notice(notice_http('shipments.php',['action'=>'delete','items'=>[['card'=>$ids['qso']],['card'=>999999]]],'POST')[0]===409&&$rowOf($ids['qso']),'All or none');
verify_notice(notice_http('shipments.php',['action'=>'delete','items'=>[['card'=>$linked]]],'POST')[1]['data']['deleted']===1&&!$rowOf($linked),'Record deleted');
$kept=$pdo->query('SELECT * FROM qsl_qso_receipts WHERE qso_id=430')->fetch();$keptImage=$pdo->query('SELECT i.* FROM qsl_qso_images i JOIN qsl_qso_receipts r ON r.id=i.receipt_id WHERE r.qso_id=430')->fetch();
verify_notice($kept&&(int)$kept['received']===1&&$kept['incoming_grid']==='PM95'&&str_starts_with($kept['incoming_received_at'],'2026-03-06')&&$keptImage&&$keptImage['image_data']==='full','The received card is still there, now with its QSO');
verify_notice((int)$pdo->query("SELECT COUNT(*) FROM qsl_gallery_hidden WHERE kind='qso' AND image_id=".(int)$keptImage['id'])->fetchColumn()===1&&(int)$pdo->query("SELECT COUNT(*) FROM qsl_gallery_hidden WHERE kind='card' AND image_id=".$photo)->fetchColumn()===0,'Its photo stays hidden from the public');
verify_notice(logbook_qso($pdo,430)['qsl_sent']==='Y','A mailed card stays marked in the log');
$pdo->exec("UPDATE qsl_log_qsos SET qsl_rcvd='Y' WHERE qso_id=430");
verify_notice(notice_http('received.php?id=qso:'.(int)$kept['id'],null,'DELETE')[0]===200&&!$pdo->query('SELECT 1 FROM qsl_qso_receipts WHERE qso_id=430')->fetchColumn()&&!$received('R5LOG'),'Received card of a QSO deleted');

// ---- deleting requests at any stage, with their envelope; the log's "queued" mark goes
fixture_qso($pdo,440,1,'R7REQ','2026-02-12 09:00','20m','FT8',['RST_SENT'=>'59']);fixture_qso($pdo,441,1,'R7REQ','2026-02-13 09:00','40m','FT8',['RST_SENT'=>'59']);
$visitor(440,'R7REQ','2026-02-12','09:00',['address'=>'Request way 1','message'=>'']);$request=(int)$planOf(440)['id'];
verify_notice($envelope($request,'each',[441])[0]===200&&$act($request,['action'=>'approve'])[0]===200,'Approved with a second QSO');
$printed=notice_http('shipments.php',['action'=>'print','qr'=>false,'plans'=>[['id'=>$request,'revision'=>$revision($request)]]],'POST');verify_notice($printed[0]===200,'Printed: two cards');
for($i=0;$i<30&&(logbook_qso($pdo,440)['qsl_sent']??'')!=='R';$i++)usleep(100000);verify_notice(logbook_qso($pdo,440)['qsl_sent']==='R','Queued in the log');
$extraCard=(int)$pdo->query('SELECT card_id FROM qsl_card_qsos WHERE qso_id=441')->fetchColumn();verify_notice($extraCard>0,'Second card made');
verify_notice(notice_http('shipments.php?details='.$request)[1]['data']['can_delete']===true,'Deletable at any stage');
verify_notice(notice_http('shipments.php',['action'=>'delete','items'=>[['plan'=>$request,'revision'=>0]]],'POST')[0]===409&&notice_http('cards.php?id='.$extraCard,null,'DELETE')[0]===409,'Stale pages and cards of a request are refused');
verify_notice(notice_http('shipments.php',['action'=>'delete','items'=>[['plan'=>$request,'revision'=>$revision($request)],['plan'=>$eye,'revision'=>$revision($eye)]]],'POST')[1]['data']['deleted']===2&&!$planOf(440)&&!$planOf(441)&&!$rowOf($extraCard)&&!$rowOf($eyeCard),'Two requests deleted with every card of the envelope');
$left=logbook_qso($pdo,440);verify_notice(!in_array($left['qsl_sent'],['R','Y'],true),'No longer queued in the log');

// ---- message and proof
$pdo->exec("UPDATE qsl_cards SET visitor_message='Private words' WHERE id=".$ids['eyeball']);
verify_notice(notice_http('shipments.php',['action'=>'delete_message','card'=>$ids['eyeball']],'POST')[1]['data']['deleted']===true&&$rowOf($ids['eyeball'])['visitor_message']==='','Message deleted');
$pdo->exec("INSERT INTO qsl_eqsl_proofs(id,request_key,callsign,station_id,qso_utc,frequency,email,message,image_data,created_at) VALUES('".str_repeat('e',32)."','".str_repeat('k',64)."','R8PROOF',1,'2026-02-14 09:00:00','14.074','p@example.test','','jpeg',UTC_TIMESTAMP())");$proof=str_repeat('e',32);
verify_notice(notice_http('eqsl-proofs.php?id='.$proof,null,'DELETE')[0]===200&&notice_http('eqsl-proofs.php?id='.$proof,null,'DELETE')[0]===404,'Proof deleted');
$pdo->exec("UPDATE qsl_cards SET status='sent',sent_date='2026-03-07' WHERE id=".$ids['eyeball']);$pdo->exec("INSERT INTO qsl_mail_jobs(kind,target,due_at,status,created_at) VALUES('card_mailed','card:{$ids['eyeball']}','2099-01-01 00:00:00','pending',UTC_TIMESTAMP())");
$cancel=fn()=>notice_http('visitor-mails.php',['action'=>'cancel','kind'=>'card_mailed','card_id'=>$ids['eyeball']],'POST');
verify_notice($cancel()[0]===200&&$pdo->query("SELECT status FROM qsl_mail_jobs WHERE target='card:{$ids['eyeball']}'")->fetchColumn()==='skipped'&&$cancel()[0]===409,'Scheduled mail cancelled once');
foreach($ids as $id)notice_http('cards.php?id='.$id,null,'DELETE');verify_notice(!$pdo->query('SELECT 1 FROM qsl_cards WHERE id IN ('.implode(',',$ids).')')->fetchColumn(),'Records without a request deleted');
$acts=$pdo->query('SELECT action,details FROM qsl_business_audit')->fetchAll();
foreach(['shipment_kind','card_ship','receipt_delete','plan_delete','card_delete','message_delete','tracking_delete','eqsl_proof_delete'] as $a)verify_notice(in_array($a,array_column($acts,'action'),true),'Audited: '.$a);
verify_notice(!preg_match('/Record road|Eye street|Request way|Private words|p@example/',implode("\n",array_column($acts,'details'))),'No addresses or messages in the audit');
$homeMatches('after deleting records');
