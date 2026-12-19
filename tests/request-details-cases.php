<?php
// Request details (卡片寄送 → 详情) and one-envelope bundles: the request's QSO from the log, address and message, the
// call sign's other QSOs, one card or a card each, members following the request, mailing writes every QSO to
// Wavelog, restore to review and delete (also in Wavelog). Runs inside notifications-smoke.php after
// shipment-request-cases.php ($pdo, $remoteName, $root, notice_http, verify_notice, $syncNow, $homeMatches).
$wl='`'.$remoteName.'`';
$pdo->exec("ALTER TABLE $wl.TABLE_HRD_CONTACTS_V01 ADD COL_RST_SENT VARCHAR(8) NOT NULL DEFAULT '59',ADD COL_RST_RCVD VARCHAR(8) NOT NULL DEFAULT '57'");
$addQso=$pdo->prepare("INSERT INTO $wl.TABLE_HRD_CONTACTS_V01(COL_PRIMARY_KEY,station_id,COL_CALL,COL_TIME_ON,COL_BAND,COL_MODE,COL_SUBMODE,COL_GRIDSQUARE,COL_FREQ,COL_FREQ_RX,COL_QSL_SENT,COL_QSL_RCVD,COL_EQSL_QSL_RCVD) VALUES(?,?,?,?,?,?,'',?,?,?,?,?,'N')");
foreach([[401,1,'JA5BUN','2026-02-01 10:00:00','20m','FT8','PM74',14074000,null,'N','N'],
         [402,1,'JA5BUN','2026-02-03 11:00:00','40m','CW','PM74',7020000,null,'N','Y'],
         [403,1,'JA5BUN','2026-02-05 12:00:00','15m','SSB','PM74',21250000,21300000,'N','N'],
         [404,1,'JA5BUN','2026-01-20 09:00:00','10m','FT8','PM74',28074000,null,'Y','N'],   // already mailed
         [405,2,'JA5BUN','2026-02-06 09:00:00','20m','FT8','PM74',14074000,null,'N','N'],   // a station outside this account
         [410,1,'JA6DEL','2026-02-07 09:00:00','20m','FT8','PM63',14074000,null,'N','N'],
         [411,1,'JA6DEL','2026-02-08 09:00:00','40m','FT8','PM63',7074000,null,'N','N'],
         [420,1,'JA7STN','2026-02-09 09:00:00','20m','FT8','QM07',14074000,null,'N','N'],
         [421,3,'JA7STN','2026-02-09 10:00:00','20m','FT8','QM07',14074000,null,'N','N']] as $row)$addQso->execute($row);
$addRequest=$pdo->prepare("INSERT INTO $wl.oqrs(`date`,`time`,band,mode,requestcallsign,station_id,note,email,qslroute,status,qsoid) VALUES(?,?,?,?,?,1,?,?,'D',0,?)");
$addRequest->execute(['2026-02-01','10:00','20m','FT8','JA5BUN',"[QSL-NOTIFY-LANG:ja]\nPostal address:\nBundle street 5\n\nThanks for the QSO 73",'bundle@example.test',401]);$bundleRequest=(int)$pdo->lastInsertId();
$addRequest->execute(['2026-02-07','09:00','20m','FT8','JA6DEL',"Postal address:\nDelete road 6\n\nPlease QSL",'',410]);$deleteRequest=(int)$pdo->lastInsertId();
$addRequest->execute(['2026-02-08','09:00','40m','FT8','JA6DEL',"Postal address:\nDelete road 6\n\nAnd this one",'',411]);$keepRequest=(int)$pdo->lastInsertId();
$addRequest->execute(['2026-02-09','09:00','20m','FT8','JA7STN',"Postal address:\nStation lane 7\n\n",'',420]);
$syncNow();
$planOf=fn(int $qsoId)=>$pdo->query('SELECT * FROM qsl_reply_plans WHERE qso_id='.$qsoId)->fetch();
$act=fn(int $id,array $body)=>notice_http('reply-plans.php',$body+['id'=>$id,'revision'=>(int)$pdo->query('SELECT revision FROM qsl_reply_plans WHERE id='.$id)->fetchColumn()],'POST');
$envelope=fn(int $id,string $cards,array $qsos)=>$act($id,['action'=>'bundle','bundle'=>['cards'=>$cards,'qsos'=>$qsos]]);
$lead=$planOf(401);$leadId=(int)$lead['id'];verify_notice($lead&&$lead['approval']==='pending','Envelope fixture request imported');

