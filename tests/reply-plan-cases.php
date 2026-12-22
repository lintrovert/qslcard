<?php
declare(strict_types=1);
// Part of receipt-smoke.php: a visitor's request reviewed, approved, mailed (with the marks in the log), a reply planned
// with a received card, a request without a QSO, marks that cannot be written, receipt notices, Eyeball cards.
verify(request_test('reply-plans.php')[0]===401,'Reply queue authentication');
$logBefore=$pdo->query('SELECT raw FROM qsl_log_qsos ORDER BY id')->fetchAll();
$queue=request_test('reply-plans.php?filter=review',null,true);
verify($queue[0]===200&&count($queue[1]['data']['rows'])===1,'The request waits for review: '.json_encode($queue[1]));$plan=$queue[1]['data']['rows'][0];
verify($plan['qso_id']===1&&$plan['origin']==='request'&&$plan['approval']==='pending'&&!$plan['scheduled'],'With its QSO, pending');
clear_limit();verify(request_test('oqrs.php',$paper)[0]===200&&(int)$pdo->query('SELECT COUNT(*) FROM qsl_reply_plans')->fetchColumn()===1,'Asking again stores nothing new');
verify($pdo->query('SELECT raw FROM qsl_log_qsos ORDER BY id')->fetchAll()===$logBefore,'A request changes nothing in the log');
$data=['revision'=>$plan['revision'],'replied'=>false,'scheduled'=>true];
verify(request_test('reply-plans.php',['id'=>$plan['id'],'reply_plan'=>$data],true,null,'PUT')[0]===422,'Cannot schedule before agreement');
verify(request_test('reply-plans.php',['id'=>$plan['id'],'action'=>'approve','revision'=>0],true)[0]===409,'Approval stale version');
$approved=request_test('reply-plans.php',['id'=>$plan['id'],'action'=>'approve','revision'=>$plan['revision']],true);
verify($approved[0]===200,'Approve application: '.json_encode($approved[1]));
// the marks are written after the response: wait for them
$settled=static function(string $filter,int $id): ?array {$row=null;for($i=0;$i<50;$i++){$rows=array_values(array_filter(request_test('reply-plans.php?filter='.$filter,null,true)[1]['data']['rows'],static fn($r)=>$r['id']===$id));$row=$rows[0]??null;if($row&&$row['sync_status']!=='pending')break;usleep(50000);}return $row;};
$receipt=static function(int $qsoId): ?array {$plan=null;for($i=0;$i<50;$i++){$plan=request_test('qso-receipt.php?qso_id='.$qsoId,null,true)[1]['data']['reply_plan'];if(($plan['sync_status']??'')!=='pending')break;usleep(50000);}return $plan;};
$plan=$settled('pending',$plan['id']);
verify($plan&&$plan['approval']==='approved'&&$plan['scheduled']&&$plan['sync_status']==='ok','Approved uses pending reply queue: '.json_encode($plan));
verify($qso(1)['qsl_sent']==='R','The log shows a card is due');
verify(!isset($plan['remote_source'],$plan['notice_body'],$plan['notice_subject']),'Private mail snapshot not in queue');
$declined=request_test('reply-plans.php',['id'=>$plan['id'],'action'=>'decline','revision'=>$plan['revision']],true);verify($declined[0]===200,'Decline');
$plan=$settled('declined',$plan['id']);
verify(request_test('reply-plans.php',['id'=>$plan['id'],'action'=>'approve','revision'=>$plan['revision']],true)[0]===200,'Can reconsider declined application');
$plan=$settled('pending',$plan['id']);
$ship=['id'=>$plan['id'],'action'=>'ship','revision'=>$plan['revision'],'sent_date'=>'9999-01-01'];
verify(request_test('reply-plans.php',$ship,true)[0]===422,'Future dispatch rejected');$ship['sent_date']='2026-01-05';
verify(request_test('reply-plans.php',$ship,true)[0]===200,'Explicit actual dispatch');
$done=$settled('replied',$plan['id']);
verify($done['replied']&&!$done['scheduled']&&$done['sync_status']==='ok','Dispatch complete');
$sentQso=$qso(1);verify($sentQso['qsl_sent']==='Y'&&$sentQso['adif']['QSLSDATE']==='20260105','Marked sent with the mailing date only after dispatch');
verify(request_test('reply-plans.php',['id'=>$done['id'],'action'=>'approve','revision'=>$done['revision']],true)[0]===409,'Completed cannot reopen by approval');
$receive=['qso_id'=>2,'confirm_callsign'=>'TEST1','kind'=>'paper','received'=>true,'received_date'=>'2026-02-01','reply_plan'=>['revision'=>0,'replied'=>false,'scheduled'=>true]];
$saved=request_test('qso-receipt.php',$receive,true);verify($saved[0]===200,'Optional contact fields: '.json_encode($saved[1]));
$plan2=$receipt(2);
verify($plan2['origin']==='receipt'&&$plan2['approval']==='approved'&&$plan2['scheduled']&&$plan2['notice_status']==='none'&&$plan2['sync_status']==='ok'&&$qso(2)['qsl_sent']==='R','Receipt schedule without mail: '.json_encode($plan2));
verify(request_test('qso-receipt.php',$receive,true)[0]===409,'Stale receipt plan blocks the change');
$receive['reply_plan']['revision']=$plan2['revision'];$receive['reply_plan']['send_notice']=true;$receive['reply_plan']['email']='visitor@example.test';
verify(request_test('qso-receipt.php',$receive,true)[0]===422,'Disabled SMTP never queues mail');
unset($receive['reply_plan']);$receive['received']=false;verify(request_test('qso-receipt.php',$receive,true)[0]===200,'Cancel receipt without erasing plan');
verify(request_test('reply-plans.php?filter=pending',null,true)[1]['data']['total']===0,'Unreceived receipt-only plan hidden');
// a request no QSO of the log fits: kept for the owner, approved but not mailed until the log is checked
clear_limit();$unknown=['station_id'=>1,'callsign'=>'UN1KNOWN','date'=>'2026-03-01','time'=>'10:00','band'=>'40m','mode'=>'CW','qslroute'=>'D','address'=>'Street 1','message'=>'<script>bad</script>'];
verify(request_test('oqrs.php',$unknown)[0]===200,'Request without a QSO accepted');
verify(request_test('oqrs.php',array_replace($unknown,['station_id'=>3]))[0]===422,'Not for a station closed for requests');
$queue=request_test('reply-plans.php?filter=review',null,true);$unknown=$queue[1]['data']['rows'][0];
verify(count($queue[1]['data']['rows'])===1&&$unknown['qso_id']===null&&$unknown['call_sign']==='UN1KNOWN','Kept without a QSO');
verify(request_test('reply-plans.php',['id'=>$unknown['id'],'action'=>'approve','revision'=>$unknown['revision']],true)[0]===200,'Approved without a QSO');
$unknown=$settled('pending',$unknown['id']);verify($unknown['sync_status']==='none','Nothing to mark in the log: '.json_encode($unknown));
$no=request_test('reply-plans.php',['id'=>$unknown['id'],'action'=>'ship','revision'=>$unknown['revision'],'sent_date'=>'2026-03-05'],true);
verify($no[0]===422&&str_contains($no[1]['error'],'还没有对应的 QSO'),'Not mailed before the log is checked');
verify((int)$pdo->query('SELECT COUNT(*) FROM qsl_card_notifications')->fetchColumn()===0,'Planning creates no dispatch notice');
$receive['received']=true;verify(request_test('qso-receipt.php',$receive,true)[0]===200,'Restore received plan');
// a QSO the log already shows as sent is not set back; one that changed is reported and can be tried again
$again=static fn(array $p)=>request_test('reply-plans.php',['id'=>$p['id'],'action'=>'sync','revision'=>$p['revision']],true)[0]===200;
$plan2=$receipt(2);logbook_patch($pdo,[2=>['QSL_SENT'=>'Y','QSLSDATE'=>'20260210']]);
verify($again($plan2)&&$receipt(2)['sync_status']==='ok'&&$qso(2)['qsl_sent']==='Y'&&$qso(2)['adif']['QSLSDATE']==='20260210','Already sent is not set back');
logbook_patch($pdo,[2=>['QSL_SENT'=>'R']]);
$pdo->exec("UPDATE qsl_log_qsos SET time_on='2026-02-01 13:00:00' WHERE qso_id=2");
verify($again($plan2)&&($p=(static function() use($pdo,$plan2){for($i=0;$i<50;$i++){$r=$pdo->query('SELECT sync_status,sync_error FROM qsl_reply_plans WHERE id='.(int)$plan2['id'])->fetch();if($r['sync_status']!=='pending')break;usleep(50000);}return $r;})())['sync_status']==='failed'&&str_contains($p['sync_error'],'不一致'),'A QSO that no longer fits is reported: '.json_encode($p??null,JSON_UNESCAPED_UNICODE));
$pdo->exec("UPDATE qsl_log_qsos SET time_on='2026-02-01 12:00:00' WHERE qso_id=2");
verify($again($plan2)&&$receipt(2)['sync_status']==='ok','Trying again works');
$plan2=$receipt(2);
require_once __DIR__.'/../backend/lib/reply-plans.php';
$localPdo=$pdo;
// receipt / reply notices to the other station are off until the owner switches them on (only the shipping notice is on)
verify(reply_templates($localPdo)['enabled']===false,'Receipt notice off by default');mail_option_enabled_save($localPdo,'receipt',true);
$templates=reply_templates($localPdo);$templates['bilingual']=true;reply_templates_save($localPdo,$templates);
$q=$qso(2);$localPdo->beginTransaction();
$mailPlan=['revision'=>$plan2['revision'],'replied'=>false,'scheduled'=>true,'email'=>'visitor@example.test','send_notice'=>true];
$id=reply_save($localPdo,$q,true,$mailPlan);
$localPdo->commit();
$templates['bilingual']=false;reply_templates_save($localPdo,$templates);
$sent=0;reply_dispatch($localPdo,$id,function($notice)use(&$sent){verify(str_contains($notice['body'],'mailing date has not yet been set'),'No invented mailing deadline');verify(str_contains($notice['body'],'具体寄出日期尚未确定。'),'Chinese secondary schedule');verify(str_contains($notice['body'],"--------------------\n中文"),'Queued bilingual snapshot survives later setting change');verify(site_mail_body($notice['body'],$notice['language'])===$notice['body'],'Transport footer does not duplicate');$sent++;});
reply_dispatch($localPdo,$id,function()use(&$sent){$sent++;});verify($sent===1,'Explicit receipt notice dispatched once');
$mailPlan['revision']++;$localPdo->beginTransaction();reply_save($localPdo,$q,true,$mailPlan);$localPdo->commit();
reply_dispatch($localPdo,$id,function()use(&$sent){$sent++;});verify($sent===1,'Saving again does not requeue sent notice');
rejected(fn()=>reply_input(['replied'=>false,'scheduled'=>true,'email'=>'invalid']),'Optional but invalid email');
rejected(fn()=>reply_input(['replied'=>false,'scheduled'=>true,'planned_date'=>'2026-02-30']),'Invalid planned date');

