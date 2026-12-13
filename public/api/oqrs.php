<?php
declare(strict_types=1);
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/oqrs.php';
require __DIR__ . '/../../backend/lib/request-mails.php';   // the owner hears of each new request (after the response)
require __DIR__ . '/../../backend/lib/site-features.php';   // 访客来卡申请 / eQSL 卡申请 can be switched off for the whole site
require __DIR__ . '/../../backend/lib/rate-limit.php';      // per-site totals on top of the per-address limit below
handle_cors();
header('Cache-Control: no-store');
$method = $_SERVER['REQUEST_METHOD'];
if (!in_array($method, ['GET', 'POST'], true)) { json_response(['error' => '不支持的请求方法。'], 405); }
try {
    $oqrsConfig = oqrs_config(); $siteFeatures = site_features();
    // the request page's station picker: every station accepting requests here (this site's own, then members')
    if (($_GET['action'] ?? '') === 'directory') {
        if ($method !== 'GET') json_response(['error' => '不支持的请求方法。'], 405);
        $own = [];
        if (!$siteFeatures['requests']) { header('Cache-Control: public, max-age=60'); json_response(['data' => ['stations' => []]]); }
        if (empty($GLOBALS['platform_tenant']) && !empty($oqrsConfig['enabled'])) {
            try { $own = array_column(oqrs_stations(oqrs_db($oqrsConfig), $oqrsConfig), 'station_callsign'); } catch (Throwable $e) { error_log('Request directory: own stations unavailable ' . get_class($e)); }
        }
        $list = function_exists('platform_request_directory') && empty($GLOBALS['platform_tenant']) ? platform_request_directory($own) : array_map(static fn($c) => ['callsign' => strtoupper((string) $c)], $own);
        header('Cache-Control: public, max-age=60');
        json_response(['data' => ['stations' => $list]]);
    }
    if (empty($oqrsConfig['enabled']) || !$siteFeatures['requests']) { json_response(['error' => '来卡申请暂未开放。'], 503); }
    $action=is_string($_GET['action']??null)?$_GET['action']:'';
    $matchOnly=$action==='match';
    // previews (time match, call-sign look-up, date pre-check) share the larger read allowance
    $preview=in_array($action,['match','lookup','verify'],true);
    oqrs_rate_limit(db(), ($preview?$action.':':'').($_SERVER['REMOTE_ADDR'] ?? ''), $preview?'GET':$method);
    if($preview)qsl_limit_site_total('request_previews_site',db(),'request_previews');
    // every POST that creates requests counts once against the site's hourly total (checked just before creating)
    $siteTotal=static fn()=>qsl_limit_site_total('requests_site',db(),'requests');
    $options=request_options(db());$raw=[];
    if(!$siteFeatures['eqsl'])$options['eqsl_enabled']=false;   // switched off for the whole site: no eQSL route, whatever the owner chose
    $input = null;
    // Look-up: the visitor's QSOs by call sign (station, band, mode; no date or time)
    if($action==='lookup'){
        if($method!=='GET')json_response(['error'=>'不支持的请求方法。'],405);
        $call=oqrs_callsign($_GET['callsign']??'');
        json_response(['data'=>['callsign'=>$call,'qsos'=>oqrs_lookup(oqrs_db($oqrsConfig),$oqrsConfig,$call)]]);
    }
    if ($method === 'POST') {
        if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') === 0) $raw=read_json();
        elseif(stripos($_SERVER['CONTENT_TYPE']??'','multipart/form-data')===0){$raw=json_decode($_POST['data']??'',true);if(!is_array($raw))throw new InvalidArgumentException('申请资料格式不正确。');}
        else json_response(['error'=>'请使用 JSON 或表单提交。'],415);
        // Date pre-check (once per visit, when the visitor reaches the address): only says which dates fit
        if($action==='verify'){
            $checked=oqrs_verify_dates(oqrs_db($oqrsConfig),$oqrsConfig,oqrs_callsign($raw['callsign']??''),is_array($raw['qsos']??null)?$raw['qsos']:[]);
            json_response(['data'=>['results'=>array_map(static fn($r)=>['ok'=>$r['ok']],$checked)]]);
        }
        // EYEBALL card (physical card without a QSO): stored here for review, never a Wavelog request
        if(($raw['kind']??'')==='eyeball'){
            $eyeball=oqrs_eyeball_input($raw,$options['eyeball_requires_card']);
            $siteTotal();
            oqrs_eyeball_submit(db(),oqrs_db($oqrsConfig),$oqrsConfig,$eyeball,$created);
            if($created)request_mail_owner_after_response(db(),['kind'=>'eyeball','callsign'=>$eyeball['callsign'],'route'=>'D','email'=>$eyeball['email'],'message'=>$eyeball['message'],'sent'=>$eyeball['sent']]);
            json_response(['data'=>['accepted'=>true]]);
        }
        if(!isset($raw['qsos'])){$input = oqrs_input($raw);
        if($input['qslroute']==='E'&&!$options['eqsl_enabled'])throw new InvalidArgumentException('本站未开启 eQSL 接收。');}
    }
    $remote = oqrs_db($oqrsConfig);
    if ($method === 'GET') { json_response(['data' => ['stations' => oqrs_stations($remote, $oqrsConfig),'bands'=>oqrs_band_options(),'couriers'=>oqrs_eyeball_couriers()]+$options]); }
    // Requests for QSOs picked from the look-up: every date checked against the log, then one request per QSO with the
    // logged time (shared route, address, e-mail and message). eQSL (with a proof image) is one QSO at a time.
    if(isset($raw['qsos'])){
        $call=oqrs_callsign($raw['callsign']??'');
        $checked=oqrs_verify_dates($remote,$oqrsConfig,$call,is_array($raw['qsos'])?$raw['qsos']:[]);
        $bad=[];foreach($checked as $i=>$r)if(!$r['ok'])$bad[]='#'.($i+1);
        if($bad)json_response(['error'=>'以下 QSO 的通联时间与日志不符，请核对：'.implode(', ',$bad),'failed'=>$bad],422);
        $inputs=[];
        foreach($checked as $r){
            $q=$r['qso'];$fields=$raw;unset($fields['frequency'],$fields['qsos'],$fields['timezone']);
            $inputs[]=oqrs_input(['callsign'=>$call,'date'=>substr($q['time'],0,10),'time'=>substr($q['time'],11,5),'band'=>$q['band'],'mode'=>$q['mode'],'station_id'=>(string)$q['station_id']]+$fields)+['qso_id'=>$q['id'],'utc'=>substr($q['time'],0,16).':00'];
        }
        if($inputs[0]['qslroute']==='E'){
            if(!$options['eqsl_enabled'])throw new InvalidArgumentException('本站未开启 eQSL 接收。');
            if(count($inputs)>1)throw new InvalidArgumentException('一次只能为一条 QSO 申请 eQSL卡。');
            $input=$inputs[0];$input['input_timezone']='UTC';$match=['utc'=>$input['utc'],'qso_id'=>$input['qso_id']];
        }else{
            $siteTotal();$new=[];foreach($inputs as $one){$one['input_timezone']='UTC';oqrs_submit($remote,$oqrsConfig,$one,$created);if($created)$new[]=['time'=>$one['utc'],'band'=>$one['band'],'mode'=>$one['mode']];}
            if($new)request_mail_owner_after_response(db(),['kind'=>'qso','callsign'=>$call,'route'=>$inputs[0]['qslroute'],'email'=>$inputs[0]['email'],'message'=>$inputs[0]['message'],'qsos'=>$new]);
            json_response(['data'=>['accepted'=>true,'count'=>count($inputs)]]);
        }
    }
    if(isset($raw['qsos'])){ /* checked above (eQSL continues below with $match) */ }
    elseif(isset($input['frequency'])||$matchOnly||array_key_exists('timezone',$raw)||$input['qslroute']==='E'){
        if(isset($raw['timezone'])&&!is_string($raw['timezone']))throw new InvalidArgumentException('时区格式不正确。');
        $match=oqrs_match($remote,$oqrsConfig,$input,$raw['timezone']??'auto');
        // Public preview: never expose log internals (QSO id or exact logged time).
        if($matchOnly)json_response(['data'=>['matched'=>$match['matched'],'timezone'=>$match['timezone'],'utc'=>$match['utc'],'band'=>$match['band']]]);
        if($match['timezone']==='UTC+8'&&($raw['confirmed_utc']??'')!==$match['utc'])throw new InvalidArgumentException('请先确认 UTC+8 换算后的通联时间。');
        $input['input_timezone']=$match['timezone'];$input['date']=substr($match['utc'],0,10);$input['time']=substr($match['utc'],11,5);
        if(strtotime($match['utc'].' UTC')>time()+600)throw new InvalidArgumentException('通联时间不能晚于当前时间。');
    }elseif(strtotime($input['date'].' '.$input['time'].' UTC')>time()+600)throw new InvalidArgumentException('通联时间不能晚于当前时间。');
    if($input['qslroute']==='E'){
        if($input['email']==='')throw new InvalidArgumentException('eQSL 申请需填写联系邮箱。');
        $file=$_FILES['proof']??null;
        if(!$file||$file['error']!==UPLOAD_ERR_OK||$file['size']>8*1024*1024||!is_uploaded_file($file['tmp_name']))throw new InvalidArgumentException('请上传不超过 8MB 的eQSL卡或发卡截图。');
        require_once __DIR__.'/../../backend/lib/received.php';$image=normalize_qsl_image($file['tmp_name']);
        $siteTotal();
        $local=db();require_once __DIR__.'/../../backend/lib/storage-quota.php';storage_quota_assert($local,strlen($image['data']),true);qsl_upload_quota($local,strlen($image['data']));$connection=$oqrsConfig['database']??(require $oqrsConfig['database_config']);$source=hash('sha256',json_encode([$connection['host'],$connection['port'],$connection['database']]));
        $key=hash('sha256',json_encode([$source,$input['station_id'],$input['callsign'],$match['utc'],$input['band'],$input['mode']]));
        $id=bin2hex(random_bytes(16));
        $local->beginTransaction();
        $stmt=$local->prepare('INSERT IGNORE INTO qsl_eqsl_proofs (id,request_key,callsign,station_id,qso_utc,frequency,email,message,image_data,created_at) VALUES (?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())');
        $stmt->execute([$id,$key,$input['callsign'],$input['station_id'],$match['utc'],$input['frequency']??'',$input['email'],$input['message'],$image['data']]);
        if($stmt->rowCount()===1){
            $local->prepare('INSERT INTO qsl_eqsl_targets (proof_id,qso_id,source,band,mode) VALUES (?,?,?,?,?)')->execute([$id,$match['qso_id'],$source,$input['band'],$input['mode']]);
            $local->prepare('INSERT INTO qsl_eqsl_replies (proof_id,qsl_route,address,language) VALUES (?,?,?,?)')->execute([$id,$input['reply_route'],$input['address'],$input['notification_language']]);
        }
        $created=$stmt->rowCount()===1;$local->commit();
        if($created)request_mail_owner_after_response($local,['kind'=>'eqsl','callsign'=>$input['callsign'],'route'=>'E','reply_route'=>$input['reply_route'],'email'=>$input['email'],'message'=>$input['message'],'qsos'=>[['time'=>$match['utc'],'band'=>$input['band'],'mode'=>$input['mode']]]]);
        json_response(['data'=>['accepted'=>true]]);
    }
    $siteTotal();
    oqrs_submit($remote, $oqrsConfig, $input, $created);
    if($created)request_mail_owner_after_response(db(),['kind'=>!empty($match['matched'])?'qso':'manual','callsign'=>$input['callsign'],'route'=>$input['qslroute'],'email'=>$input['email'],'message'=>$input['message'],'qsos'=>[['time'=>$input['date'].' '.$input['time'],'band'=>$input['band'],'mode'=>$input['mode']]]]);
    // Same response for duplicates; do not disclose another visitor's request details.
    json_response(['data' => ['accepted' => true]]);
} catch (InvalidArgumentException $error) {
    if(isset($local)&&$local->inTransaction())$local->rollBack();
    json_response(['error' => $error->getMessage()], 422);
} catch (Throwable $error) {
    if(isset($local)&&$local->inTransaction())$local->rollBack();
    error_log('OQRS submission unavailable: ' . get_class($error) . ' code=' . $error->getCode());
    json_response(['error' => '申请服务暂不可用，请稍后重试或联系站点管理员。'], 503);
}