// details: the request's QSO from the log, address, e-mail, the message without its tags, the Wavelog request
verify_notice(notice_http('shipments.php?details='.$leadId,null,'GET',false)[0]===401,'Details require authentication');
$details=notice_http('shipments.php?details='.$leadId);verify_notice($details[0]===200,'Details readable: '.$details[2]);$d=$details[1]['data'];
verify_notice($d['qso']['qso_id']===401&&$d['qso']['freq']==='14.074'&&$d['qso']['rst_sent']==='59'&&$d['qso']['rst_rcvd']==='57'&&$d['qso']['grid']==='PM74'&&$d['station_callsign']==='BA1TEST','Details show the requested QSO from the log');
verify_notice($d['message']==='Thanks for the QSO 73'&&$d['plan']['address']==='Bundle street 5'&&$d['plan']['email']==='bundle@example.test','Details show address, e-mail and the message without its tags');
verify_notice(array_column($d['requests'],'id')===[$bundleRequest]&&$d['can_review']===true&&$d['can_delete']===false&&$d['wavelog_error']==='','Details name the Wavelog request and the allowed actions');
$related=array_column($d['related'],null,'qso_id');$keys=array_keys($related);sort($keys);
verify_notice($keys===[402,403,404],'Related QSOs: the call sign in this account\'s stations, without the request itself: '.json_encode($keys));
verify_notice($related[402]['block']===''&&$related[403]['block']===''&&$related[404]['block']==='sent'&&$related[403]['freq']==='21.25'&&$related[403]['freq_rx']==='21.3'&&$related[402]['qsl_rcvd']==='Y','Related QSOs: mailed ones blocked, split frequency and received card shown');
verify_notice(notice_http('shipments.php?details=999999')[0]===409&&notice_http('shipments.php?details=abc')[0]===422,'Unknown or invalid details refused');

// the envelope: QSOs nobody asked about get a plan of their own that follows the request
$r=$envelope($leadId,'one',[402,403]);verify_notice($r[0]===200,'Envelope saved: '.$r[2]);
$m402=$planOf(402);$m403=$planOf(403);
verify_notice((int)$m402['bundle_of']===$leadId&&$m402['origin']==='extra'&&$m402['approval']==='pending'&&(int)$m402['received']===1&&(int)$m403['received']===0&&$m402['address']==='Bundle street 5'&&$m402['email']==='','Added QSOs follow the request, without an e-mail of their own');
foreach([[404,'a mailed QSO'],[405,'another station\'s QSO'],[401,'the request\'s own QSO'],[999,'an unknown QSO']] as [$bad,$label])verify_notice($envelope($leadId,'one',[402,403,$bad])[0]===422,'Envelope refuses '.$label);
verify_notice($act($leadId,['action'=>'bundle','bundle'=>['cards'=>'two','qsos'=>[]]])[0]===422&&$act($leadId,['action'=>'bundle','bundle'=>['cards'=>'one','qsos'=>['402']]])[0]===422,'Envelope input validated');
verify_notice((int)$planOf(403)['bundle_of']===$leadId,'A refused change keeps the envelope');
verify_notice($act((int)$m402['id'],['action'=>'approve'])[0]===409&&$envelope((int)$m402['id'],'one',[])[0]===409&&notice_http('shipments.php?details='.(int)$m402['id'])[0]===409,'A member is handled through its request');
$rows=array_values(array_filter(notice_http('shipments.php')[1]['data']['cards'],fn($r)=>$r['call_sign']==='JA5BUN'));
verify_notice(count($rows)===1&&$rows[0]['flow_status']==='review'&&$rows[0]['bundle']['cards']==='one'&&array_column($rows[0]['bundle']['qsos'],'qso_id')===[402,403],'One row per envelope, its QSOs listed with it');
$homeMatches('envelope in review');
$plain=notice_http('reply-plans.php?filter=all&keyword=JA5BUN');verify_notice($plain[0]===200&&count($plain[1]['data']['rows'])===1,'The plan list leaves out envelope members');

