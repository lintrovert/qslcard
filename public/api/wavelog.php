<?php
declare(strict_types=1);
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/wavelog.php';
require __DIR__ . '/../../backend/lib/wavelog-receipt.php';
require __DIR__ . '/../../backend/lib/wavelog-database.php';
handle_cors();
header('Cache-Control: no-store');
require_admin();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_response(['error' => '仅支持 GET。'], 405);
}
try {
    $resource = $_GET['resource'] ?? 'qso';
    if (!in_array($resource, ['qso', 'confirmation', 'token'], true)) {
        json_response(['error' => '不支持的资源。'], 422);
    }
    if ($resource === 'token') {
        $body = wavelog_get('token');
        json_response(['data' => ['connected' => true, 'scopes' => $body['data']['scopes'] ?? []]]);
    }
    $query = ['page' => max(1, (int) ($_GET['page'] ?? 1)), 'per_page' => 25];
    foreach (['callsign', 'band', 'mode', 'station_id', 'qso_since', 'qso_until'] as $key) {
        if (!empty($_GET[$key]) && is_string($_GET[$key])) {
            $query[$key] = trim($_GET[$key]);
        }
    }
    if ($resource === 'confirmation') {
        $query['type'] = 'qsl';
    }
    $keyword = $_GET['keyword'] ?? '';
    if (!is_string($keyword) || strlen($keyword) > 32) {
        json_response(['error' => '呼号关键词不能超过 32 个字符。'], 422);
    }
    $keyword = trim($keyword);
    // Each row also says whether the QSO already has a shipping record or a scheduled reply card (both views,
    // live or offline), so the log offers "edit" instead of creating a duplicate.
    $attachLinks = static function (array $rows): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', array_column($rows, 'id')))));
        if (!$ids) return $rows;
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $s = db()->prepare("SELECT qso_id,card_id FROM qsl_wavelog_links WHERE source=? AND qso_id IN ($marks)");
        $s->execute(array_merge([wavelog_source()], $ids)); $cards = $s->fetchAll(PDO::FETCH_KEY_PAIR);
        $s = db()->prepare("SELECT qso_id,id FROM qsl_reply_plans WHERE source=? AND qso_id IN ($marks)");
        $s->execute(array_merge([wavelog_source()], $ids)); $plans = $s->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($rows as &$row) {
            $id = (int) ($row['id'] ?? 0);
            $row['card_id'] = $row['card_id'] ?? (isset($cards[$id]) ? (int) $cards[$id] : null);
            $row['plan_id'] = isset($plans[$id]) ? (int) $plans[$id] : null;
        }
        unset($row);
        return $rows;
    };
    $receiptConfig=oqrs_config();
    // cached=1: answer at once from this site's own copy of the log (no Wavelog request); the page then asks again
    // without it and refreshes. No copy yet -> rows null, the page simply waits for the live answer.
    if (($_GET['cached'] ?? '') === '1' && $resource === 'qso') {
        try {
            require_once __DIR__ . '/../../backend/lib/qso-log.php';
            $mirror = qso_log_status(db(), $receiptConfig);
            if ($mirror['total'] === 0) json_response(['data' => ['rows' => null, 'meta' => ['cached' => true, 'cache_miss' => true]]]);
            $body = qso_log_query(db(), $receiptConfig, $resource, $query, $keyword);
        } catch (InvalidArgumentException $error) { throw $error; }
        catch (Throwable $error) { json_response(['data' => ['rows' => null, 'meta' => ['cached' => true, 'cache_miss' => true]]]); }
        $body['meta']['cached'] = true; $body['meta']['mirror_synced_at'] = $mirror['last_run']['finished_at'] ?? null;
        json_response(['data' => ['rows' => $attachLinks($body['data']), 'meta' => $body['meta']]]);
    }
    // This site's copy of the log is the primary one (the background sync keeps it in step with Wavelog), so pages read
    // it; Wavelog itself is read only until the first sync has filled the copy. Card images and receipt marks still come
    // from Wavelog's own tables (shown as unavailable while Wavelog cannot be reached).
    require_once __DIR__ . '/../../backend/lib/qso-log.php';
    $mirror = null;
    try { $mirror = qso_log_status(db(), $receiptConfig); } catch (Throwable $ignored) {}
    $fromMirror = $mirror !== null && $mirror['total'] > 0;
    if ($fromMirror) {
        $body = qso_log_query(db(), $receiptConfig, $resource, $query, $keyword);
        unset($body['meta']['offline']);   // this is the normal read now, not a fallback
        $body['meta']['mirror_synced_at'] = $mirror['last_run']['finished_at'] ?? null;
    } else $body = wavelog_database_page($receiptConfig,$resource,$query,$keyword,($_GET['refresh']??'')==='1');
    if (!is_array($body['data'])) {
        throw new RuntimeException('Invalid data shape');
    }
    if ($resource === 'qso') {
        $pdo = db();
        // rows that are in Wavelog are remembered for shipping records (QSOs added here but not in Wavelog yet are not)
        $inWavelog=array_values(array_filter($body['data'],static fn($r)=>!empty($r['id'])));
        $cards=array_column(wavelog_store_page($pdo,wavelog_source(),array_map(static fn($r)=>array_diff_key($r,['local_id'=>0,'sync_state'=>0,'sync_error'=>0]),$inWavelog)),'card_id','id');
        foreach($body['data'] as &$row)$row['card_id']=empty($row['id'])?null:($cards[$row['id']]??null);
        unset($row);
        $indicators=[];$problem=receipt_problem('DB_NOT_CONFIGURED','尚未配置可读取的 Wavelog 数据库连接。','Debug：检查当前账号的 Wavelog 数据库配置文件及 database_config 路径；仅配置 API 密钥不能读取图片表。');
        try {
            if(!empty($receiptConfig['database'])||(!empty($receiptConfig['database_config'])&&is_readable($receiptConfig['database_config']))){
                $receiptDb=oqrs_db($receiptConfig);
                $indicators=receipt_indicators($receiptDb,$receiptConfig,array_column($inWavelog,'id'));
            }
        }catch(Throwable $error){$problem=receipt_db_problem($error,'数据库连接',true);}
        foreach($body['data'] as &$row){
            if(empty($row['id']))continue;
            $value=$indicators[(int)$row['id']]??receipt_unavailable($problem);
            if(isset($value['identity'])&&(strtoupper($value['identity']['call'])!==strtoupper($row['call'])||(!empty($row['qso_date'])&&substr($value['identity']['time'],0,10)!==substr($row['qso_date'],0,10))))$value=receipt_unavailable(receipt_problem('QSO_IDENTITY_MISMATCH','缓存与数据库中同编号 QSO 的呼号或日期不一致。','Debug：点击刷新最新日志并核对记录；检查当前账号的 Wavelog 数据库和台站范围。'));
            unset($value['identity']);$row['receipt_indicators']=$value;
        }unset($row);
        // read from Wavelog (before the first sync): QSOs added on this site but not yet in Wavelog lead the first page,
        // marked with their state, so they can be edited or deleted from the log (the copy lists them in place)
        if (!$fromMirror && $query['page'] === 1) {
            try {
                require_once __DIR__ . '/../../backend/lib/qso-log.php';
                [$where, $params] = qso_log_filter($receiptConfig, $query, $keyword);
                $s = $pdo->prepare('SELECT id AS local_id,station_id,time_on AS qso_date,call_sign AS `call`,freq_hz AS frequency_hz,freq_rx_hz AS frequency_rx_hz,band,mode,submode,rst_sent,rst_rcvd,gridsquare,sync_state,sync_error'
                    . ' FROM qsl_log_qsos WHERE ' . implode(' AND ', $where) . " AND origin='local' AND remote_id IS NULL ORDER BY time_on DESC,id DESC LIMIT 50");
                $s->execute($params);
                $localRows = array_map(static fn($r) => ['id' => null, 'local_id' => (int) $r['local_id'], 'station_id' => (int) $r['station_id']] + $r, $s->fetchAll(PDO::FETCH_ASSOC));
                if ($localRows) { $body['data'] = array_merge($localRows, $body['data']); $body['meta']['local_pending'] = count($localRows); }
            } catch (Throwable $ignored) { /* the Wavelog rows are still shown */ }
        }
    }
    json_response(['data' => ['rows' => $attachLinks($body['data']), 'meta' => $body['meta'] ?? []]]);
} catch (InvalidArgumentException $error) {
    json_response(['error' => $error->getMessage()], 422);
} catch (Throwable $error) {
    $problem=receipt_db_problem($error,'Wavelog QSO 日志');
    json_response(['error'=>$problem['message'].' '.$problem['debug'],'code'=>$problem['code']],503);
}
