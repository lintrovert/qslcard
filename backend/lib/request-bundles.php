<?php
declare(strict_types=1);
require_once __DIR__.'/shipment-requests.php';

// QSL request details (卡片寄送 → 详情) and one-envelope bundles.
// A bundle is the request opened (its lead) plus other QSOs of the same call sign mailed in the same envelope. Its
// members are reply plans with bundle_of = the lead's id: the call sign's other requests or receipts (joined), or a plan
// made for a log QSO nobody asked about (origin 'extra'). Members follow the lead (review state, shipping) and are
// written to Wavelog only once the envelope is confirmed mailed, so adding or removing them before then never touches
// Wavelog. bundle_cards on the lead: 'one' = one card lists every QSO (members get no card of their own), 'each' = a
// card per QSO, all printed with the lead and mailed in its envelope (the address is printed once).

const REQUEST_BUNDLE_LIMIT=50;

/** The plan behind a details action, after the same source / station / permission checks as the shipping list. */
function request_plan_for(PDO $pdo,int $id,bool $lock=false): array {
    $permissions=shipment_request_permissions();
    if(!$permissions['cards']||!$permissions['wavelog']||empty($GLOBALS['integration_ready']))throw new InvalidArgumentException('未开放申请详情。');
    $s=$pdo->prepare('SELECT * FROM qsl_reply_plans WHERE id=?'.($lock?' FOR UPDATE':''));$s->execute([$id]);$plan=$s->fetch();
    if(!$plan)throw new ReplyPlanConflict('申请已删除，请刷新。');
    $bridge=oqrs_config();
    if($plan['source']!==wavelog_source()||$plan['remote_source']!==receipt_source($bridge)||!in_array((int)$plan['station_id'],array_map('intval',$bridge['station_ids']??[]),true))throw new InvalidArgumentException('申请不属于当前授权来源。');
    if(!in_array($plan['origin'],['receipt','extra'],true)&&!$permissions['requests'])throw new InvalidArgumentException('没有申请审核权限。');
    return $plan;
}
function request_bundle_members(PDO $pdo,int $leadId,bool $lock=false): array {
    $s=$pdo->prepare('SELECT * FROM qsl_reply_plans WHERE bundle_of=? ORDER BY qso_time,id'.($lock?' FOR UPDATE':''));$s->execute([$leadId]);return $s->fetchAll();
}

/** Members take the lead's review and shipping state; once the envelope is mailed they are queued for Wavelog. */
function request_bundle_follow(PDO $pdo,int $leadId): void {
    $s=$pdo->prepare('SELECT approval,scheduled,replied,dispatched_date FROM qsl_reply_plans WHERE id=?');$s->execute([$leadId]);$lead=$s->fetch();if(!$lead)return;
    $replied=$lead['replied']?1:0;
    $pdo->prepare("UPDATE qsl_reply_plans SET approval=?,scheduled=?,replied=?,dispatched_date=?,sync_status=?,sync_error='',notice_status=IF(notice_status='pending','none',notice_status),revision=revision+1 WHERE bundle_of=?")
        ->execute([$lead['approval'],(int)$lead['scheduled'],$replied,$lead['dispatched_date'],$replied?'pending':'none',$leadId]);
    if($replied)$pdo->prepare("UPDATE qsl_cards c JOIN qsl_reply_cards r ON r.card_id=c.id JOIN qsl_reply_plans p ON p.id=r.plan_id SET c.status=IF(c.status='received','received','sent'),c.sent_date=COALESCE(?,c.sent_date) WHERE p.bundle_of=?")->execute([$lead['dispatched_date'],$leadId]);
}
/** A joined plan leaving its envelope stands alone again (receipts and eQSL replies need no review). */
function request_bundle_release(PDO $pdo,array $member): void {
    $approval=in_array($member['origin'],['receipt','eqsl'],true)?'approved':$member['approval'];
    $sync=$approval==='approved'&&$member['scheduled']?'pending':'none';
    $pdo->prepare("UPDATE qsl_reply_plans SET bundle_of=NULL,approval=?,sync_status=?,sync_error='',revision=revision+1 WHERE id=?")->execute([$approval,$sync,$member['id']]);
}