// approval with the envelope: members follow; nothing of theirs goes to Wavelog before mailing
$r=$act($leadId,['action'=>'approve','bundle'=>['cards'=>'one','qsos'=>[402,403]]]);verify_notice($r[0]===200,'Approved with its envelope: '.$r[2]);
$m402=$planOf(402);verify_notice($m402['approval']==='approved'&&(int)$m402['scheduled']===1&&$m402['sync_status']==='none','Members follow the approval, not queued for Wavelog');
$logState=fn(array $ids)=>$pdo->query("SELECT COL_PRIMARY_KEY,COL_QSL_SENT FROM $wl.TABLE_HRD_CONTACTS_V01 WHERE COL_PRIMARY_KEY IN (".implode(',',$ids).') ORDER BY COL_PRIMARY_KEY')->fetchAll(PDO::FETCH_KEY_PAIR);
verify_notice($logState([401,402,403])==[401=>'R',402=>'N',403=>'N'],'Only the request itself is queued in Wavelog: '.json_encode($logState([401,402,403])));
$rev=fn(int $id)=>(int)$pdo->query('SELECT revision FROM qsl_reply_plans WHERE id='.$id)->fetchColumn();
$prepare=fn()=>notice_http('shipments.php',['action'=>'prepare','plans'=>[['id'=>$leadId,'revision'=>$rev($leadId)]]],'POST');
$p=$prepare();verify_notice($p[0]===200&&count($p[1]['data'])===1&&$p[1]['data'][0]['bundle']['labels']===[],'One card for the whole envelope: '.$p[2]);
verify_notice((int)$pdo->query('SELECT COUNT(*) FROM qsl_reply_cards WHERE plan_id IN ('.(int)$m402['id'].','.(int)$m403['id'].')')->fetchColumn()===0,'Members get no card of their own');
// a card each: cards for the members, addressed like the request, listed with its row
verify_notice($envelope($leadId,'each',[402,403])[0]===200,'Switched to a card each');
$p=$prepare();$labels=$p[1]['data'][0]['bundle']['labels']??[];
verify_notice($p[0]===200&&count($labels)===2&&$labels[0]['address']==="Bundle street 5"&&$labels[0]['status']==='pending'&&$labels[0]['record_no']!=='','A card each, addressed like the request');
verify_notice(!$pdo->query('SELECT COUNT(*) FROM qsl_card_notifications WHERE card_id IN ('.implode(',',array_map('intval',array_column($labels,'id'))).')')->fetchColumn(),'Member cards get no notice of their own');
verify_notice($envelope($leadId,'one',[402,403])[0]===422,'Members with cards cannot share one card');
$rows=array_values(array_filter(notice_http('shipments.php')[1]['data']['cards'],fn($r)=>$r['call_sign']==='JA5BUN'));
verify_notice(count($rows)===1&&array_column($rows[0]['bundle']['qsos'],'record_no')===array_column($labels,'record_no'),'Member cards are not rows of their own');
$homeMatches('envelope with a card each');
$edited=notice_http('shipments.php',['action'=>'edit','id'=>$leadId,'revision'=>$rev($leadId),'recipient_name'=>'Taro','address'=>'New bundle street 9','email'=>'bundle@example.test','planned_date'=>''],'POST');
verify_notice($edited[0]===200&&$pdo->query('SELECT address FROM qsl_cards WHERE id='.(int)$labels[1]['id'])->fetchColumn()==="Taro\nNew bundle street 9",'Editing the address moves the member cards too');

// mailing: every QSO of the envelope is mailed and written to Wavelog
$r=$act($leadId,['action'=>'ship','sent_date'=>'2026-02-10']);verify_notice($r[0]===200,'Envelope shipped: '.$r[2]);
$m403=$planOf(403);verify_notice((int)$m403['replied']===1&&$m403['dispatched_date']==='2026-02-10','Members mailed with the request');
verify_notice($pdo->query('SELECT GROUP_CONCAT(CONCAT(status,"/",sent_date)) FROM qsl_cards WHERE id IN ('.implode(',',array_map('intval',array_column($labels,'id'))).')')->fetchColumn()==='sent/2026-02-10,sent/2026-02-10','Member cards mailed on the same date');
for($i=0;$i<30&&$logState([401,402,403])!=[401=>'Y',402=>'Y',403=>'Y'];$i++)usleep(100000);
verify_notice($logState([401,402,403])==[401=>'Y',402=>'Y',403=>'Y'],'Mailing marks every QSO of the envelope sent in Wavelog: '.json_encode($logState([401,402,403])));
verify_notice($envelope($leadId,'each',[])[0]===409,'A mailed envelope cannot change');
$homeMatches('envelope mailed');

