<?php
declare(strict_types=1);
// Local full QSO log mirror: full pull of authorised stations only, all columns kept, batched keyset reads,
// idempotent re-sync, change detection, remote deletions flagged (kept), concurrency lock, run status,
// offline query shape and filters. Isolated local + fake Wavelog databases.
function log_check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$suffix = bin2hex(random_bytes(5)); $localName = 'qsl_log_local_' . $suffix; $remoteName = 'qsl_log_remote_' . $suffix;
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
require __DIR__ . '/../backend/lib/schema.php';
require __DIR__ . '/../backend/lib/qso-log.php';
try {
    $admin->exec("CREATE DATABASE `$localName` CHARACTER SET utf8mb4"); $admin->exec("CREATE DATABASE `$remoteName` CHARACTER SET utf8mb4");
    $local = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$localName;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    ensure_qsl_schema($local, dirname(__DIR__));
    $remote = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$remoteName;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $remote->exec('CREATE TABLE TABLE_HRD_CONTACTS_V01 (COL_PRIMARY_KEY BIGINT AUTO_INCREMENT PRIMARY KEY, station_id INT, COL_CALL VARCHAR(32), COL_TIME_ON DATETIME, COL_BAND VARCHAR(10), COL_MODE VARCHAR(20), COL_SUBMODE VARCHAR(20),
        COL_FREQ BIGINT, COL_FREQ_RX BIGINT, COL_RST_SENT VARCHAR(10), COL_RST_RCVD VARCHAR(10), COL_GRIDSQUARE VARCHAR(12), COL_QSL_SENT VARCHAR(2), COL_QSLSDATE DATETIME NULL, COL_QSL_RCVD VARCHAR(2), COL_QSLRDATE DATETIME NULL,
        COL_EQSL_QSL_RCVD VARCHAR(2), COL_EQSL_QSLRDATE DATETIME NULL, COL_NAME VARCHAR(64), COL_QTH VARCHAR(64), COL_COMMENT TEXT)');
    $insert = $remote->prepare('INSERT INTO TABLE_HRD_CONTACTS_V01 (station_id,COL_CALL,COL_TIME_ON,COL_BAND,COL_MODE,COL_SUBMODE,COL_FREQ,COL_RST_SENT,COL_RST_RCVD,COL_GRIDSQUARE,COL_QSL_SENT,COL_QSL_RCVD,COL_QSLRDATE,COL_NAME,COL_QTH,COL_COMMENT) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $rows = [[1, 'JA1AAA', '2026-01-01 10:00:00', '20m', 'SSB', '', 14200000, '59', '59', 'PM95', 'Y', 'Y', '2026-02-01 00:00:00', 'Taro', 'Tokyo', '日本語コメント'],
             [1, 'bv2bbb', '2026-01-02 11:00:00', '40m', 'FT8', '', 7074000, '-10', '-12', 'PL05', 'N', 'N', null, '', '', ''],
             [2, 'K1CCC', '2026-01-03 12:00:00', '15m', 'CW', '', 21030000, '599', '599', 'FN42', 'R', 'N', null, 'Bob', '', ''],
             [9, 'XX9OUT', '2026-01-04 13:00:00', '20m', 'SSB', '', 14250000, '59', '59', '', 'N', 'N', null, '', '', 'unauthorised station'],
             [1, 'VK3DDD', '2026-01-05 14:00:00', '10m', 'FT4', '', 28180000, '-5', '-7', 'QF22', 'N', 'N', null, '', '', ''],
             [2, 'G4EEE', '2026-01-06 15:00:00', '20m', 'SSB', 'USB', 14300000, '57', '58', 'IO91', 'N', 'N', null, '', '', '']];
    foreach ($rows as $r) $insert->execute($r);
    $bridge = ['enabled' => true, 'station_ids' => [2, 1], 'database' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $remoteName, 'username' => $user, 'password' => $pass]];

    $first = qso_log_pull($local, $remote, $bridge, 2);
    log_check($first === ['total' => 5, 'inserted' => 5, 'updated' => 0, 'remote_deleted' => 0], 'First pull (batch 2, authorised stations only): ' . json_encode($first));
    log_check((int) $local->query("SELECT COUNT(*) FROM qsl_log_qsos WHERE call_sign='XX9OUT'")->fetchColumn() === 0, 'Unauthorised station not mirrored');
    $ja = $local->query("SELECT * FROM qsl_log_qsos WHERE call_sign='JA1AAA'")->fetch();
    $raw = json_decode($ja['raw'], true);
    log_check($ja['band'] === '20m' && (int) $ja['freq_hz'] === 14200000 && $ja['qsl_rcvd'] === 'Y' && $ja['qsl_rcvd_date'] === '2026-02-01 00:00:00' && $ja['origin'] === 'wavelog' && $ja['sync_state'] === 'synced', 'Normalised columns');
    log_check($raw['COL_NAME'] === 'Taro' && $raw['COL_QTH'] === 'Tokyo' && $raw['COL_COMMENT'] === '日本語コメント' && !array_key_exists('COL_QSLSDATE', $raw), 'Full raw row kept (non-empty columns), UTF-8 intact');
    log_check((bool) $local->query("SELECT 1 FROM qsl_log_qsos WHERE call_sign='BV2BBB'")->fetchColumn(), 'Call sign upper-cased');

    log_check(qso_log_pull($local, $remote, $bridge) === ['total' => 5, 'inserted' => 0, 'updated' => 0, 'remote_deleted' => 0], 'Re-sync is a no-op');
    $before = $local->query("SELECT updated_at FROM qsl_log_qsos WHERE call_sign='K1CCC'")->fetchColumn();
    $remote->exec("UPDATE TABLE_HRD_CONTACTS_V01 SET COL_QSL_RCVD='Y', COL_QSLRDATE='2026-03-03 00:00:00' WHERE COL_CALL='K1CCC'");
    $remote->exec("DELETE FROM TABLE_HRD_CONTACTS_V01 WHERE COL_CALL='VK3DDD'");
    $insert->execute([1, 'DL1NEW', '2026-01-07 16:00:00', '20m', 'SSB', '', 14200000, '59', '59', 'JO62', 'N', 'N', null, '', '', '']);
    log_check(qso_log_pull($local, $remote, $bridge) === ['total' => 5, 'inserted' => 1, 'updated' => 1, 'remote_deleted' => 1], 'Change, insert and delete detected');
    log_check($local->query("SELECT qsl_rcvd FROM qsl_log_qsos WHERE call_sign='K1CCC'")->fetchColumn() === 'Y', 'Remote change applied');
    log_check($local->query("SELECT sync_state FROM qsl_log_qsos WHERE call_sign='VK3DDD'")->fetchColumn() === 'remote_deleted', 'Remote deletion flagged, row kept');

    // Offline query: same shape as the live API, deleted rows hidden, filters work
    $page = qso_log_query($local, $bridge, 'qso', ['page' => 1, 'per_page' => 25], '');
    log_check($page['meta']['offline'] === true && $page['meta']['total'] === 5 && array_column($page['data'], 'call')[0] === 'DL1NEW', 'Offline listing newest first, deleted hidden');
    log_check(array_keys($page['data'][0]) === ['id', 'station_id', 'qso_date', 'call', 'frequency_hz', 'frequency_rx_hz', 'band', 'mode', 'submode', 'rst_sent', 'rst_rcvd', 'gridsquare', 'local_id', 'sync_state'], 'Row shape matches live API, plus the local row id and sync state: ' . json_encode(array_keys($page['data'][0])));
    log_check(qso_log_query($local, $bridge, 'qso', ['band' => '20m', 'per_page' => 25], '')['meta']['total'] === 3, 'Band filter');
    log_check(qso_log_query($local, $bridge, 'qso', ['mode' => 'USB'], '')['meta']['total'] === 1, 'Mode matches submode');
    log_check(qso_log_query($local, $bridge, 'qso', [], 'ja1')['meta']['total'] === 1, 'Call sign keyword');
    log_check(qso_log_query($local, $bridge, 'qso', ['qso_since' => '2026-01-03', 'qso_until' => '2026-01-06'], '')['meta']['total'] === 2, 'Date range inclusive by day (remotely deleted VK3DDD excluded)');
    $conf = qso_log_query($local, $bridge, 'confirmation', [], '');
    log_check($conf['meta']['total'] === 2 && $conf['data'][0]['type'] === 'qsl' && isset($conf['data'][0]['confirmation_date']), 'Confirmations');
    foreach ([['station_id' => '9'], ['qso_since' => '2026/01/01']] as $bad) { try { qso_log_query($local, $bridge, 'qso', $bad, ''); throw new LogicException('accepted'); } catch (InvalidArgumentException $e) {} }

    // Status and concurrency
    $status = qso_log_status($local, $bridge);
    log_check($status['total'] === 6 && $status['counts']['remote_deleted'] === 1 && $status['last_run']['status'] === 'ok' && $status['stale'] === false, 'Status: ' . json_encode($status));
    $other = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$localName;charset=utf8mb4", $user, $pass);
    $other->query("SELECT GET_LOCK('qsl-log-" . substr(qso_log_scope($bridge), 0, 48) . "',0)")->fetchColumn();
    try { qso_log_pull($local, $remote, $bridge); throw new LogicException('Concurrent sync allowed'); } catch (InvalidArgumentException $e) { log_check($e->getMessage() === 'QSO_LOG_BUSY', 'Busy lock'); }
    $other = null;
    // Remote failure keeps local data and records the failure
    $remote->exec('RENAME TABLE TABLE_HRD_CONTACTS_V01 TO gone_table');
    try { qso_log_pull($local, $remote, $bridge); throw new LogicException('Missing table accepted'); } catch (PDOException $e) {}
    $status = qso_log_status($local, $bridge);
    log_check($status['last_run']['status'] === 'failed' && $status['total'] === 6, 'Failure recorded, mirror untouched');
    // PHP-native scheduling slot: once per interval, concurrent claims cannot both win
    require __DIR__ . '/../backend/lib/qso-log-scheduler.php';
    $slotRoot = sys_get_temp_dir() . '/qsl_slot_' . $suffix; mkdir($slotRoot . '/backend/cache', 0700, true);
    log_check(qso_log_claim_slot($slotRoot, str_repeat('a', 64)) === true, 'First claim wins');
    log_check(qso_log_claim_slot($slotRoot, str_repeat('a', 64)) === false, 'Second claim within interval refused');
    log_check(qso_log_claim_slot($slotRoot, str_repeat('b', 64)) === true, 'Other scope independent');
    $tick = $slotRoot . '/backend/cache/qso-log-tick-' . str_repeat('a', 16) . '.txt';
    $holder = fopen($tick, 'c+'); flock($holder, LOCK_EX);
    file_put_contents($tick, '0'); log_check(qso_log_claim_slot($slotRoot, str_repeat('a', 64)) === false, 'Locked slot cannot be claimed concurrently');
    flock($holder, LOCK_UN); fclose($holder);
    log_check(qso_log_claim_slot($slotRoot, str_repeat('a', 64)) === true, 'Expired slot claimable again');
    array_map('unlink', glob($slotRoot . '/backend/cache/*')); rmdir($slotRoot . '/backend/cache'); rmdir($slotRoot . '/backend'); rmdir($slotRoot);
    echo "PASS: PHP-native interval slot, full mirror of authorised stations with every column kept, batched keyset pull, idempotent re-sync, change/insert/delete detection with deletions flagged not removed, offline query shape and filters, status, concurrency lock, failure keeps local data. Isolated databases only.\n";
} finally {
    foreach ([$localName, $remoteName] as $db) { try { $admin->exec("DROP DATABASE IF EXISTS `$db`"); } catch (Throwable $e) {} }
}