/** The call sign's QSOs in the authorised stations, newest first (or only the given QSOs), and station call signs by id. */
function request_wavelog_qsos(array $bridge,?string $call,array $ids): array {
    $stations=array_values(array_filter(array_map('intval',$bridge['station_ids']??[]),fn($id)=>$id>0));if(!$stations)throw new InvalidArgumentException('尚未配置可操作台站白名单。');
    $ids=array_values(array_unique(array_filter(array_map('intval',$ids),fn($id)=>$id>0)));
    if($call===null&&!$ids)return [[],[]];
    $remote=oqrs_db($bridge);$table=reply_table($bridge);$marks=fn(array $list)=>implode(',',array_fill(0,count($list),'?'));
    $where=implode(' OR ',array_merge($call!==null?['COL_CALL=?']:[],$ids?['COL_PRIMARY_KEY IN ('.$marks($ids).')']:[]));
    $s=$remote->prepare("SELECT COL_PRIMARY_KEY,COL_CALL,COL_TIME_ON,COL_BAND,COL_MODE,COL_SUBMODE,COL_FREQ,COL_FREQ_RX,COL_RST_SENT,COL_RST_RCVD,COL_GRIDSQUARE,COL_QSL_SENT,COL_QSLSDATE,COL_QSL_RCVD,COL_QSLRDATE,station_id FROM $table WHERE ($where) AND station_id IN (".$marks($stations).') ORDER BY COL_TIME_ON DESC,COL_PRIMARY_KEY DESC LIMIT 300');
    $s->execute(array_merge($call!==null?[$call]:[],$ids,$stations));$rows=$s->fetchAll();
    $names=[];
    try{$n=$remote->prepare('SELECT station_id,station_callsign FROM station_profile WHERE station_id IN ('.$marks($stations).')');$n->execute($stations);foreach($n->fetchAll() as $row)$names[(int)$row['station_id']]=(string)$row['station_callsign'];}
    catch(PDOException $e){/* station names are only shown; a missing grant leaves them blank */}
    return [$rows,$names];
}
function request_qso_view(array $q,array $names): array {
    $mhz=fn(int $hz)=>$hz>0?rtrim(rtrim(sprintf('%.6f',$hz/1e6),'0'),'.'):'';$tx=(int)($q['COL_FREQ']??0);$rx=(int)($q['COL_FREQ_RX']??0);
    $day=fn($value)=>$value?substr((string)$value,0,10):'';
    return ['qso_id'=>(int)$q['COL_PRIMARY_KEY'],'call_sign'=>(string)$q['COL_CALL'],'time'=>(string)$q['COL_TIME_ON'],'band'=>(string)$q['COL_BAND'],'mode'=>(string)$q['COL_MODE'],'submode'=>(string)($q['COL_SUBMODE']??''),
        'freq'=>$mhz($tx),'freq_rx'=>$rx&&$rx!==$tx?$mhz($rx):'','rst_sent'=>(string)($q['COL_RST_SENT']??''),'rst_rcvd'=>(string)($q['COL_RST_RCVD']??''),'grid'=>(string)($q['COL_GRIDSQUARE']??''),
        'station_id'=>(int)$q['station_id'],'station_callsign'=>$names[(int)$q['station_id']]??'',
        'qsl_sent'=>(string)($q['COL_QSL_SENT']??''),'qsl_sent_date'=>$day($q['COL_QSLSDATE']??null),'qsl_rcvd'=>(string)($q['COL_QSL_RCVD']??''),'qsl_rcvd_date'=>$day($q['COL_QSLRDATE']??null),'from_log'=>true];
}
/** What this site itself knows of a QSO (Wavelog could not be read). */
function request_plan_qso_view(array $plan,array $names=[]): array {
    return ['qso_id'=>(int)$plan['qso_id'],'call_sign'=>(string)$plan['call_sign'],'time'=>(string)$plan['qso_time'],'band'=>(string)$plan['band'],'mode'=>(string)$plan['mode'],'submode'=>'','freq'=>'','freq_rx'=>'','rst_sent'=>'','rst_rcvd'=>'','grid'=>'',
        'station_id'=>(int)$plan['station_id'],'station_callsign'=>$names[(int)$plan['station_id']]??'','qsl_sent'=>'','qsl_sent_date'=>'','qsl_rcvd'=>'','qsl_rcvd_date'=>'','from_log'=>false];
}
/** The visitor's own words from a request note, without the language tag, the postal address block or the reply-plan tag;
 *  for Eyeball requests also how they mailed their card (the note's first line). */
