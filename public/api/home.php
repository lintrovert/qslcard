<?php
declare(strict_types=1);
// Home page: shipping stages (counted exactly like the card shipping tabs), received cards, eQSL proofs waiting, the
// local copy of the log and the latest business actions. Only this site's own database is read, never Wavelog, in a
// few small queries, so the page opens at once; new QSL requests are fetched when the card shipping page opens.
require __DIR__.'/../../backend/lib/bootstrap.php';
require __DIR__.'/../../backend/lib/shipment-requests.php';
require_once __DIR__.'/../../backend/lib/business-audit.php';
require_once __DIR__.'/../../backend/lib/qso-log.php';
handle_cors();header('Cache-Control: no-store');require_admin();
if($_SERVER['REQUEST_METHOD']!=='GET')json_response(['error'=>'仅支持 GET。'],405);
try{
    $pdo=db();$permissions=shipment_request_permissions();
    $wavelog=!empty($GLOBALS['integration_ready'])&&$permissions['wavelog'];$bridge=$wavelog?oqrs_config():null;
    $stations=$wavelog?array_values(array_filter(array_map('intval',$bridge['station_ids']??[]),static fn($id)=>$id>0)):[];
    // the single-value numbers in one round trip (the site database may be far from this server)
    $parts=['(SELECT COUNT(*) FROM qsl_cards WHERE incoming_card_received=1) AS received_cards','(SELECT COUNT(*) FROM qsl_qso_receipts WHERE received=1) AS received_qsos'];$params=[];
    if($wavelog&&$permissions['requests'])$parts[]='(SELECT COUNT(*) FROM qsl_eqsl_proofs p JOIN qsl_eqsl_targets t ON t.proof_id=p.id WHERE t.approved_at IS NULL) AS eqsl_waiting';
    if($stations){
        $parts[]="(SELECT COUNT(*) FROM qsl_log_qsos WHERE source=? AND sync_state<>'remote_deleted' AND station_id IN (".implode(',',array_fill(0,count($stations),'?')).')) AS log_qsos';
        $parts[]='(SELECT finished_at FROM qsl_log_sync_runs WHERE scope=?) AS log_synced';
        $params=array_merge([receipt_source($bridge)],$stations,[qso_log_scope($bridge)]);
    }
    $s=$pdo->prepare('SELECT '.implode(',',$parts));$s->execute($params);$one=$s->fetch(PDO::FETCH_ASSOC);
    $labels=business_audit_actions();$recent=[];
    foreach($pdo->query('SELECT id,action,details,created_at FROM qsl_business_audit ORDER BY id DESC LIMIT 8')->fetchAll(PDO::FETCH_ASSOC) as $row){
        $details=json_decode($row['details'],true)?:[];
        $recent[]=['id'=>(string)$row['id'],'action'=>$row['action'],'label'=>$labels[$row['action']]??$row['action'],'call_sign'=>is_string($details['call_sign']??null)?$details['call_sign']:'',
            'count'=>is_int($details['count']??null)?$details['count']:null,'created_at'=>str_replace(' ','T',$row['created_at']).'Z'];
    }
    json_response(['data'=>[
        'shipments'=>$permissions['cards']?shipment_stage_counts($pdo):null,
        'received'=>['cards'=>(int)$one['received_cards'],'qsos'=>(int)$one['received_qsos']],
        'eqsl_waiting'=>isset($one['eqsl_waiting'])?(int)$one['eqsl_waiting']:null,
        'log'=>$stations?['qsos'=>(int)$one['log_qsos'],'synced_at'=>$one['log_synced']?str_replace(' ','T',$one['log_synced']).'Z':null]:null,
        'wavelog'=>$wavelog,'requests'=>$wavelog&&$permissions['requests'],
        'recent'=>$recent,
        // the banner greets the account by its station call sign (the user name when there is none)
        'user'=>['name'=>mb_substr(trim((string)(app_config()['app']['admin_username']??'')),0,64),'callsign'=>strtoupper(trim((string)(app_config()['wavelog']['callsign']??''))?:trim((string)($GLOBALS['platform_tenant']['callsign']??'')))],
    ]]);
}catch(Throwable $e){error_log('Home summary failed: '.get_class($e).': '.$e->getMessage());json_response(['error'=>'首页数据暂时无法读取。'],500);}
