<?php
declare(strict_types=1);
// LogBook editing: form checks, editor load, PATCH body with only the changed fields (seconds kept, mode / submode,
// Hz), scope errors, offline queue (merge, write-back, this site wins conflicts), delete guard (shipping record),
// online and offline deletes, adding QSOs (push at once, duplicate refused, queued while unreachable, pushed by the
// replay), edits / deletes of QSOs not yet in Wavelog, statistics, export rows, DXCC of added / imported QSOs, and the
// QSO map's grid squares.
// Fake Wavelog API + isolated databases.
function edit_check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function app_config(): array { return ['app' => ['admin_token' => 'fixture'], 'db' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => 'qsl_edit_fixture'], 'wavelog' => ['base_url' => 'https://wavelog.example/index.php/api/v2']]; }
$suffix = bin2hex(random_bytes(5)); $localName = 'qsl_edit_local_' . $suffix; $remoteName = 'qsl_edit_remote_' . $suffix;
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, $opts);
require __DIR__ . '/../backend/lib/schema.php';
require __DIR__ . '/../backend/lib/business-audit.php';
require __DIR__ . '/../backend/lib/qso-log-edit.php';
require __DIR__ . '/../backend/lib/qso-log-report.php';
require __DIR__ . '/../backend/lib/dxcc.php';
require __DIR__ . '/../backend/lib/qso-map.php';
$refused = static function (callable $run, string $needle): void {
    try { $run(); } catch (InvalidArgumentException $e) { edit_check(str_contains($e->getMessage(), $needle), "Expected '$needle', got: " . $e->getMessage()); return; }
    throw new RuntimeException("Accepted, expected refusal '$needle'");
};
try {
    $admin->exec("CREATE DATABASE `$localName` CHARACTER SET utf8mb4"); $admin->exec("CREATE DATABASE `$remoteName` CHARACTER SET utf8mb4");
    $local = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$localName;charset=utf8mb4", $user, $pass, $opts); ensure_qsl_schema($local, dirname(__DIR__));
    $remote = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$remoteName;charset=utf8mb4", $user, $pass, $opts);
    $remote->exec('CREATE TABLE TABLE_HRD_CONTACTS_V01 (COL_PRIMARY_KEY BIGINT AUTO_INCREMENT PRIMARY KEY, station_id INT, COL_CALL VARCHAR(32), COL_TIME_ON DATETIME, COL_BAND VARCHAR(10), COL_MODE VARCHAR(20), COL_SUBMODE VARCHAR(20),
        COL_FREQ BIGINT NULL, COL_FREQ_RX BIGINT NULL, COL_RST_SENT VARCHAR(10), COL_RST_RCVD VARCHAR(10), COL_GRIDSQUARE VARCHAR(12), COL_QSL_SENT VARCHAR(2), COL_QSLSDATE DATETIME NULL, COL_QSL_RCVD VARCHAR(2),
        COL_QSLRDATE DATETIME NULL, COL_EQSL_QSL_RCVD VARCHAR(2), COL_EQSL_QSLRDATE DATETIME NULL, COL_NAME VARCHAR(64), COL_QTH VARCHAR(64), COL_COMMENT TEXT, COL_NOTES TEXT, COL_TX_PWR DECIMAL(10,3) NULL,
        COL_DXCC INT NULL, COL_COUNTRY VARCHAR(64), COL_LOTW_QSL_RCVD VARCHAR(2), COL_STATION_CALLSIGN VARCHAR(32))');
    $remote->exec("INSERT INTO TABLE_HRD_CONTACTS_V01 (station_id,COL_CALL,COL_TIME_ON,COL_BAND,COL_MODE,COL_SUBMODE,COL_FREQ,COL_RST_SENT,COL_RST_RCVD,COL_NAME,COL_DXCC,COL_COUNTRY,COL_LOTW_QSL_RCVD,COL_QSL_RCVD,COL_STATION_CALLSIGN) VALUES
        (1,'JA1AAA','2026-02-01 10:00:30','20m','SSB','',14200000,'59','57','Taro',339,'Japan','Y','N','BA1TEST'),
        (1,'K1BBB','2026-02-02 11:00:00','40m','MFSK','FT4',7047500,'-05','-10','',291,'United States','N','Y','BA1TEST'),
        (2,'DL1CCC','2026-02-03 12:00:00','15m','CW','',21030000,'599','599','',230,'Germany','N','N','BA1TEST'),
        (1,'VK2DDD','2026-02-04 13:00:00','10m','SSB','',28400000,'59','59','',150,'Australia','N','N','BA1TEST')");
    [$a, $b, $c, $d] = array_map('intval', $remote->query('SELECT COL_PRIMARY_KEY FROM TABLE_HRD_CONTACTS_V01 ORDER BY COL_PRIMARY_KEY')->fetchAll(PDO::FETCH_COLUMN));
    $bridge = ['enabled' => true, 'station_ids' => [1, 2], 'database' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $remoteName, 'username' => $user, 'password' => $pass]];
    qso_log_pull($local, $remote, $bridge);
    $online = static fn() => $remote;
    $offline = static function (): PDO { throw new PDOException('SQLSTATE[HY000] [2002] Connection refused'); };

    // Fake Wavelog API v2: PATCH writes the given fields, DELETE removes the row; 'mode' switches to refusals or no answer.
    $calls = []; $apiMode = 'ok';
    $api = function (string $method, string $path, ?array $body) use ($remote, &$calls, &$apiMode) {
        $calls[] = [$method, $path, $body];
        if ($apiMode === 'down') throw new RuntimeException('WAVELOG_UNREACHABLE');
        if ($apiMode === 'forbidden') return [403, ['error' => ['code' => 'insufficient_scope', 'message' => 'qso:write']]];
        $id = (int) substr($path, 5);
        if ($method === 'DELETE') { $remote->prepare('DELETE FROM TABLE_HRD_CONTACTS_V01 WHERE COL_PRIMARY_KEY=?')->execute([$id]); return [204, null]; }
        $map = ['call' => 'COL_CALL', 'band' => 'COL_BAND', 'freq' => 'COL_FREQ', 'freq_rx' => 'COL_FREQ_RX', 'rst_sent' => 'COL_RST_SENT', 'rst_rcvd' => 'COL_RST_RCVD', 'gridsquare' => 'COL_GRIDSQUARE',
            'name' => 'COL_NAME', 'qth' => 'COL_QTH', 'comment' => 'COL_COMMENT', 'notes' => 'COL_NOTES', 'tx_pwr' => 'COL_TX_PWR', 'station_profile_id' => 'station_id'];
        foreach ($body as $key => $value) {
            if (isset($map[$key])) $remote->prepare("UPDATE TABLE_HRD_CONTACTS_V01 SET {$map[$key]}=? WHERE COL_PRIMARY_KEY=?")->execute([$value, $id]);
            if ($key === 'mode') { [$mode, $sub] = in_array($value, ['FT4', 'FT8'], true) ? ($value === 'FT8' ? ['FT8', ''] : ['MFSK', 'FT4']) : [$value, '']; $remote->prepare('UPDATE TABLE_HRD_CONTACTS_V01 SET COL_MODE=?,COL_SUBMODE=? WHERE COL_PRIMARY_KEY=?')->execute([$mode, $sub, $id]); }
        }
        if (isset($body['qso_date'])) $remote->prepare('UPDATE TABLE_HRD_CONTACTS_V01 SET COL_TIME_ON=? WHERE COL_PRIMARY_KEY=?')->execute([$body['qso_date'] . ' ' . implode(':', str_split(str_pad($body['time_on'], 6, '0'), 2)), $id]);
        return [200, ['data' => ['id' => $id]]];
    };
    $post = function (string $path, array $body) use ($remote, &$calls, &$apiMode) {
        $calls[] = ['POST', $path, $body];
        if ($apiMode === 'down') throw new RuntimeException('WAVELOG_UNREACHABLE');
        $ins = $remote->prepare('INSERT INTO TABLE_HRD_CONTACTS_V01 (station_id,COL_CALL,COL_TIME_ON,COL_BAND,COL_MODE,COL_FREQ,COL_NAME,COL_DXCC) VALUES (?,?,?,?,?,?,?,?)');
        foreach ($body['qsos'] as $q) $ins->execute([$body['station_profile_id'], $q['call'], $q['qso_date'] . ' ' . $q['time_on'], $q['band'], $q['mode'], $q['freq'] ?? null, $q['name'] ?? null, $q['dxcc'] ?? null]);
        return [201, ['data' => ['imported' => count($body['qsos'])]]];
    };
    $form = static fn(array $f) => $f + ['station_id' => 1, 'call' => 'JA1AAA', 'time_on' => '2026-02-01 10:00:30', 'band' => '20m', 'freq_mhz' => '14.2', 'mode' => 'SSB', 'submode' => '',
        'rst_sent' => '59', 'rst_rcvd' => '57', 'gridsquare' => '', 'tx_pwr' => '', 'name' => 'Taro', 'qth' => '', 'comment' => '', 'notes' => ''];

    // ---- Form checks
    $refused(fn() => qso_edit_input($form(['call' => 'JA 1']), [1, 2]), '呼号');
    $refused(fn() => qso_edit_input($form(['time_on' => gmdate('Y-m-d H:i', time() + 3 * 86400)]), [1, 2]), '通联时间');
    $refused(fn() => qso_edit_input($form(['gridsquare' => 'ZZ99']), [1, 2]), '网格');
    $refused(fn() => qso_edit_input($form(['station_id' => 9]), [1, 2]), '台站');
    $refused(fn() => qso_edit_input($form(['band' => '', 'freq_mhz' => '']), [1, 2]), '波段');
    $refused(fn() => qso_edit_input($form(['freq_mhz' => 'abc']), [1, 2]), 'MHz');
    $q = qso_edit_input($form(['band' => '', 'freq_mhz' => '14.074', 'call' => 'ja1aaa', 'time_on' => '2026-02-01T10:00', 'gridsquare' => 'pm95vq', 'tx_pwr' => '100.0']), [1, 2]);
    edit_check($q['band'] === '20m' && $q['freq_hz'] === 14074000 && $q['call'] === 'JA1AAA' && $q['time_on'] === '2026-02-01 10:00:00' && $q['gridsquare'] === 'PM95VQ' && $q['tx_pwr'] === '100', 'Band from frequency, Hz, upper case, minutes -> seconds: ' . json_encode($q));

    // ---- Editor load
    $loaded = qso_edit_load($local, $online, $bridge, 'r' . $a);
    edit_check($loaded['live'] && $loaded['origin'] === 'wavelog' && $loaded['fields']['name'] === 'Taro' && $loaded['fields']['time_on'] === '2026-02-01 10:00:30' && $loaded['fields']['freq_hz'] === 14200000 && $loaded['links'] === [], 'Load from Wavelog');
    $loaded = qso_edit_load($local, $offline, $bridge, 'r' . $a);
    edit_check(!$loaded['live'] && $loaded['fields']['name'] === 'Taro', 'Load falls back to the local log while Wavelog is unreachable');
    $refused(fn() => qso_edit_load($local, $online, $bridge, 'x1'), '编号');
    $refused(fn() => qso_edit_load($local, $online, $bridge, 'r999999'), '找不到');

    // ---- Online edit: only changed fields; seconds kept when the minute is unchanged
    $r = qso_edit_update($local, $online, $bridge, 'r' . $a, $form(['name' => 'Taro Yamada', 'rst_rcvd' => '55']), $api);
    edit_check($r['state'] === 'saved' && $calls[0][0] === 'PATCH' && $calls[0][1] === '/qso/' . $a && $calls[0][2] === ['rst_rcvd' => '55', 'name' => 'Taro Yamada'], 'PATCH carries only changed fields: ' . json_encode($calls));
    edit_check($local->query("SELECT JSON_UNQUOTE(JSON_EXTRACT(raw,'$.COL_NAME')) FROM qsl_log_qsos WHERE remote_id=$a")->fetchColumn() === 'Taro Yamada' && $local->query("SELECT rst_rcvd FROM qsl_log_qsos WHERE remote_id=$a")->fetchColumn() === '55', 'Local log refreshed from Wavelog');
    $calls = [];
    edit_check(qso_edit_update($local, $online, $bridge, 'r' . $a, $form(['name' => 'Taro Yamada', 'rst_rcvd' => '55']), $api)['state'] === 'unchanged' && !$calls, 'Nothing changed -> no request');
    qso_edit_update($local, $online, $bridge, 'r' . $a, $form(['name' => 'Taro Yamada', 'rst_rcvd' => '55', 'time_on' => '2026-02-01 10:05']), $api);
    edit_check($calls[0][2] === ['qso_date' => '2026-02-01', 'time_on' => '100500'], 'Date and time sent together: ' . json_encode($calls[0][2]));
    edit_check($remote->query("SELECT COL_TIME_ON FROM TABLE_HRD_CONTACTS_V01 WHERE COL_PRIMARY_KEY=$a")->fetchColumn() === '2026-02-01 10:05:00', 'Time written');
    $calls = [];
    qso_edit_update($local, $online, $bridge, 'r' . $b, ['station_id' => 1, 'call' => 'K1BBB', 'time_on' => '2026-02-02 11:00:00', 'band' => '40m', 'freq_mhz' => '7.074', 'mode' => 'MFSK', 'submode' => 'FT8', 'rst_sent' => '-05', 'rst_rcvd' => '-10'], $api);
    edit_check($calls[0][2] === ['mode' => 'FT8', 'freq' => 7074000], 'Submode sent as mode, frequency in Hz: ' . json_encode($calls[0][2]));
    $apiMode = 'forbidden';
    $refused(fn() => qso_edit_update($local, $online, $bridge, 'r' . $a, $form(['name' => 'X']), $api), 'qso:write');
    $refused(fn() => qso_edit_delete($local, $online, $bridge, 'r' . $c, $api), 'qso:delete');
    $apiMode = 'ok';

    // ---- Offline edits: kept locally, merged, written back before the pull
    $calls = [];
    $r = qso_edit_update($local, $offline, $bridge, 'r' . $a, $form(['name' => 'Offline 1', 'rst_rcvd' => '55', 'time_on' => '2026-02-01 10:05']), $api);
    edit_check($r['state'] === 'queued' && !$calls && $local->query("SELECT JSON_UNQUOTE(JSON_EXTRACT(raw,'$.COL_NAME')) FROM qsl_log_qsos WHERE remote_id=$a")->fetchColumn() === 'Offline 1', 'Unreachable -> queued, local log shows it');
    qso_edit_update($local, $offline, $bridge, 'r' . $a, $form(['name' => 'Offline 2', 'qth' => 'Tokyo', 'rst_rcvd' => '55', 'time_on' => '2026-02-01 10:05']), $api);
    $queue = $local->query("SELECT * FROM qsl_log_edit_queue WHERE remote_id=$a AND state='pending'")->fetchAll();
    edit_check(count($queue) === 1 && json_decode($queue[0]['base'], true) === ['name' => 'Taro Yamada', 'qth' => ''] && json_decode($queue[0]['changes'], true) === ['name' => 'Offline 2', 'qth' => 'Tokyo'], 'One entry per QSO, first base kept: ' . json_encode($queue));
    $apiMode = 'down'; $calls = [];
    $r = qso_edit_update($local, $online, $bridge, 'r' . $d, ['station_id' => 1, 'call' => 'VK2DDD', 'time_on' => '2026-02-04 13:00:00', 'band' => '10m', 'freq_mhz' => '28.4', 'mode' => 'SSB', 'rst_sent' => '59', 'rst_rcvd' => '59', 'comment' => 'via API down'], $api);
    edit_check($r['state'] === 'queued' && count($calls) === 1, 'Database reachable but API not -> queued too');
    $apiMode = 'ok'; $calls = [];
    $stats = qso_log_replay_edits($local, $remote, $bridge, $api, $post);
    edit_check($stats === ['applied' => 2, 'discarded' => 0] && $remote->query("SELECT COL_NAME FROM TABLE_HRD_CONTACTS_V01 WHERE COL_PRIMARY_KEY=$a")->fetchColumn() === 'Offline 2'
        && $remote->query("SELECT COL_QTH FROM TABLE_HRD_CONTACTS_V01 WHERE COL_PRIMARY_KEY=$a")->fetchColumn() === 'Tokyo', 'Replay writes the merged change: ' . json_encode([$stats, $calls]));
    edit_check($calls[0][2] === ['name' => 'Offline 2', 'qth' => 'Tokyo'], 'Replay PATCH holds only the queued fields');
    // conflict: changed in Wavelog meanwhile -> this site wins
    qso_edit_update($local, $offline, $bridge, 'r' . $a, $form(['name' => 'Mine', 'qth' => 'Tokyo', 'rst_rcvd' => '55', 'time_on' => '2026-02-01 10:05']), $api);
    $remote->exec("UPDATE TABLE_HRD_CONTACTS_V01 SET COL_NAME='Theirs' WHERE COL_PRIMARY_KEY=$a");
    $calls = [];
    $stats = qso_log_replay_edits($local, $remote, $bridge, $api, $post);
    edit_check($stats === ['applied' => 1, 'discarded' => 0] && $calls && $remote->query("SELECT COL_NAME FROM TABLE_HRD_CONTACTS_V01 WHERE COL_PRIMARY_KEY=$a")->fetchColumn() === 'Mine', 'Conflict -> this site\'s change written over Wavelog\'s: ' . json_encode([$stats, $calls]));
    edit_check((int) $local->query("SELECT COUNT(*) FROM qsl_business_audit WHERE action='qso_edit_discarded'")->fetchColumn() === 0, 'Nothing discarded');
    $counts = qso_edit_counts($local, $bridge);
    edit_check($counts === ['edit_pending' => 0, 'edit_discarded' => 0] && count(qso_edit_queue_list($local, $bridge)) === 0, 'Counts and list for the status bar');
    // an online edit replaces what was queued
    qso_edit_update($local, $offline, $bridge, 'r' . $b, ['station_id' => 1, 'call' => 'K1BBB', 'time_on' => '2026-02-02 11:00:00', 'band' => '40m', 'freq_mhz' => '7.074', 'mode' => 'FT8', 'rst_sent' => '-05', 'rst_rcvd' => '-12'], $api);
    qso_edit_update($local, $online, $bridge, 'r' . $b, ['station_id' => 1, 'call' => 'K1BBB', 'time_on' => '2026-02-02 11:00:00', 'band' => '40m', 'freq_mhz' => '7.074', 'mode' => 'FT8', 'rst_sent' => '-05', 'rst_rcvd' => '-15'], $api);
    edit_check((int) $local->query("SELECT COUNT(*) FROM qsl_log_edit_queue WHERE remote_id=$b AND state='pending'")->fetchColumn() === 0, 'Online edit supersedes the queued one');

    // ---- Deletes
    $local->prepare('INSERT INTO qsl_cards (record_no,call_sign,sent_date,address,status,public_token) VALUES (?,?,?,?,?,?)')->execute(['T-1', 'VK2DDD', '2026-02-05', 'x', 'sent', bin2hex(random_bytes(8))]);
    $cardId = (int) $local->lastInsertId();
    $local->prepare('INSERT INTO wavelog_qsos (source,qso_id,call_sign,payload) VALUES (?,?,?,?)')->execute([wavelog_source(), $d, 'VK2DDD', '{}']);
    $local->prepare('INSERT INTO qsl_wavelog_links (card_id,source,qso_id) VALUES (?,?,?)')->execute([$cardId, wavelog_source(), $d]);
    $refused(fn() => qso_edit_delete($local, $online, $bridge, 'r' . $d, $api), '寄送记录');
    edit_check(qso_edit_load($local, $online, $bridge, 'r' . $d)['links']['card_id'] > 0, 'Editor shows the linked shipping record');
    $calls = [];
    $r = qso_edit_delete($local, $online, $bridge, 'r' . $c, $api);
    edit_check($r['state'] === 'deleted' && $calls[0][0] === 'DELETE' && (int) $remote->query("SELECT COUNT(*) FROM TABLE_HRD_CONTACTS_V01 WHERE COL_PRIMARY_KEY=$c")->fetchColumn() === 0
        && (int) $local->query("SELECT COUNT(*) FROM qsl_log_qsos WHERE remote_id=$c")->fetchColumn() === 0, 'Online delete removes it in Wavelog and here');
    $r = qso_edit_delete($local, $offline, $bridge, 'r' . $b, $api);
    edit_check($r['state'] === 'queued' && (int) $local->query("SELECT COUNT(*) FROM qsl_log_qsos WHERE remote_id=$b")->fetchColumn() === 0, 'Offline delete: gone here, queued');
    $stats = qso_log_replay_edits($local, $remote, $bridge, $api, $post);
    edit_check($stats['applied'] === 1 && (int) $remote->query("SELECT COUNT(*) FROM TABLE_HRD_CONTACTS_V01 WHERE COL_PRIMARY_KEY=$b")->fetchColumn() === 0, 'Queued delete written back');
    qso_edit_delete($local, $offline, $bridge, 'r' . $a, $api);
    $remote->exec("UPDATE TABLE_HRD_CONTACTS_V01 SET COL_CALL='JA1ZZZ' WHERE COL_PRIMARY_KEY=$a");
    $stats = qso_log_replay_edits($local, $remote, $bridge, $api, $post);
    edit_check($stats['applied'] === 1 && (int) $remote->query("SELECT COUNT(*) FROM TABLE_HRD_CONTACTS_V01 WHERE COL_PRIMARY_KEY=$a")->fetchColumn() === 0, 'Queued delete of a QSO changed in Wavelog -> this site wins, deleted there too');
    qso_log_pull($local, $remote, $bridge);
    edit_check((int) $local->query("SELECT COUNT(*) FROM qsl_log_qsos WHERE remote_id=$a AND sync_state<>'remote_deleted'")->fetchColumn() === 0, 'The next pull does not bring it back');

    // ---- Adding QSOs
    $calls = [];
    $new = ['station_id' => 1, 'call' => 'BV2EEE', 'time_on' => '2026-03-01 08:00', 'band' => '', 'freq_mhz' => '21.074', 'mode' => 'FT8', 'rst_sent' => '-08', 'rst_rcvd' => '-11', 'name' => 'Lin', 'gridsquare' => 'PL05'];
    $r = qso_edit_create($local, $online, $bridge, $new, $post);
    $eee = (int) $remote->query("SELECT COL_PRIMARY_KEY FROM TABLE_HRD_CONTACTS_V01 WHERE COL_CALL='BV2EEE'")->fetchColumn();
    edit_check($r['state'] === 'saved' && $r['ref'] === 'r' . $eee && $calls[0][2]['qsos'][0]['freq'] === '21074000' && $calls[0][2]['qsos'][0]['name'] === 'Lin', 'Added and pushed at once: ' . json_encode([$r, $calls]));
    edit_check((int) $local->query("SELECT COUNT(*) FROM qsl_log_edit_queue WHERE kind='create' AND state='applied'")->fetchColumn() === 1, 'Queue entry settled');
    $refused(fn() => qso_edit_create($local, $online, $bridge, ['time_on' => '2026-03-01 08:30'] + $new, $post), '不会重复添加');
    $r = qso_edit_create($local, $offline, $bridge, ['call' => 'HL1FFF', 'time_on' => '2026-03-02 09:00'] + $new, $post);
    edit_check($r['state'] === 'queued' && str_starts_with($r['ref'], 'l'), 'Wavelog unreachable -> kept here, queued');
    $fff = (int) substr($r['ref'], 1);
    $r2 = qso_edit_update($local, $offline, $bridge, 'l' . $fff, ['call' => 'HL1FFF', 'time_on' => '2026-03-02 09:00', 'comment' => '本地修改'] + $new, $api);
    edit_check($r2['state'] === 'saved' && str_contains((string) $local->query("SELECT raw FROM qsl_log_qsos WHERE id=$fff")->fetchColumn(), '本地修改'), 'A QSO not in Wavelog yet is edited locally');
    $loaded = qso_edit_load($local, $offline, $bridge, 'l' . $fff);
    edit_check($loaded['origin'] === 'local' && $loaded['fields']['comment'] === '本地修改' && $loaded['fields']['freq_hz'] === 21074000, 'Local QSO loads with its details');
    $calls = [];
    $stats = qso_log_replay_edits($local, $remote, $bridge, $api, $post);
    edit_check($stats['applied'] === 1 && (int) $remote->query("SELECT COUNT(*) FROM TABLE_HRD_CONTACTS_V01 WHERE COL_CALL='HL1FFF'")->fetchColumn() === 1 && $calls[0][2]['qsos'][0]['comment'] === '本地修改', 'Replay pushes the queued new QSO with its edit');
    $r = qso_edit_create($local, $offline, $bridge, ['call' => 'UA9GGG', 'time_on' => '2026-03-03 10:00'] + $new, $post);
    $ggg = substr($r['ref'], 1);
    edit_check(qso_edit_delete($local, $offline, $bridge, 'l' . $ggg, $api)['state'] === 'deleted' && (int) $local->query("SELECT COUNT(*) FROM qsl_log_qsos WHERE id=$ggg")->fetchColumn() === 0
        && $local->query("SELECT state FROM qsl_log_edit_queue WHERE local_id=$ggg")->fetchColumn() === 'discarded', 'Deleting a QSO before its push drops the queued push');
    $apiMode = 'forbidden';
    $failPost = fn($path, $body) => [403, ['error' => ['message' => 'qso:write']]];
    $r = qso_edit_create($local, $online, $bridge, ['call' => 'ZL1HHH', 'time_on' => '2026-03-04 10:00'] + $new, $failPost);
    edit_check($r['state'] === 'failed' && str_contains($r['error'], 'qso:write') && $local->query("SELECT state FROM qsl_log_edit_queue WHERE kind='create' ORDER BY id DESC LIMIT 1")->fetchColumn() === 'discarded', 'Refused push -> failed with reason (manual push stays possible)');
    $apiMode = 'ok';
    edit_check((int) $local->query("SELECT COUNT(*) FROM qsl_business_audit WHERE action IN ('qso_create','qso_edit','qso_delete')")->fetchColumn() >= 8, 'Changes audited');

    // ---- Statistics, export rows, DXCC of an added / imported QSO
    qso_log_pull($local, $remote, $bridge);
    qso_log_import_adif($local, $bridge, adif_document([['CALL' => 'JD1III', 'QSO_DATE' => '20260305', 'TIME_ON' => '1100', 'BAND' => '20m', 'MODE' => 'SSB', 'DXCC' => '177', 'LOTW_QSL_RCVD' => 'Y']]), 1, true);
    $s = qso_log_stats($local, $bridge, [], '', fn() => [['adif' => 339, 'name' => 'JAPAN', 'prefix' => 'JA', 'cont' => 'AS'], ['adif' => 177, 'name' => 'MINAMI TORISHIMA', 'prefix' => 'JD/M', 'cont' => 'OC']]);
    $bands = array_column($s['bands'], 'count', 'key');
    // (the QSO deleted while offline is gone from both sides now: this site's delete won over the change in Wavelog)
    edit_check($s['totals']['qsos'] === 5 && $s['totals']['local_only'] === 2 && $bands['20m'] === 1 && $s['totals']['dxcc_worked'] === 2 && $s['totals']['lotw_rcvd'] === 1, 'Totals and bands: ' . json_encode([$s['totals'], $bands]));
    $continents = array_column($s['continents'], 'count', 'key'); ksort($continents);
    edit_check($continents === ['OC' => 1] && $s['dxcc'][0]['count'] === 1 && count($s['hours']) > 0, 'Continents from entity list: ' . json_encode([$s['continents'], $s['dxcc'], $s['hours']]));
    $s = qso_log_stats($local, $bridge, ['qso_since' => '2026-03-01', 'qso_until' => '2026-03-02'], '');
    edit_check($s['totals']['qsos'] === 2, 'Stats follow the time filter');
    $rows = qso_log_rows($local, $bridge, [], 'BV2', 0, 100);
    edit_check($rows['total'] === 1 && $rows['rows'][0]['name'] === 'Lin' && $rows['rows'][0]['freq_hz'] === 21074000 && !$rows['rows'][0]['pending'], 'Export rows with details: ' . json_encode($rows['rows']));
    $rows = qso_log_rows($local, $bridge, [], '', 0, 2);
    edit_check(count($rows['rows']) === 2 && $rows['has_more'] && $rows['rows'][0]['time_on'] >= $rows['rows'][1]['time_on'], 'Paged, newest first');
    $worked = dxcc_worked($local, null, $bridge)['worked'];
    edit_check(isset($worked[177]) && $worked[177]['confirmed'] === 1, 'DXCC map counts an imported QSO (ADIF DXCC / LoTW)');

    // ---- QSO map: 4-character squares only (a full grid is never sent), counts, confirmations, filters
    qso_log_import_adif($local, $bridge, adif_document([
        ['CALL' => 'JA1MAP', 'QSO_DATE' => '20260310', 'TIME_ON' => '0100', 'BAND' => '20m', 'MODE' => 'FT8', 'GRIDSQUARE' => 'pm95ab', 'QSL_RCVD' => 'Y'],
        ['CALL' => 'JA1MAP', 'QSO_DATE' => '20260311', 'TIME_ON' => '0100', 'BAND' => '40m', 'MODE' => 'FT8', 'GRIDSQUARE' => 'PM95CD'],
        ['CALL' => 'JA2MAP', 'QSO_DATE' => '20260312', 'TIME_ON' => '0100', 'BAND' => '20m', 'MODE' => 'CW', 'GRIDSQUARE' => 'PM95'],
        ['CALL' => 'XX1BAD', 'QSO_DATE' => '20260313', 'TIME_ON' => '0100', 'BAND' => '20m', 'MODE' => 'CW', 'GRIDSQUARE' => 'ZZ99'],
        ['CALL' => 'XX2BAD', 'QSO_DATE' => '20260314', 'TIME_ON' => '0100', 'BAND' => '20m', 'MODE' => 'CW', 'GRIDSQUARE' => 'P'],
    ]), 1, true);
    $m = qso_map_data($local, $bridge, [], '');
    $square = static fn(array $m, string $grid) => array_values(array_filter($m['squares'], fn($q) => $q['grid'] === $grid))[0] ?? null;
    $pm95 = $square($m, 'PM95');
    edit_check($pm95 && $pm95['qsos'] === 3 && $pm95['calls'] === 2 && $pm95['confirmed'] === 1 && $pm95['bands'] === ['20m', '40m'] && $pm95['call_list'] === ['JA1MAP', 'JA2MAP']
        && str_starts_with((string) $pm95['last'], '2026-03-12'), 'QSO map square: ' . json_encode($pm95));
    $grids = array_column($m['squares'], 'grid');
    edit_check(!array_filter($grids, fn($g) => !preg_match('/^[A-R]{2}\d{2}$/D', $g)) && stripos(json_encode($m), 'PM95AB') === false && stripos(json_encode($m), 'PM95CD') === false, 'Only valid 4-character squares: ' . json_encode($grids));
    edit_check($m['total'] === 10 && $m['located'] === array_sum(array_column($m['squares'], 'qsos')) && !$m['truncated'], 'Totals: ' . json_encode([$m['total'], $m['located']]));
    edit_check(in_array('40m', $m['bands'], true) && in_array('FT8', $m['modes'], true) && $m['squares'][0]['qsos'] >= $m['squares'][count($m['squares']) - 1]['qsos'], 'Choices and order: ' . json_encode([$m['bands'], $m['modes']]));
    edit_check($square(qso_map_data($local, $bridge, ['band' => '40m'], ''), 'PM95')['qsos'] === 1 && $square(qso_map_data($local, $bridge, [], 'JA2'), 'PM95')['qsos'] === 1
        && $square(qso_map_data($local, $bridge, ['qso_since' => '2026-03-11', 'qso_until' => '2026-03-11'], ''), 'PM95')['qsos'] === 1, 'Map follows band / call / time filters');

    echo "PASS: LogBook editing — form checks, editor load (Wavelog or local copy), PATCH with only changed fields (seconds kept, date+time together, submode as mode, Hz), scope errors, offline queue (merge, write-back, Wavelog wins, superseded by online edit), delete guard, online / queued deletes (and conflict), adding QSOs (pushed at once, duplicate refused, queued and pushed by the replay, refused push), local-only edit / delete, audit, statistics, export rows, DXCC of imported QSOs, QSO map squares and filters. Fake API + isolated DBs.\n";
} finally {
    foreach ([$localName, $remoteName] as $db) { try { $admin->exec("DROP DATABASE IF EXISTS `$db`"); } catch (Throwable $e) {} }
}