function request_message(array $plan): array {
    $note=str_replace("\r\n","\n",(string)$plan['notes']);$mailed='';
    if($plan['origin']==='eyeball'){[$first,$rest]=array_pad(explode("\n",$note,2),2,'');if(str_starts_with($first,'Eyeball：')){$mailed=substr($first,strlen('Eyeball：'));$note=$rest;}}
    $note=(string)preg_replace('/^\[QSL-(?:NOTIFY-LANG:[a-z]{2}|REPLY-PLAN)\]\n?/','',$note);
    $note=(string)preg_replace('/^Postal address:\n.*?(?:\n\n|$)/s','',$note);
    return ['message'=>trim($note),'mailed'=>$mailed];
}
/** Cards of the given QSOs (the plan's own record, or one made by hand for the QSO): qso_id => card. */
function request_qso_cards(PDO $pdo,string $source,array $ids): array {
    if(!$ids)return [];$marks=implode(',',array_fill(0,count($ids),'?'));
    $s=$pdo->prepare("SELECT x.qso_id,c.id,c.record_no,c.status FROM (SELECT l.qso_id,l.card_id FROM qsl_wavelog_links l WHERE l.source=? AND l.qso_id IN ($marks) UNION SELECT p.qso_id,r.card_id FROM qsl_reply_cards r JOIN qsl_reply_plans p ON p.id=r.plan_id WHERE p.source=? AND p.qso_id IN ($marks)) x JOIN qsl_cards c ON c.id=x.card_id");
    $s->execute(array_merge([$source],$ids,[$source],$ids));$cards=[];
    foreach($s->fetchAll() as $row)$cards[(int)$row['qso_id']]=['id'=>(int)$row['id'],'record_no'=>(string)$row['record_no'],'status'=>(string)$row['status']];
    return $cards;
}
/** Why a QSO of the call sign cannot go in this request's envelope ('' = it can). */
function request_bundle_block(array $lead,array $qso,?array $other,?array $card,array $permissions): string {
    if($other&&(int)$other['bundle_of']===(int)$lead['id'])return '';
    if(strcasecmp($qso['call_sign'],$lead['call_sign'])!==0)return 'call';
    if(($qso['qsl_sent']??'')==='Y'||($other&&$other['replied'])||($card&&in_array($card['status'],['sent','received'],true)))return 'sent';
    if($other&&$other['bundle_of'])return 'bundled';
    if($other&&(int)($other['members']??0)>0)return 'lead';
    if($other&&!in_array($other['origin'],['receipt','extra'],true)&&!$permissions['requests'])return 'forbidden';
    return '';
}