// ---- Eyeball requests (no QSO): the other station's card is confirmed on the shipping page, with its date
$ins=$localPdo->prepare("INSERT INTO qsl_reply_plans(source,remote_source,qso_id,call_sign,qso_time,station_id,origin,approval,band,mode,qsl_route,received,replied,scheduled,address,email,notes,address_source,notice_language,notice_body,sync_status) VALUES(?,?,NULL,'BV2EYE',UTC_TIMESTAMP(),?,'eyeball','approved','','','D',0,0,1,'Addr','','Eyeball：对方已寄出卡片（平信）','request','zh','','none')");
$ins->execute([qso_log_key($pdo),qso_log_key($pdo),$q['station_id']]);$eye=(int)$localPdo->lastInsertId();
$rev=fn(int $id)=>(int)$localPdo->query("SELECT revision FROM qsl_reply_plans WHERE id=$id")->fetchColumn();
verify(request_test('reply-plans.php',['id'=>$plan2['id'],'action'=>'incoming','revision'=>$rev((int)$plan2['id']),'received'=>true,'received_date'=>'2026-02-01'],true)[0]===422,'QSO cards are not confirmed here');
verify(request_test('reply-plans.php',['id'=>$eye,'action'=>'incoming','revision'=>$rev($eye),'received'=>true,'received_date'=>'2999-01-01'],true)[0]===422,'Future date rejected');
$r=request_test('reply-plans.php',['id'=>$eye,'action'=>'incoming','revision'=>$rev($eye),'received'=>true,'received_date'=>'2026-02-01'],true);
verify($r[0]===200&&$r[1]['data']['received']===true&&is_int($r[1]['data']['card_id']),'Eyeball card confirmed, card record created: '.json_encode($r[1]));
$eyeCard=$r[1]['data']['card_id'];
verify((int)$localPdo->query("SELECT plan_id FROM qsl_reply_cards WHERE card_id=$eyeCard")->fetchColumn()===$eye&&(int)$localPdo->query("SELECT incoming_card_received FROM qsl_cards WHERE id=$eyeCard")->fetchColumn()===1&&$localPdo->query("SELECT incoming_received_at FROM qsl_incoming_details WHERE card_id=$eyeCard")->fetchColumn()==='2026-02-01 00:00:00','New record linked, received, dated');
$rec=request_test('received.php',null,true);$mine=array_values(array_filter($rec[1]['data']['cards'],fn($c)=>$c['id']===$eyeCard));
verify($rec[0]===200&&count($mine)===1&&$mine[0]['eyeball']===true&&$mine[0]['plan_id']===$eye,'Received cards: Eyeball flagged with its request: '.json_encode($mine));
verify(request_test('reply-plans.php',['id'=>$eye,'action'=>'incoming','revision'=>0,'received'=>false],true)[0]===409,'Stale revision refused');
// with the record: its "card received" state and date follow, and no second record is made
verify(request_test('reply-plans.php',['id'=>$eye,'action'=>'incoming','revision'=>$rev($eye),'received'=>true,'received_date'=>'2026-02-03'],true)[0]===200&&(int)$localPdo->query("SELECT COUNT(*) FROM qsl_reply_cards WHERE plan_id=$eye")->fetchColumn()===1,'Confirm again: same record');
verify((int)$localPdo->query("SELECT incoming_card_received FROM qsl_cards WHERE id=$eyeCard")->fetchColumn()===1&&$localPdo->query("SELECT incoming_received_at FROM qsl_incoming_details WHERE card_id=$eyeCard")->fetchColumn()==='2026-02-03 00:00:00','Card record: received with date');
verify(request_test('reply-plans.php',['id'=>$eye,'action'=>'incoming','revision'=>$rev($eye),'received'=>false],true)[0]===200&&(int)$localPdo->query("SELECT received FROM qsl_reply_plans WHERE id=$eye")->fetchColumn()===0&&(int)$localPdo->query("SELECT incoming_card_received FROM qsl_cards WHERE id=$eyeCard")->fetchColumn()===0&&$localPdo->query("SELECT incoming_received_at FROM qsl_incoming_details WHERE card_id=$eyeCard")->fetchColumn()===null,'Set back to not received');
verify((int)$localPdo->query("SELECT COUNT(*) FROM qsl_business_audit WHERE action='plan_update' AND entity_id='$eye'")->fetchColumn()>=3,'Audited');