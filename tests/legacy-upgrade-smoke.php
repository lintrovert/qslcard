<?php
declare(strict_types=1);
// Upgrade of a database made by an earlier version (lib/legacy-upgrade.php through ensure_qsl_schema): old table names,
// the log's external id column, two per-connection identifiers, log rows in the old column format, rows marked deleted
// elsewhere, no stations, old permission names. Afterwards: everything linked as before under one log key, QSOs that had
// no number numbered after the highest, stations made from the log, a second run changes nothing. Isolated database only.
require __DIR__ . '/../backend/lib/schema.php';
require __DIR__ . '/../backend/lib/stations.php';
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$name = 'qsl_legacy_' . bin2hex(random_bytes(5));
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root = dirname(__DIR__);
try {
    $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
    $pdo = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$name;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec("SET time_zone='+00:00'");
    ensure_qsl_schema($pdo, $root);
    check(qsl_schema_pending($pdo) === [], 'Fresh schema complete');
    $fresh = qso_log_key($pdo);
    check((bool) preg_match('/^[a-f0-9]{64}$/D', $fresh) && (int) $pdo->query('SELECT upgraded FROM qsl_log_settings')->fetchColumn() === 1, 'Fresh install: key made, nothing to upgrade');
    check((int) $pdo->query('SELECT COUNT(*) FROM qsl_stations')->fetchColumn() === 0, 'Fresh install: no stations invented');

    // what a new installation looks like: an upgraded database must end up the same (a backup is only restorable then)
    $layout = static function () use ($pdo): array {
        $all = [];
        foreach ($pdo->query('SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,EXTRA,COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_NUM) as $r) $all[$r[0] . '.' . $r[1]] = implode('|', array_map('strval', $r));
        ksort($all); return $all;
    };
    $newLayout = $layout();

    // turn it into the old layout
    $pdo->exec('DROP TABLE qsl_stations, qsl_log_settings, qsl_log_qsos');
    $pdo->exec('RENAME TABLE qsl_qso_snapshots TO wavelog_qsos, qsl_card_qsos TO qsl_wavelog_links');
    $pdo->exec("CREATE TABLE qsl_log_qsos (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, source CHAR(64) NOT NULL, remote_id BIGINT UNSIGNED NULL,
        origin ENUM('wavelog','local') NOT NULL DEFAULT 'wavelog', sync_state ENUM('synced','pending_push','push_failed','remote_deleted') NOT NULL DEFAULT 'synced',
        station_id INT UNSIGNED NOT NULL, call_sign VARCHAR(32) NOT NULL, time_on DATETIME NOT NULL, band VARCHAR(10) NOT NULL DEFAULT '', mode VARCHAR(20) NOT NULL DEFAULT '',
        submode VARCHAR(20) NOT NULL DEFAULT '', freq_hz BIGINT NULL, freq_rx_hz BIGINT NULL, rst_sent VARCHAR(10) NOT NULL DEFAULT '', rst_rcvd VARCHAR(10) NOT NULL DEFAULT '',
        gridsquare VARCHAR(12) NOT NULL DEFAULT '', qsl_sent VARCHAR(2) NOT NULL DEFAULT '', qsl_sent_date DATETIME NULL, qsl_rcvd VARCHAR(2) NOT NULL DEFAULT '', qsl_rcvd_date DATETIME NULL,
        eqsl_rcvd VARCHAR(2) NOT NULL DEFAULT '', eqsl_rcvd_date DATETIME NULL, raw MEDIUMTEXT NOT NULL, row_hash CHAR(64) NOT NULL, sync_error VARCHAR(500) NOT NULL DEFAULT '',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_log_remote (source, remote_id), KEY idx_log_station_time (source, station_id, time_on), KEY idx_log_call (source, call_sign), KEY idx_log_state (source, sync_state)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $a = str_repeat('a', 64); $b = str_repeat('b', 64);
    $ins = $pdo->prepare('INSERT INTO qsl_log_qsos (source,remote_id,origin,sync_state,station_id,call_sign,time_on,band,mode,freq_hz,qsl_rcvd,raw,row_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $col = static fn(string $call, string $time, string $extra = '') => json_encode(['COL_PRIMARY_KEY' => 1, 'COL_CALL' => $call, 'COL_TIME_ON' => $time, 'COL_STATION_CALLSIGN' => 'BA1TEST', 'COL_MY_GRIDSQUARE' => 'OL72BS', 'COL_DXCC' => '339', 'COL_LOTW_QSL_RCVD' => 'Y', 'COL_COMMENT' => $extra]);
    $ins->execute([$a, 5, 'wavelog', 'synced', 3, 'JA1AAA', '2026-05-01 08:44:00', '20m', 'FT8', 14074000, 'Y', $col('JA1AAA', '2026-05-01 08:44:00', 'hi'), 'x']);
    $ins->execute([$a, 7, 'wavelog', 'synced', 3, 'VR2ZZZ', '2026-06-01 10:00:00', '40m', 'SSB', null, 'N', $col('VR2ZZZ', '2026-06-01 10:00:00'), 'x']);
    $ins->execute([$a, 9, 'wavelog', 'remote_deleted', 3, 'DL1ABC', '2026-06-02 10:00:00', '40m', 'SSB', null, 'N', $col('DL1ABC', '2026-06-02 10:00:00'), 'x']);
    $ins->execute([$a, null, 'local', 'pending_push', 3, 'K1ABC', '2026-07-01 12:00:00', '15m', 'CW', null, 'N', json_encode(['adif' => ['CALL' => 'K1ABC', 'NAME' => 'Joe']]), 'x']);
    $ins->execute([$a, null, 'local', 'push_failed', 4, 'W1AW', '2026-06-15 12:00:00', '10m', 'CW', null, 'N', json_encode(['adif' => ['CALL' => 'W1AW']]), 'x']);
    $pdo->exec("INSERT INTO qsl_cards(id,record_no,call_sign,sent_date,address,public_token) VALUES(11,'R1','JA1AAA','2026-10-31','addr','01234567890123456789012345678901')");
    $pdo->prepare('INSERT INTO wavelog_qsos (source,qso_id,call_sign,payload) VALUES (?,?,?,?)')->execute([$b, 5, 'JA1AAA', '{}']);
    $pdo->prepare('INSERT INTO qsl_wavelog_links (card_id,source,qso_id) VALUES (11,?,5)')->execute([$b]);
    $pdo->prepare("INSERT INTO qsl_reply_plans (source,remote_source,qso_id,call_sign,qso_time,station_id,address,notes,notice_body) VALUES (?,?,7,'VR2ZZZ','2026-06-01 10:00:00',3,'','','')")->execute([$b, $a]);
    $pdo->prepare("INSERT INTO qsl_qso_receipts (source,remote_source,qso_id,call_sign,qso_time,station_id,received) VALUES (?,?,5,'JA1AAA','2026-05-01 08:44:00',3,1)")->execute([$b, $a]);
    $other = str_repeat('c', 64); // a log from another, older connection: left as it is
    $pdo->prepare("INSERT INTO qsl_reply_plans (source,remote_source,qso_id,call_sign,qso_time,station_id,address,notes,notice_body) VALUES (?,?,7,'OLD','2025-06-01 10:00:00',1,'','','')")->execute([$other, $other]);
    $pdo->exec("INSERT INTO qsl_platform_users (id,username,password_hash,email,status,permissions,install_version,created_at) VALUES ('" . str_repeat('1', 32) . "','m','x','m@example.test','active','{\"wavelog\":false,\"cards\":true}',1,UTC_TIMESTAMP())");
    $pending = qsl_schema_pending($pdo);
    check($pending === ['legacy-tables', 'legacy-log-number'], 'Old layout found before the table checks: ' . json_encode($pending));

    ensure_qsl_schema($pdo, $root);
    check(qsl_schema_pending($pdo) === [], 'Upgrade complete: ' . json_encode(qsl_schema_pending($pdo)));
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    check(!in_array('wavelog_qsos', $tables, true) && !in_array('qsl_wavelog_links', $tables, true) && in_array('qsl_card_qsos', $tables, true), 'Tables renamed');
    $now = $layout();
    check($now === $newLayout, 'Same tables and columns as a new installation: ' . json_encode([array_diff($now, $newLayout), array_diff($newLayout, $now)]));
    $key = qso_log_key($pdo);
    check($key === $a, 'The identifier on the log rows became the key');
    $link = $pdo->query('SELECT * FROM qsl_card_qsos')->fetch();
    check($link['source'] === $a && (int) $link['qso_id'] === 5 && (int) $link['card_id'] === 11, 'Card still linked: ' . json_encode($link));
    check($pdo->query('SELECT source FROM qsl_qso_snapshots')->fetchColumn() === $a, 'Snapshot under the key');
    $plans = $pdo->query('SELECT call_sign,source,remote_source FROM qsl_reply_plans ORDER BY id')->fetchAll();
    check($plans[0] === ['call_sign' => 'VR2ZZZ', 'source' => $a, 'remote_source' => $a] && $plans[1]['source'] === $other, 'Requests under the key, a foreign log untouched: ' . json_encode($plans));
    check($pdo->query('SELECT CONCAT(source,remote_source) FROM qsl_qso_receipts')->fetchColumn() === $a . $a, 'Receipt under the key');
    $rows = $pdo->query('SELECT qso_id,call_sign,station_id,raw,row_hash FROM qsl_log_qsos ORDER BY qso_id')->fetchAll();
    check(array_map(static fn($r) => [(int) $r['qso_id'], $r['call_sign']], $rows) === [[5, 'JA1AAA'], [7, 'VR2ZZZ'], [8, 'W1AW'], [9, 'K1ABC']], 'Numbers: kept, then the unnumbered in time order after the highest: ' . json_encode(array_column($rows, 'call_sign', 'qso_id')));
    $adif = json_decode($rows[0]['raw'], true)['adif'];
    check($adif['CALL'] === 'JA1AAA' && $adif['QSO_DATE'] === '20260501' && $adif['TIME_ON'] === '084400' && $adif['FREQ'] === '14.074' && $adif['DXCC'] === '339' && $adif['LOTW_QSL_RCVD'] === 'Y' && $adif['COMMENT'] === 'hi' && $adif['MY_GRIDSQUARE'] === 'OL72BS' && !isset($adif['PRIMARY_KEY']), 'Old row now ADIF: ' . json_encode($adif));
    check(json_decode($rows[3]['raw'], true)['adif']['NAME'] === 'Joe' && $rows[3]['row_hash'] === hash('sha256', $rows[3]['raw']), 'ADIF rows kept, hash current');
    check(!in_array('DL1ABC', array_column($rows, 'call_sign'), true) && !in_array('qsl_log_qsos_removed', $tables, true), 'A row earlier versions had marked deleted is not brought back');
    $stations = stations_list($pdo);
    check(count($stations) === 2 && $stations[0]['id'] === 3 && $stations[0]['callsign'] === 'BA1TEST' && $stations[0]['gridsquare'] === 'OL72BS' && $stations[0]['dxcc'] === 318 && $stations[0]['cq_zone'] === 24 && $stations[0]['is_default'], 'Station made from the log: ' . json_encode($stations));
    check($stations[1]['id'] === 4 && !$stations[1]['is_default'], 'Second station');
    check(station_callsign($pdo) === 'BA1TEST', 'Site call sign from the default station');
    $perm = json_decode((string) $pdo->query('SELECT permissions FROM qsl_platform_users')->fetchColumn(), true);
    check($perm === ['cards' => true, 'log' => false], 'Permission renamed: ' . json_encode($perm));

    // a second run changes nothing
    $before = json_encode([$pdo->query('SELECT * FROM qsl_log_qsos ORDER BY id')->fetchAll(), $pdo->query('SELECT * FROM qsl_stations')->fetchAll(), $pdo->query('SELECT * FROM qsl_reply_plans')->fetchAll()]);
    foreach (['legacy-tables', 'legacy-log-number', 'legacy-data', 'legacy-permissions', 'legacy-columns'] as $step) {
        if ($step === 'legacy-data') $pdo->exec('UPDATE qsl_log_settings SET upgraded=0');
        if ($step !== 'legacy-tables' && $step !== 'legacy-log-number') legacy_run($pdo, $step);
    }
    ensure_qsl_schema($pdo, $root);
    $after = json_encode([$pdo->query('SELECT * FROM qsl_log_qsos ORDER BY id')->fetchAll(), $pdo->query('SELECT * FROM qsl_stations')->fetchAll(), $pdo->query('SELECT * FROM qsl_reply_plans')->fetchAll()]);
    check($before === $after, 'Second run changes nothing');

    // stations
    $id = station_save($pdo, null, ['callsign' => 'vr2yyy', 'gridsquare' => 'ol72', 'requests' => true, 'is_default' => true]);
    $s = array_column(stations_list($pdo), null, 'id')[$id];
    check($s['callsign'] === 'VR2YYY' && $s['dxcc'] === 321 && $s['gridsquare'] === 'OL72' && $s['is_default'] && station_callsign($pdo) === 'VR2YYY', 'New default station with DXCC from the call: ' . json_encode($s));
    check(count(array_filter(stations_list($pdo), static fn($x) => $x['is_default'])) === 1, 'One default');
    try { station_delete($pdo, 3); throw new LogicException('Station with QSOs deleted'); } catch (InvalidArgumentException $e) {}
    station_save($pdo, $id, ['callsign' => 'VR2YYY', 'active' => false]);
    check(station_callsign($pdo) === 'BA1TEST', 'Switching off the default passes it on');
    station_delete($pdo, $id);
    try { station_save($pdo, null, ['callsign' => 'NOCALL']); throw new LogicException('Bad call accepted'); } catch (InvalidArgumentException $e) {}
    try { station_save($pdo, null, ['callsign' => 'BA1ABC', 'gridsquare' => 'ZZ99']); throw new LogicException('Bad grid accepted'); } catch (InvalidArgumentException $e) {}
    echo "PASS: 旧库升级 — 表改名、日志编号、统一日志键、ADIF 格式、台站、权限名；再次执行无变化；台站增改删\n";
} finally {
    $admin->exec("DROP DATABASE IF EXISTS `$name`");
}