/** Everything the details window shows for one request (members are opened through their lead). */
function request_details(PDO $pdo,int $id): array {
    $plan=request_plan_for($pdo,$id);
    if($plan['bundle_of'])throw new ReplyPlanConflict('该 QSO 已并入另一申请一并寄出，请打开那条申请。');
    $permissions=shipment_request_permissions();$bridge=oqrs_config();$source=$plan['source'];
    $members=request_bundle_members($pdo,(int)$plan['id']);$memberQsos=array_map('intval',array_column($members,'qso_id'));
    $qsos=[];$names=[];$error='';
    try{[$rows,$names]=request_wavelog_qsos($bridge,(string)$plan['call_sign'],array_merge([(int)$plan['qso_id']],$memberQsos));foreach($rows as $row)$qsos[(int)$row['COL_PRIMARY_KEY']]=request_qso_view($row,$names);}
    catch(Throwable $e){$error=$e instanceof InvalidArgumentException?$e->getMessage():receipt_db_problem($e,'QSO 表')['message'];}
    foreach($members as $member)if(!isset($qsos[(int)$member['qso_id']]))$qsos[(int)$member['qso_id']]=request_plan_qso_view($member,$names);
    $ids=array_keys($qsos);$plans=[];
    if($ids){
        $s=$pdo->prepare('SELECT p.id,p.qso_id,p.origin,p.approval,p.replied,p.bundle_of,p.sync_status,p.sync_error,(SELECT COUNT(*) FROM qsl_reply_plans m WHERE m.bundle_of=p.id) AS members FROM qsl_reply_plans p WHERE p.source=? AND p.qso_id IN ('.implode(',',array_fill(0,count($ids),'?')).')');
        $s->execute(array_merge([$source],$ids));foreach($s->fetchAll() as $row)$plans[(int)$row['qso_id']]=$row;
    }
    $cards=request_qso_cards($pdo,$source,$ids);$related=[];
    foreach($qsos as $qsoId=>$qso){
        if($plan['qso_id']&&$qsoId===(int)$plan['qso_id'])continue;
        $other=$plans[$qsoId]??null;$card=$cards[$qsoId]??null;$member=$other&&(int)$other['bundle_of']===(int)$plan['id'];
        $related[]=$qso+['plan'=>$other?['id'=>(int)$other['id'],'origin'=>$other['origin'],'approval'=>$other['approval'],'replied'=>(bool)$other['replied'],'sync_status'=>$other['sync_status'],'sync_error'=>$member?$other['sync_error']:'']:null,
            'card'=>$card,'member'=>$member,'block'=>request_bundle_block($plan,$qso,$other,$card,$permissions)];
    }
    $s=$pdo->prepare('SELECT request_id,native_status FROM qsl_reply_requests WHERE plan_id=? ORDER BY request_id');$s->execute([$plan['id']]);
    $requests=array_map(fn($row)=>['id'=>(int)$row['request_id'],'status'=>(int)$row['native_status']],$s->fetchAll());
    $cardId=shipment_plan_card($pdo,$plan);$card=null;
    if($cardId){$s=$pdo->prepare('SELECT id,record_no,status,sent_date,received_date,visitor_message FROM qsl_cards WHERE id=?');$s->execute([$cardId]);$card=$s->fetch()?:null;if($card)$card['id']=(int)$card['id'];}
    $message=request_message($plan);$review=in_array($plan['origin'],['request','both','eyeball'],true);
    return ['plan'=>reply_public($plan),'qso'=>$plan['qso_id']?($qsos[(int)$plan['qso_id']]??request_plan_qso_view($plan,$names)):null,'station_callsign'=>$names[(int)$plan['station_id']]??'',
        'message'=>$message['message'],'mailed'=>$message['mailed'],'card'=>$card,'requests'=>$requests,'related'=>$related,'bundle_cards'=>$plan['bundle_cards']==='each'||!$plan['qso_id']?'each':'one',
        'wavelog_error'=>$error,'can_review'=>$review&&$permissions['requests']&&!$plan['replied'],'can_delete'=>in_array($plan['origin'],['request','eyeball'],true)&&$plan['approval']==='declined'&&!$plan['replied']&&$permissions['requests']];
}

/** Saves which of the call sign's QSOs go in this request's envelope ($input: cards 'one'|'each', qsos: QSO ids).
 *  Runs inside the caller's transaction with the lead locked; returns how many QSOs were added and removed. */
