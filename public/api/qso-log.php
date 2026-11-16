<?php
declare(strict_types=1);
// Local full QSO log: status, manual pull from Wavelog, manual push of local QSOs to Wavelog, ADIF import/export, pending list.
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/qso-log-push.php';
handle_cors(); header('Cache-Control: no-store'); require_admin();
try {
    if (!empty($GLOBALS['platform_tenant']) && !platform_permissions($GLOBALS['platform_tenant'])['wavelog']) json_response(['error' => '当前账号没有 Wavelog 权限。'], 403);
    $bridge = oqrs_config();
    if (empty($bridge['enabled']) || !($bridge['station_ids'] ?? [])) json_response(['data' => ['configured' => false]]);
    $pdo = db(); $method = $_SERVER['REQUEST_METHOD']; $source = receipt_source($bridge);
    if ($method === 'GET') {
        if (isset($_GET['export'])) {
            $where = ['source=?', "sync_state<>'remote_deleted'"]; $params = [$source];
            $station = $_GET['station_id'] ?? '';
            if ($station !== '') { if (!is_string($station) || !in_array((int) $station, qso_log_stations($bridge), true)) throw new InvalidArgumentException('台站不在授权范围内。'); $where[] = 'station_id=?'; $params[] = (int) $station; }
            else { $ids = qso_log_stations($bridge); $where[] = 'station_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'; $params = array_merge($params, $ids); }
            foreach (['since' => '>=', 'until' => '<'] as $key => $op) {
                $value = $_GET[$key] ?? '';
                if ($value === '') continue;
                if (!is_string($value) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value)) throw new InvalidArgumentException('日期格式应为 YYYY-MM-DD。');
                $where[] = "time_on $op ?"; $params[] = $key === 'until' ? (new DateTimeImmutable($value))->modify('+1 day')->format('Y-m-d') : $value;
            }
            $s = $pdo->prepare('SELECT * FROM qsl_log_qsos WHERE ' . implode(' AND ', $where) . ' ORDER BY time_on,id'); $s->execute($params);
            $records = []; foreach ($s as $row) $records[] = adif_from_local_row($row);
            business_audit($pdo, 'qso_export', 'qso', '', ['count' => count($records)]);
            header('Content-Type: text/plain; charset=utf-8');
            header('Content-Disposition: attachment; filename="qsl-log-' . gmdate('Ymd-His') . '.adi"');
            echo adif_document($records); exit;
        }
        if (isset($_GET['receipts'])) json_response(['data' => ['pending' => qso_log_receipt_pending($pdo, $bridge), 'discarded' => qso_log_receipt_discarded($pdo, $bridge)]]);
        if (isset($_GET['pending'])) {
            $s = $pdo->prepare("SELECT id,station_id,call_sign,time_on,band,mode,sync_state,sync_error FROM qsl_log_qsos WHERE source=? AND origin='local' AND remote_id IS NULL AND sync_state IN ('pending_push','push_failed') ORDER BY time_on DESC LIMIT 200");
            $s->execute([$source]);
            json_response(['data' => ['items' => $s->fetchAll(PDO::FETCH_ASSOC)]]);
        }
        json_response(['data' => ['configured' => true, 'stations' => qso_log_stations($bridge)] + qso_log_status($pdo, $bridge) + qso_log_receipt_counts($pdo, $bridge)]);
    }
    if ($method !== 'POST') json_response(['error' => '不支持的请求方法。'], 405);
    $multipart = stripos($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/form-data') === 0;
    $input = $multipart ? (json_decode((string) ($_POST['data'] ?? ''), true) ?: []) : read_json();
    $action = $input['action'] ?? '';
    if ($action === 'receipts_csv') {
        require_once __DIR__ . '/../../backend/lib/receipt-bulk.php';
        $file = $_FILES['csv'] ?? null;
        if (!$file || !is_int($file['error'] ?? null) || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) throw new InvalidArgumentException('请选择 CSV 文件。');
        if ($file['size'] > 2 * 1024 * 1024) throw new InvalidArgumentException('CSV 文件不能超过 2MB。');
        @set_time_limit(300);
        $report = receipt_bulk_csv($pdo, $bridge, (string) file_get_contents($file['tmp_name']), ($input['commit'] ?? false) === true, qso_gallery_allowed());
        json_response(['data' => ['report' => $report] + qso_log_status($pdo, $bridge) + qso_log_receipt_counts($pdo, $bridge)]);
    }
    if ($action === 'import') {
        $file = $_FILES['adif'] ?? null;
        if (!$file || !is_int($file['error'] ?? null) || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) throw new InvalidArgumentException('请选择 ADIF（.adi）文件。');
        if ($file['size'] > 9 * 1024 * 1024) throw new InvalidArgumentException('ADIF 文件不能超过 9MB。');
        $station = filter_var($input['station_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$station) throw new InvalidArgumentException('请选择要导入到的台站。');
        $commit = ($input['commit'] ?? false) === true;
        $report = qso_log_import_adif($pdo, $bridge, (string) file_get_contents($file['tmp_name']), $station, $commit);
        if ($commit && $report['new'] > 0) business_audit($pdo, 'qso_import', 'qso', '', ['count' => $report['new'], 'kind' => 'adif']);
        json_response(['data' => ['report' => $report] + qso_log_status($pdo, $bridge)]);
    }
    // 'pull' (and the legacy 'sync') only read from Wavelog; 'push' is the only path that writes QSOs to Wavelog.
    if (!in_array($action, ['pull', 'sync', 'push'], true)) throw new InvalidArgumentException('不支持的操作。');
    @set_time_limit(300);
    try { $stats = qso_log_sync($pdo, oqrs_db($bridge), $bridge, null, $action === 'push'); }
    catch (InvalidArgumentException $busy) {
        if ($busy->getMessage() === 'QSO_LOG_BUSY') json_response(['error' => '另一次拉取或推送正在进行，请稍后再试。'], 409);
        throw $busy;
    }
    $stats['plans_retried'] = qso_log_retry_reply_plans($pdo, $bridge);
    require_once __DIR__ . '/../../backend/lib/wavelog-database.php'; wavelog_database_invalidate($bridge);
    json_response(['data' => ['configured' => true, 'result' => $stats] + qso_log_status($pdo, $bridge) + qso_log_receipt_counts($pdo, $bridge)]);
} catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (PDOException $error) {
    require_once __DIR__ . '/../../backend/lib/wavelog-receipt.php';
    $problem = receipt_db_problem($error, 'QSO 日志同步');
    json_response(['error' => '无法连接 Wavelog，本地日志保持上次拉取的内容，待推送的 QSO 仍保留在本地，恢复连接后可手动推送。' . $problem['message'], 'code' => $problem['code']], 503);
}
catch (Throwable $error) { error_log('QSO log operation failed: ' . get_class($error)); json_response(['error' => 'QSO 日志操作暂时不可用。'], 503); }
