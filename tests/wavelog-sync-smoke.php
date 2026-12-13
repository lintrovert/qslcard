<?php
declare(strict_types=1);
// Local-first Wavelog sync (backend/lib/wavelog-sync.php): readiness, run claim (one runner, interval), the cheap
// change check (nothing changed -> no pull; only new rows -> quick pull of those; changed or removed rows -> full pull),
// new local QSOs written to Wavelog by the run, busy lock, errors kept in the run state, version bumps.
// Fake Wavelog database + fake API, isolated databases; the run-state files are removed afterwards.
function sync_check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$suffix = bin2hex(random_bytes(5)); $localName = 'qsl_sync_local_' . $suffix; $remoteName = 'qsl_sync_remote_' . $suffix;
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$GLOBALS['sync_test_db'] = ['host' => '127.0.0.1', 'port' => 3306, 'database' => $localName, 'username' => $user, 'password' => $pass, 'charset' => 'utf8mb4'];
function app_config(): array { return ['app' => ['admin_token' => 'fixture'], 'db' => $GLOBALS['sync_test_db'], 'wavelog' => ['url' => 'https://wavelog.test', 'api_key' => 'k']]; }
function db(): PDO { return $GLOBALS['sync_test_local']; }
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, $opts);
require __DIR__ . '/../backend/lib/schema.php';
require __DIR__ . '/../backend/lib/business-audit.php';
require __DIR__ . '/../backend/lib/qso-log-push.php';
require __DIR__ . '/../backend/lib/wavelog-sync.php';
$paths = [];
try {
    $admin->exec("CREATE DATABASE `$localName` CHARACTER SET utf8mb4"); $admin->exec("CREATE DATABASE `$remoteName` CHARACTER SET utf8mb4");
    $local = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$localName;charset=utf8mb4", $user, $pass, $opts); ensure_qsl_schema($local, dirname(__DIR__));
    $GLOBALS['sync_test_local'] = $local;
    $remote = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$remoteName;charset=utf8mb4", $user, $pass, $opts);
    $remote->exec('CREATE TABLE TABLE_HRD_CONTACTS_V01 (COL_PRIMARY_KEY BIGINT AUTO_INCREMENT PRIMARY KEY, station_id INT, COL_CALL VARCHAR(32), COL_TIME_ON DATETIME, COL_BAND VARCHAR(10), COL_MODE VARCHAR(20), COL_SUBMODE VARCHAR(20), COL_FREQ BIGINT, COL_FREQ_RX BIGINT,
        COL_RST_SENT VARCHAR(10), COL_RST_RCVD VARCHAR(10), COL_GRIDSQUARE VARCHAR(12), COL_QSL_SENT VARCHAR(2), COL_QSLSDATE DATETIME NULL, COL_QSL_RCVD VARCHAR(2), COL_QSLRDATE DATETIME NULL, COL_EQSL_QSL_RCVD VARCHAR(2), COL_EQSL_QSLRDATE DATETIME NULL, COL_NAME VARCHAR(64), COL_COMMENT TEXT)');
    $remote->exec("INSERT INTO TABLE_HRD_CONTACTS_V01 (station_id,COL_CALL,COL_TIME_ON,COL_BAND,COL_MODE,COL_FREQ) VALUES (1,'JA1AAA','2026-01-05 08:00:00','20m','SSB',14200000),(1,'BV2BBB','2026-01-06 09:00:00','15m','CW',21030000),(2,'K1CCC','2026-01-07 10:00:00','40m','FT8',7074000),(3,'OTHER','2026-01-07 11:00:00','40m','FT8',7074000)");
    $bridge = ['enabled' => true, 'station_ids' => [1, 2], 'database' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $remoteName, 'username' => $user, 'password' => $pass]];
    $paths[] = wavelog_sync_path($bridge);
    // one run record per scope: mark it, and a pull overwrites the mark
    $mark = static function () use ($local) { $local->exec("UPDATE qsl_log_sync_runs SET status='marked'"); };
    $pulled = static fn() => $local->query('SELECT status FROM qsl_log_sync_runs')->fetchColumn() !== 'marked';
    $mirror = static fn(string $where = '1') => (int) $local->query("SELECT COUNT(*) FROM qsl_log_qsos WHERE $where")->fetchColumn();

    // ---- readiness and claim
    sync_check(wavelog_sync_ready($bridge) && !wavelog_sync_ready(['station_ids' => []] + $bridge) && !wavelog_sync_ready(['enabled' => false] + $bridge), 'Ready only with the bridge, stations and a database');
    sync_check(wavelog_sync_claim($bridge, WAVELOG_SYNC_INTERVAL) && !wavelog_sync_claim($bridge, WAVELOG_SYNC_INTERVAL), 'One claim per interval');
    sync_check(!wavelog_sync_claim($bridge, WAVELOG_SYNC_FORCED), 'A running (claimed, not done) run is never claimed twice');

    // ---- first run: full pull of the authorised stations
    $r = wavelog_sync_run($bridge, false);
    sync_check($r['changed'] && !$r['busy'] && $r['error'] === '' && $r['version'] === 1, 'First run changes and bumps the version: ' . json_encode($r));
    sync_check($mirror("sync_state='synced'") === 3 && $mirror("call_sign='OTHER'") === 0, 'Pulled the three QSOs of stations 1 and 2 only');
    $state = wavelog_sync_state($bridge);
    sync_check($state['top'] > 0 && $state['signature']['n'] === 3 && $state['done_at'] >= $state['claimed_at'] && $state['full_at'] > 0, 'State keeps the signature: ' . json_encode($state));
    sync_check(!wavelog_sync_claim($bridge, WAVELOG_SYNC_INTERVAL) && !wavelog_sync_claim($bridge, WAVELOG_SYNC_FORCED), 'Done but too recent: not due');
    $due = static function () use ($bridge) { wavelog_sync_state($bridge, static function (array $s) { $s['claimed_at'] -= 3600; $s['done_at'] -= 3600; return $s; }); };
    $due(); sync_check(wavelog_sync_claim($bridge, WAVELOG_SYNC_INTERVAL), 'Due again after the interval');

    // ---- nothing changed: no pull at all
    $mark();
    $r = wavelog_sync_run($bridge, false);
    sync_check(!$r['changed'] && $r['version'] === 1 && !$pulled(), 'Unchanged Wavelog: no pull, same version: ' . json_encode($r));

    // ---- a new QSO in Wavelog: quick pull of the new rows only
    $mark();
    $remote->exec("INSERT INTO TABLE_HRD_CONTACTS_V01 (station_id,COL_CALL,COL_TIME_ON,COL_BAND,COL_MODE,COL_FREQ) VALUES (2,'DL4DDD','2026-01-08 12:00:00','20m','FT8',14074000)");
    $r = wavelog_sync_run($bridge, false);
    sync_check($r['changed'] && $r['version'] === 2 && $mirror("call_sign='DL4DDD' AND sync_state='synced'") === 1 && $pulled(), 'New row pulled, version up: ' . json_encode($r));
    $last = $local->query('SELECT * FROM qsl_log_sync_runs LIMIT 1')->fetch();
    sync_check((int) $last['inserted'] === 1 && (int) $last['updated'] === 0, 'Quick pull read only the new row: ' . json_encode($last));

    // ---- a QSO changed in Wavelog (a column outside the pulled ones too): full pull
    $remote->exec("UPDATE TABLE_HRD_CONTACTS_V01 SET COL_QSL_RCVD='Y',COL_QSLRDATE='2026-02-01' WHERE COL_CALL='JA1AAA'");
    $r = wavelog_sync_run($bridge, false);
    sync_check($r['changed'] && $local->query("SELECT qsl_rcvd FROM qsl_log_qsos WHERE call_sign='JA1AAA'")->fetchColumn() === 'Y', 'Changed row pulled: ' . json_encode($r));
    $remote->exec("UPDATE TABLE_HRD_CONTACTS_V01 SET COL_NAME='Taro' WHERE COL_CALL='JA1AAA'");
    $mark(); $r = wavelog_sync_run($bridge, false);
    sync_check($pulled(), 'A change in a checked column (name) is noticed too');

    // ---- a QSO removed in Wavelog: full pull flags it
    $remote->exec("DELETE FROM TABLE_HRD_CONTACTS_V01 WHERE COL_CALL='BV2BBB'");
    $r = wavelog_sync_run($bridge, false);
    sync_check($r['changed'] && $mirror("call_sign='BV2BBB' AND sync_state='remote_deleted'") === 1, 'Removed row flagged: ' . json_encode($r));

    // ---- a QSO added on this site: written to Wavelog by the run (no button)
    $adif = adif_document([['CALL' => 'VK2EEE', 'QSO_DATE' => '20260112', 'TIME_ON' => '0300', 'BAND' => '20m', 'MODE' => 'SSB', 'FREQ' => '14.250']]);
    sync_check(qso_log_import_adif($local, $bridge, $adif, 1, true)['new'] === 1 && $mirror("call_sign='VK2EEE' AND sync_state='pending_push'") === 1, 'Imported QSO waits for Wavelog');
    $calls = [];
    $fake = function ($path, $body) use ($remote, &$calls) {
        $calls[] = $body; $ins = $remote->prepare('INSERT INTO TABLE_HRD_CONTACTS_V01 (station_id,COL_CALL,COL_TIME_ON,COL_BAND,COL_MODE,COL_FREQ) VALUES (?,?,?,?,?,?)');
        foreach ($body['qsos'] as $q) $ins->execute([$body['station_profile_id'], $q['call'], $q['qso_date'] . ' ' . $q['time_on'], $q['band'], $q['mode'], $q['freq'] ?? null]);
        return [201, ['data' => ['parsed' => count($body['qsos']), 'imported' => count($body['qsos']), 'skipped' => 0, 'messages' => []]]];
    };
    $r = wavelog_sync_run($bridge, false, $fake);
    sync_check(count($calls) === 1 && $r['changed'] && $mirror("call_sign='VK2EEE' AND sync_state='synced' AND remote_id IS NOT NULL") === 1, 'Pending QSO written to Wavelog and linked: ' . json_encode([$r, $calls]));
    sync_check((int) $remote->query("SELECT COUNT(*) FROM TABLE_HRD_CONTACTS_V01 WHERE COL_CALL='VK2EEE'")->fetchColumn() === 1, 'Exactly one copy in Wavelog');
    $calls = []; wavelog_sync_run($bridge, false, $fake);
    sync_check($calls === [], 'Nothing pending: no API call');

    // ---- another run holds the log lock: this one steps aside without an error
    $other = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$localName;charset=utf8mb4", $user, $pass, $opts);
    $lock = $other->prepare('SELECT GET_LOCK(?,0)'); $lock->execute(['qsl-log-' . substr(qso_log_scope($bridge), 0, 48)]);
    $r = wavelog_sync_run($bridge, false);
    sync_check($r['busy'] && $r['error'] === '', 'Busy lock -> skipped quietly: ' . json_encode($r));
    $other->prepare('SELECT RELEASE_LOCK(?)')->execute(['qsl-log-' . substr(qso_log_scope($bridge), 0, 48)]);

    // ---- api/sync.php helper: runs when due, otherwise reports the current version at once
    $due(); $now = wavelog_sync_now($bridge, false);
    $version = wavelog_sync_state($bridge)['version'];
    sync_check($now['version'] === $version && $now['error'] === '' && $now['synced_at'] !== null, 'Sync now runs when due: ' . json_encode($now));
    $t = microtime(true); $again = wavelog_sync_now($bridge, false, true);
    sync_check(!$again['changed'] && $again['version'] === $version && microtime(true) - $t < 2, 'Not due and nothing running: answers at once');

    // ---- Wavelog unreachable: the problem is kept for the pages, the copy stays
    $broken = ['database' => ['database' => $remoteName . '_missing'] + $bridge['database']] + $bridge;
    $paths[] = wavelog_sync_path($broken);
    $r = wavelog_sync_run($broken, false);
    sync_check($r['error'] !== '' && !$r['changed'] && wavelog_sync_error($broken) === $r['error'], 'Error recorded: ' . json_encode($r));
    sync_check($mirror("sync_state='synced'") >= 3, 'This site\'s copy untouched by the failed run');
    echo "PASS: Wavelog sync — readiness, one claim per interval and never two runners, first full pull (authorised stations only), unchanged -> no pull, new rows -> quick pull of those only, changed (incl. checked columns) or removed rows -> full pull, local QSOs written to Wavelog by the run and linked, busy lock skipped quietly, sync-now when due / at once when not, errors kept for the pages. Isolated databases.\n";
} finally {
    foreach ($paths as $path) if (is_file($path)) @unlink($path);
    foreach ([$localName, $remoteName] as $name) { try { $admin->exec("DROP DATABASE IF EXISTS `$name`"); } catch (Throwable $e) {} }
}