function request_bundle_save(PDO $pdo,array $lead,$input): array {
    if(!is_array($input)||!in_array($input['cards']??null,['one','each'],true)||!is_array($input['qsos']??null)||!array_is_list($input['qsos'])||count($input['qsos'])>REQUEST_BUNDLE_LIMIT)throw new InvalidArgumentException('一并发卡的选择无效。');
    $ids=[];foreach($input['qsos'] as $qsoId){if(!is_int($qsoId)||$qsoId<1)throw new InvalidArgumentException('一并发卡的选择无效。');$ids[$qsoId]=$qsoId;}$ids=array_values($ids);
    if($lead['bundle_of'])throw new ReplyPlanConflict('该 QSO 已并入另一申请一并寄出，请打开那条申请。');
    if($lead['replied'])throw new ReplyPlanConflict('已寄出的申请不能再修改一并发卡。');
    $cards=$input['cards'];if(!$lead['qso_id'])$cards='each';
    if($lead['qso_id']&&in_array((int)$lead['qso_id'],$ids,true))throw new InvalidArgumentException('申请本身的 QSO 不用再勾选。');
    $permissions=shipment_request_permissions();$bridge=oqrs_config();$source=$lead['source'];
    $current=[];foreach(request_bundle_members($pdo,(int)$lead['id'],true) as $member)$current[(int)$member['qso_id']]=$member;
    [$rows,$names]=request_wavelog_qsos($bridge,null,$ids);$qsos=[];foreach($rows as $row)$qsos[(int)$row['COL_PRIMARY_KEY']]=$row;
    $leadStation=strtoupper(trim($names[(int)$lead['station_id']]??''));
    $added=0;$removed=0;
    foreach($ids as $qsoId){
        $q=$qsos[$qsoId]??null;if(!$q)throw new InvalidArgumentException('所选 QSO 不存在或不属于可操作台站，请刷新后重新勾选。');
        if(strcasecmp((string)$q['COL_CALL'],(string)$lead['call_sign'])!==0)throw new InvalidArgumentException('只能勾选同一呼号的 QSO。');
        $s=$pdo->prepare('SELECT p.*,(SELECT COUNT(*) FROM qsl_reply_plans m WHERE m.bundle_of=p.id) AS members FROM qsl_reply_plans p WHERE p.source=? AND p.qso_id=? FOR UPDATE');$s->execute([$source,$qsoId]);$other=$s->fetch()?:null;
        $card=request_qso_cards($pdo,$source,[$qsoId])[$qsoId]??null;
        if($cards==='one'){
            if($card)throw new InvalidArgumentException('已有卡片记录的 QSO 只能每个 QSO 一张卡；请改选“每个 QSO 一张卡”或取消勾选。');
            $station=strtoupper(trim($names[(int)$q['station_id']]??''));
            if((int)$q['station_id']!==(int)$lead['station_id']&&($station===''||$station!==$leadStation))throw new InvalidArgumentException('一张卡只能列出同一电台呼号的 QSO；其他电台的 QSO 请改选“每个 QSO 一张卡”。');
        }
        if(isset($current[$qsoId]))continue;
        $block=request_bundle_block($lead,['call_sign'=>(string)$q['COL_CALL'],'qsl_sent'=>(string)$q['COL_QSL_SENT']],$other,$card,$permissions);
        if($block==='sent')throw new InvalidArgumentException('所选 QSO 中有已寄出卡片的，不能再一并发卡；请刷新后重新勾选。');
        if($block==='bundled')throw new InvalidArgumentException('所选 QSO 已并入另一申请一并寄出。');
        if($block==='lead')throw new InvalidArgumentException('所选 QSO 自己的申请已带有一并发卡的 QSO，请先在那条申请中取消。');
        if($block!=='')throw new InvalidArgumentException('没有申请审核权限。');
        if($other){
            $pdo->prepare("UPDATE qsl_reply_plans SET bundle_of=?,approval=?,scheduled=?,replied=0,sync_status='none',sync_error='',notice_status=IF(notice_status='pending','none',notice_status),revision=revision+1 WHERE id=?")
                ->execute([$lead['id'],$lead['approval'],(int)$lead['scheduled'],$other['id']]);
        }else{
            $pdo->prepare("INSERT INTO qsl_reply_plans(source,remote_source,qso_id,call_sign,qso_time,station_id,origin,approval,band,mode,qsl_route,received,replied,scheduled,recipient_name,address,email,notes,address_source,notice_language,notice_body,sync_status,bundle_of) VALUES(?,?,?,?,?,?,'extra',?,?,?,'D',?,0,?,?,?,'','',?,?,'','none',?)")
                ->execute([$source,$lead['remote_source'],$qsoId,(string)$q['COL_CALL'],(string)$q['COL_TIME_ON'],(int)$q['station_id'],$lead['approval'],(string)$q['COL_BAND'],(string)$q['COL_MODE'],(int)in_array($q['COL_QSL_RCVD'],['Y','V'],true),(int)$lead['scheduled'],$lead['recipient_name'],$lead['address'],$lead['address_source'],$lead['notice_language'],$lead['id']]);
        }
        $added++;
    }
    foreach($current as $qsoId=>$member){
        if(in_array($qsoId,$ids,true))continue;
        // a QSO added only for this envelope is dropped (a card already made for it stays, as an ordinary record)
        if($member['origin']==='extra')$pdo->prepare('DELETE FROM qsl_reply_plans WHERE id=?')->execute([$member['id']]);else request_bundle_release($pdo,$member);
        $removed++;
    }
    if($cards!==($lead['bundle_cards']?:'one')||$added||$removed)$pdo->prepare('UPDATE qsl_reply_plans SET bundle_cards=?,revision=revision+1 WHERE id=?')->execute([$cards,$lead['id']]);
    return ['added'=>$added,'removed'=>$removed,'cards'=>$cards,'count'=>count($ids)];
}

