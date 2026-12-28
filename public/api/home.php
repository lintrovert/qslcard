<?php
declare(strict_types=1);
// Home page: shipping stages (counted exactly like the card shipping tabs), received cards, eQSL proofs waiting, the
// size of the log and the latest business actions, in a few small queries so the page opens at once.
require __DIR__.'/../../backend/lib/bootstrap.php';
require __DIR__.'/../../backend/lib/shipment-requests.php';
require_once __DIR__.'/../../backend/lib/business-audit.php';
require_once __DIR__.'/../../backend/lib/logbook.php';
handle_cors();header('Cache-Control: no-store');require_admin();
if($_SERVER['REQUEST_METHOD']!=='GET')json_response(['error'=>'仅支持 GET。'],405);
try{
    $pdo=db();$permissions=shipment_request_permissions();
    $log=$permissions['log'];
    // the single-value numbers in one round trip (the site database may be far from this server)
    $parts=['(SELECT COUNT(*) FROM qsl_cards WHERE incoming_card_received=1 AND card_kind<>\'item\') AS received_cards','(SELECT COUNT(*) FROM qsl_qso_receipts WHERE received=1) AS received_qsos'];$params=[];
    if($log&&$permissions['requests'])$parts[]='(SELECT COUNT(*) FROM qsl_eqsl_proofs p JOIN qsl_eqsl_targets t ON t.proof_id=p.id WHERE t.approved_at IS NULL) AS eqsl_waiting';
    if($log){$parts[]='(SELECT COUNT(*) FROM qsl_log_qsos WHERE source=?) AS log_qsos';$parts[]='(SELECT MAX(time_on) FROM qsl_log_qsos WHERE source=?) AS log_latest';$params[]=qso_log_key($pdo);$params[]=qso_log_key($pdo);}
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
        'log'=>$log?['qsos'=>(int)$one['log_qsos'],'latest'=>$one['log_latest']]:null,
        'requests'=>$log&&$permissions['requests'],
        'recent'=>$recent,
        // the banner greets the account by its station call sign (the user name when there is none)
        'user'=>['name'=>mb_substr(trim((string)(app_config()['app']['admin_username']??'')),0,64),'callsign'=>strtoupper(trim((string)($GLOBALS['platform_tenant']['callsign']??''))?:station_callsign($pdo))],
    ]]);
}catch(Throwable $e){error_log('Home summary failed: '.get_class($e).': '.$e->getMessage());json_response(['error'=>'首页数据暂时无法读取。'],500);}
