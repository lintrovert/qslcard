<?php
declare(strict_types=1);
// Operation log retention and archives (backend/lib/audit-archive.php). log=business: the signed-in account's own
// business log; log=platform: the platform log (system administrator only).
//   GET ?log=…                                   retention period, last move, archived months
//   GET ?log=…&from=&to=[&before=][&entity= | &action=&user=]   archived records of a date range, 50 a page
//   GET ?log=…&from=&to=&format=csv              the archived records of that range as a CSV file
//   PUT {log, retention_days}                    save, then move what has expired right away (up to 20 000; the rest daily)
require __DIR__ . '/../../backend/lib/bootstrap.php';
require_once __DIR__ . '/../../backend/lib/audit-archive.php';
handle_cors(); header('Cache-Control: no-store'); require_admin();
$method = $_SERVER['REQUEST_METHOD'];
if ($method !== 'GET' && $method !== 'PUT') json_response(['error' => '不支持的请求方法。'], 405);
$input = $method === 'PUT' ? read_json() : $_GET;
$log = $input['log'] ?? null;
if ($log !== 'business' && $log !== 'platform') json_response(['error' => '操作记录类型无效。'], 422);
if ($log === 'platform') platform_root_only();
$state = static fn(PDO $pdo, int $moved = 0): array => ['log' => $log] + audit_retention($pdo, $log) + ['archives' => audit_archive_list($pdo, $log), 'moved' => $moved];
try {
    $pdo = $log === 'platform' ? platform_db() : db();
    if ($method === 'GET') {
        if (!isset($_GET['from']) && !isset($_GET['to'])) json_response(['data' => $state($pdo)]);
        if (($_GET['format'] ?? '') !== 'csv') json_response(['data' => audit_archive_read($pdo, $log, $_GET)]);
        // written aside first, so a refused range still answers with its message instead of half a file
        $out = fopen('php://temp/maxmemory:4194304', 'w+b');
        audit_archive_csv($pdo, $log, $_GET, $out);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="qsl-' . $log . '-log-' . $_GET['from'] . '-' . $_GET['to'] . '.csv"');
        header('Content-Length: ' . ftell($out));
        rewind($out); fpassthru($out); fclose($out);
        exit;
    }
    $days = audit_retention_days($input['retention_days'] ?? null);
    $pdo->beginTransaction();
    try {
        if (audit_retention_save($pdo, $log, $days)) {
            if ($log === 'platform') platform_audit($pdo, 'root', 'audit_retention', 'platform', ['retention_days' => $days]);
            else business_audit($pdo, 'settings_audit', 'settings', 'audit', ['fields' => ['retention_days']]);
        }
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    @set_time_limit(120);
    $moved = $days > 0 ? audit_archive_run($pdo, $log, 20000, 'owner') : 0;
    json_response(['data' => $state($pdo, $moved)]);
} catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (RuntimeException $error) {
    if (preg_match('/^AUDIT_ARCHIVE_CORRUPT (\d{4}-\d{2})/', $error->getMessage(), $m)) {
        error_log('Audit archive check failed: ' . $log . ' ' . $m[1]);
        json_response(['error' => '有一个月的归档校验没有通过，已停止读取和整理；操作记录中尚未移入的记录不受影响。请从加密备份恢复归档。'], 500);
    }
    error_log('Audit archive error: ' . get_class($error));
    json_response(['error' => '操作记录归档读写失败，请检查本站数据库连接和读写权限。'], 500);
}
catch (Throwable $error) { error_log('Audit archive error: ' . get_class($error)); json_response(['error' => '操作记录归档读写失败，请检查本站数据库连接和读写权限。'], 500); }