// restore and delete: another request joins the envelope, the envelope is declined, restored, declined, deleted
$del=$planOf(410);$delId=(int)$del['id'];
verify_notice($envelope($delId,'one',[411])[0]===200&&(int)$planOf(411)['bundle_of']===$delId&&$planOf(411)['origin']==='request','Another request joins the envelope and stays a request');
verify_notice($act($delId,['action'=>'restore'])[0]===409&&$act($delId,['action'=>'delete'])[0]===409,'Only declined requests can be restored or deleted');
verify_notice($act($delId,['action'=>'decline'])[0]===200&&$planOf(411)['approval']==='declined','Declining declines the envelope');
$d=notice_http('shipments.php?details='.$delId)[1]['data'];verify_notice($d['can_delete']===true&&$d['message']==='Please QSL','Declined request may be deleted');
verify_notice($act($delId,['action'=>'restore'])[0]===200&&$planOf(410)['approval']==='pending'&&$planOf(411)['approval']==='pending','Restore returns the envelope to review');
verify_notice($act($delId,['action'=>'decline'])[0]===200,'Declined again');
$pdo->exec("UPDATE $wl.oqrs SET status=2 WHERE id=$deleteRequest");
verify_notice($act($delId,['action'=>'delete'])[0]===422&&$planOf(410),'A request completed in Wavelog is not deleted');
$pdo->exec("UPDATE $wl.oqrs SET status=0 WHERE id=$deleteRequest");
$r=$act($delId,['action'=>'delete']);verify_notice($r[0]===200&&$r[1]['data']['wavelog_requests']===1,'Declined request deleted: '.$r[2]);
verify_notice(!$planOf(410)&&!(int)$pdo->query("SELECT COUNT(*) FROM $wl.oqrs WHERE id=$deleteRequest")->fetchColumn(),'Deleted here and in Wavelog');
$k=$planOf(411);verify_notice($k&&$k['bundle_of']===null&&$k['approval']==='declined'&&(int)$pdo->query("SELECT COUNT(*) FROM $wl.oqrs WHERE id=$keepRequest")->fetchColumn()===1,'The joined request stands alone again, its Wavelog request kept');
$syncNow();verify_notice(!$planOf(410),'A deleted request is not imported again');
$homeMatches('after delete');

// one card lists one station call sign; a QSO added only for the envelope is dropped when unticked
$station=$planOf(420);$stationId=(int)$station['id'];
file_put_contents($root.'/backend/oqrs.config.php','<?php return '.var_export(['enabled'=>true,'station_ids'=>[1,3],'database_config'=>$root.'/backend/wavelog-db.config.php'],true).';');
$pdo->exec("INSERT INTO $wl.station_profile VALUES (3,'BA1TEST/P',1)");
try{
    $d=notice_http('shipments.php?details='.$stationId)[1]['data'];$other=array_column($d['related'],null,'qso_id')[421]??null;
    verify_notice($other&&$other['station_callsign']==='BA1TEST/P'&&$other['block']==='','Related QSOs of another authorised station listed with its call sign');
    verify_notice($envelope($stationId,'one',[421])[0]===422,'One card cannot list another station call sign');
    verify_notice($envelope($stationId,'each',[421])[0]===200&&$planOf(421)['origin']==='extra','A card each may mix stations');
    verify_notice($envelope($stationId,'each',[])[0]===200&&!$planOf(421),'An unticked added QSO is dropped');
}finally{
    file_put_contents($root.'/backend/oqrs.config.php','<?php return '.var_export(['enabled'=>true,'station_ids'=>[1],'database_config'=>$root.'/backend/wavelog-db.config.php'],true).';');
}
$acts=$pdo->query("SELECT action,details FROM qsl_business_audit WHERE action IN ('plan_bundle','plan_restore','plan_delete')")->fetchAll();
verify_notice(count(array_unique(array_column($acts,'action')))===3&&!str_contains(implode("\n",array_column($acts,'details')),'street'),'Envelope, restore and delete audited without addresses');
