<?php
declare(strict_types=1);
// LogBook actions: status, ADIF export and import, adding / editing / deleting QSOs, the CSV receipt import,
// statistics and the rows behind the spreadsheet / image exports. The list itself is /api/logbook.php.
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/logbook.php';
handle_cors(); header('Cache-Control: no-store'); require_admin();
try {
    if (!logbook_allowed()) json_response(['error' => '当前账号没有通联日志权限。'], 403);
    $pdo = db(); $method = $_SERVER['REQUEST_METHOD'];
    $status = static fn() => ['stations' => stations_list($pdo), 'bands' => array_column(ADIF_BANDS, 0)] + logbook_status($pdo);
    if ($method === 'GET') {
        if (isset($_GET['export'])) {
            $query = [];
            foreach (['station_id' => 'station_id', 'since' => 'qso_since', 'until' => 'qso_until'] as $from => $to) {
                $value = $_GET[$from] ?? '';
                if ($value === '') continue;
                if (!is_string($value) || ($from !== 'station_id' && !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value))) throw new InvalidArgumentException('日期格式应为 YYYY-MM-DD。');
                $query[$to] = $value;
            }
            [$where, $params] = logbook_filter($pdo, $query);
            $s = $pdo->prepare('SELECT * FROM qsl_log_qsos WHERE ' . implode(' AND ', $where) . ' ORDER BY time_on,qso_id'); $s->execute($params);
            $names = station_names($pdo); $records = [];
            foreach ($s as $row) {
                $fields = adif_from_local_row($row);
                if (!isset($fields['STATION_CALLSIGN']) && isset($names[(int) $row['station_id']])) { $fields['STATION_CALLSIGN'] = $names[(int) $row['station_id']]; ksort($fields); }
                $records[] = $fields;
            }
            business_audit($pdo, 'qso_export', 'qso', '', ['count' => count($records)]);
            header('Content-Type: text/plain; charset=utf-8');
            header('Content-Disposition: attachment; filename="qsl-log-' . gmdate('Ymd-His') . '.adi"');
            echo adif_document($records); exit;
        }
        if (isset($_GET['edit'])) {
            $id = filter_var($_GET['edit'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $qso = $id ? logbook_qso($pdo, $id) : null;
            if (!$qso) throw new InvalidArgumentException('找不到这条 QSO，可能已删除，请刷新日志。');
            $entities = array_map(static fn(array $e) => ['adif' => $e['adif'], 'name' => $e['name']], dxcc_entity_list());
            json_response(['data' => ['id' => $id, 'fields' => logbook_edit_values($qso), 'links' => logbook_links($pdo, $id), 'entities' => $entities] + $status()]);
        }
        if (isset($_GET['stats']) || isset($_GET['rows'])) {
            require_once __DIR__ . '/../../backend/lib/qso-log-report.php';
            [$query, $keyword] = qso_report_query($_GET);
            if (isset($_GET['rows'])) json_response(['data' => qso_log_rows($pdo, $query, $keyword, (int) ($_GET['offset'] ?? 0), (int) ($_GET['limit'] ?? 5000))]);
            json_response(['data' => qso_log_stats($pdo, $query, $keyword)]);
        }
        if (isset($_GET['entities'])) json_response(['data' => ['entities' => array_map(static fn(array $e) => ['adif' => $e['adif'], 'name' => $e['name']], dxcc_entity_list())]]);
        json_response(['data' => $status()]);
    }
    if ($method !== 'POST') json_response(['error' => '不支持的请求方法。'], 405);
    $multipart = stripos($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/form-data') === 0;
    $input = $multipart ? (json_decode((string) ($_POST['data'] ?? ''), true) ?: []) : read_json();
    $action = $input['action'] ?? '';
    if (in_array($action, ['create', 'update', 'delete'], true)) {
        $qso = is_array($input['qso'] ?? null) ? $input['qso'] : [];
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($action !== 'create' && !$id) throw new InvalidArgumentException('QSO 编号无效。');
        $result = $action === 'create' ? logbook_create($pdo, $qso) : ($action === 'update' ? logbook_update($pdo, $id, $qso) : logbook_delete($pdo, $id));
        json_response(['data' => ['result' => $result] + $status()]);
    }
    if ($action === 'receipts_csv') {
        require_once __DIR__ . '/../../backend/lib/receipt-bulk.php';
        $file = $_FILES['csv'] ?? null;
        if (!$file || !is_int($file['error'] ?? null) || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) throw new InvalidArgumentException('请选择 CSV 文件。');
        if ($file['size'] > 2 * 1024 * 1024) throw new InvalidArgumentException('CSV 文件不能超过 2MB。');
        @set_time_limit(300);
        $report = receipt_bulk_csv($pdo, (string) file_get_contents($file['tmp_name']), ($input['commit'] ?? false) === true, qso_gallery_allowed());
        json_response(['data' => ['report' => $report] + $status()]);
    }
    if ($action === 'import') {
        $file = $_FILES['adif'] ?? null;
        if (!$file || !is_int($file['error'] ?? null) || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) throw new InvalidArgumentException('请选择 ADIF（.adi）文件。');
        if ($file['size'] > 9 * 1024 * 1024) throw new InvalidArgumentException('ADIF 文件不能超过 9MB。');
        $station = filter_var($input['station_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$station) throw new InvalidArgumentException('请选择要导入到的台站。');
        $commit = ($input['commit'] ?? false) === true;
        @set_time_limit(300);
        $report = logbook_import_adif($pdo, (string) file_get_contents($file['tmp_name']), $station, $commit);
        if ($commit && $report['new'] > 0) business_audit($pdo, 'qso_import', 'qso', '', ['count' => $report['new'], 'kind' => 'adif']);
        json_response(['data' => ['report' => $report] + $status()]);
    }
    throw new InvalidArgumentException('不支持的操作。');
} catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (Throwable $error) { error_log('QSO log operation failed: ' . get_class($error)); json_response(['error' => 'QSO 日志操作暂时不可用。'], 503); }