/** Restores a declined request to review (反拒绝), with its envelope. */
function request_restore(PDO $pdo,array $lead): void {
    if($lead['approval']!=='declined'||$lead['replied']||!in_array($lead['origin'],['request','both','eyeball'],true))throw new ReplyPlanConflict('只有未同意的申请可以恢复待审核。');
    $pdo->prepare("UPDATE qsl_reply_plans SET approval='pending',scheduled=0,replied=0,sync_status='none',sync_error='',revision=revision+1 WHERE id=?")->execute([$lead['id']]);
    request_bundle_follow($pdo,(int)$lead['id']);
}

/** Deletes a declined request here and its request in Wavelog's OQRS (nothing is deleted when Wavelog refuses).
 *  The other QSOs of its envelope: those added only for it are dropped, joined requests stand alone again.
 *  A card record already made for it stays, as an ordinary record. Runs inside the caller's transaction. */
function request_delete(PDO $pdo,array $lead): array {
    if($lead['approval']!=='declined'||$lead['replied']||!in_array($lead['origin'],['request','eyeball'],true))throw new ReplyPlanConflict('只有未同意的申请可以删除。');
    $s=$pdo->prepare('SELECT request_id FROM qsl_reply_requests WHERE plan_id=? AND remote_source=? ORDER BY request_id');$s->execute([$lead['id'],$lead['remote_source']]);$requests=array_map('intval',$s->fetchAll(PDO::FETCH_COLUMN));
    $deleted=0;
    if($requests){
        $bridge=oqrs_config();$stations=array_map('intval',$bridge['station_ids']??[]);$remote=null;
        try{
            $remote=oqrs_db($bridge);$remote->beginTransaction();
            foreach($requests as $requestId){
                $find=$remote->prepare('SELECT id,requestcallsign,station_id,status FROM oqrs WHERE id=? FOR UPDATE');$find->execute([$requestId]);$row=$find->fetch();
                if(!$row)continue;   // already gone in Wavelog
                if(strcasecmp((string)$row['requestcallsign'],(string)$lead['call_sign'])!==0||!in_array((int)$row['station_id'],$stations,true))throw new InvalidArgumentException('Wavelog 中的申请已改变归属，未删除；请先在 Wavelog 核对。');
                if((int)$row['status']===2)throw new InvalidArgumentException('Wavelog 中该申请已标记完成，未删除；请先在 Wavelog 核对。');
                $remote->prepare('DELETE FROM oqrs WHERE id=? AND station_id=?')->execute([$requestId,$row['station_id']]);$deleted++;
            }
            $remote->commit();
        }catch(PDOException $e){
            if($remote&&$remote->inTransaction())$remote->rollBack();
            if(in_array((int)($e->errorInfo[1]??0),[1142,1044,1045],true))throw new InvalidArgumentException('Wavelog 数据库账号没有删除 OQRS 申请的权限（需要 oqrs 表的 DELETE 权限），申请未删除。');
            throw new InvalidArgumentException(receipt_db_problem($e,'oqrs')['message'].' 申请未删除。');
        }catch(Throwable $e){if($remote&&$remote->inTransaction())$remote->rollBack();throw $e;}
    }
    foreach(request_bundle_members($pdo,(int)$lead['id'],true) as $member){
        if($member['origin']==='extra')$pdo->prepare('DELETE FROM qsl_reply_plans WHERE id=?')->execute([$member['id']]);else request_bundle_release($pdo,$member);
    }
    $pdo->prepare('UPDATE qsl_eqsl_replies SET plan_id=NULL WHERE plan_id=?')->execute([$lead['id']]);
    $pdo->prepare("DELETE FROM qsl_mail_jobs WHERE target=? AND status='pending'")->execute(['plan:'.$lead['id']]);
    $pdo->prepare('DELETE FROM qsl_reply_plans WHERE id=?')->execute([$lead['id']]);
    return ['wavelog_requests'=>$deleted];
}
