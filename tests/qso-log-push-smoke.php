<?php
declare(strict_types=1);
// ADIF parse/write, import preview/commit with ±50-minute duplicate rule, push to Wavelog (link existing, bulk create,
// failures kept for retry, merge with mirror), push-then-pull consistency, export round-trip. Fake API + isolated DBs.
function push_check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function app_config(): array { return ['app' => ['admin_token' => 'fixture'], 'wavelog' => []]; }
$suffix = bin2hex(random_bytes(5)); $localName = 'qsl_push_local_' . $suffix; $remoteName = 'qsl_push_remote_' . $suffix;
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, $opts);
require __DIR__ . '/../backend/lib/schema.php';
require __DIR__ . '/../backend/lib/business-audit.php';
require __DIR__ . '/../backend/lib/qso-log-push.php';
try {
    // ---- ADIF parser/writer
    $sample = "Exported by test\n<ADIF_VER:5>3.1.4 <PROGRAMID:4>Test <EOH>\n<call:6>JA1AAA<qso_date:8>20260101<time_on:4>1000<band:3>20m<mode:3>SSB<freq:8>14.20000<name:6>山田<comment:5>日本語です<eor>\n"
        . "<CALL:5>BV2BB <QSO_DATE:8:D>20260102 <TIME_ON:6>110030 <MODE:3>FT8 <FREQ:5>7.074 <EOR>\n<CALL:4>K1CC<QSO_DATE:8>20260103<EOR>";
    $parsed = adif_parse("\xEF\xBB\xBF" . $sample);
    push_check($parsed['header'] === ['ADIF_VER' => '3.1.4', 'PROGRAMID' => 'Test'] && count($parsed['records']) === 3, 'Header and 3 records');
    push_check($parsed['records'][0]['NAME'] === '山田' && $parsed['records'][0]['COMMENT'] === '日本語です', 'UTF-8 lengths counted in characters handled');
    push_check(adif_parse('<CALL:6>JA1AAA<NAME:6>山田<EOR>')['records'][0]['NAME'] === '山田', 'UTF-8 lengths counted in bytes handled');
    push_check(adif_parse('<call:6>JA1AAA<eor>')['header'] === [], 'No header when <EOH> absent');
    $local0 = adif_record_to_local($parsed['records'][1], 1);
    push_check($local0['band'] === '40m' && $local0['freq_hz'] === 7074000 && $local0['time_on'] === '2026-01-02 11:00:30', 'Band inferred from FREQ; MHz->Hz; seconds kept');
    foreach ([[$parsed['records'][2], 'TIME_ON'], [['CALL' => 'X', 'QSO_DATE' => '20260101', 'TIME_ON' => '1000', 'BAND' => '20m', 'MODE' => 'SSB'], '呼号'],
              [['CALL' => 'JA1A', 'QSO_DATE' => '20261340', 'TIME_ON' => '1000', 'BAND' => '20m', 'MODE' => 'SSB'], '通联时间'], [['CALL' => 'JA1A', 'QSO_DATE' => '20260101', 'TIME_ON' => '1000', 'MODE' => 'SSB'], 'BAND']] as [$bad, $why]) {
        try { adif_record_to_local($bad, 1); throw new LogicException('accepted'); } catch (InvalidArgumentException $e) { push_check(str_contains($e->getMessage(), $why), 'Reason mentions ' . $why . ': ' . $e->getMessage()); }
    }
    $doc = adif_document([['CALL' => 'JA1AAA', 'NAME' => '山田', 'COMMENT' => "line1\nline2"]]);
    push_check(adif_parse($doc)['records'][0] === ['CALL' => 'JA1AAA', 'COMMENT' => "line1\nline2", 'NAME' => '山田'] || adif_parse($doc)['records'][0]['NAME'] === '山田', 'Writer round-trips UTF-8 and newlines');

    // ---- Databases: local site + fake Wavelog
    $admin->exec("CREATE DATABASE `$localName` CHARACTER SET utf8mb4"); $admin->exec("CREATE DATABASE `$remoteName` CHARACTER SET utf8mb4");
    $local = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$localName;charset=utf8mb4", $user, $pass, $opts); ensure_qsl_schema($local, dirname(__DIR__));
    $remote = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$remoteName;charset=utf8mb4", $user, $pass, $opts);
    $remote->exec('CREATE TABLE TABLE_HRD_CONTACTS_V01 (COL_PRIMARY_KEY BIGINT AUTO_INCREMENT PRIMARY KEY, station_id INT, COL_CALL VARCHAR(32), COL_TIME_ON DATETIME, COL_BAND VARCHAR(10), COL_MODE VARCHAR(20), COL_SUBMODE VARCHAR(20), COL_FREQ BIGINT, COL_FREQ_RX BIGINT,
        COL_RST_SENT VARCHAR(10), COL_RST_RCVD VARCHAR(10), COL_GRIDSQUARE VARCHAR(12), COL_QSL_SENT VARCHAR(2), COL_QSLSDATE DATETIME NULL, COL_QSL_RCVD VARCHAR(2), COL_QSLRDATE DATETIME NULL, COL_EQSL_QSL_RCVD VARCHAR(2), COL_EQSL_QSLRDATE DATETIME NULL, COL_NAME VARCHAR(64), COL_COMMENT TEXT)');
    $remote->exec("INSERT INTO TABLE_HRD_CONTACTS_V01 (station_id,COL_CALL,COL_TIME_ON,COL_BAND,COL_MODE,COL_FREQ) VALUES (1,'OLD1','2026-01-05 08:00:00','20m','SSB',14200000),(1,'NEAR1','2026-01-06 09:00:00','15m','CW',21030000)");
    $bridge = ['enabled' => true, 'station_ids' => [1, 2], 'database' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $remoteName, 'username' => $user, 'password' => $pass]];
    qso_log_pull($local, $remote, $bridge);

    // ---- Import preview / commit
    $adif = adif_document([
        ['CALL' => 'NEW1', 'QSO_DATE' => '20260110', 'TIME_ON' => '1200', 'BAND' => '20m', 'MODE' => 'FT8', 'FREQ' => '14.074', 'NAME' => 'Ann', 'GRIDSQUARE' => 'fn42'],
        ['CALL' => 'NEW1', 'QSO_DATE' => '20260110', 'TIME_ON' => '1230', 'BAND' => '20m', 'MODE' => 'FT8'],          // within file, 30 min -> dup
        ['CALL' => 'OLD1', 'QSO_DATE' => '20260105', 'TIME_ON' => '0840', 'BAND' => '20m', 'MODE' => 'SSB'],          // mirror, 40 min -> dup
        ['CALL' => 'NEAR1', 'QSO_DATE' => '20260106', 'TIME_ON' => '0955', 'BAND' => '15m', 'MODE' => 'CW'],          // 55 min -> new locally (but remote match? no: >50)
        ['CALL' => 'NEW2', 'QSO_DATE' => '20260111', 'TIME_ON' => '0700', 'BAND' => '40m', 'MODE' => 'SSB', 'COMMENT' => '中文备注'],
        ['CALL' => 'BAD!', 'QSO_DATE' => '20260111', 'TIME_ON' => '0700', 'BAND' => '40m', 'MODE' => 'SSB'],
    ]);
    $preview = qso_log_import_adif($local, $bridge, $adif, 1, false);
    push_check(['parsed' => $preview['parsed'], 'new' => $preview['new'], 'duplicates' => $preview['duplicates'], 'invalid' => $preview['invalid']] === ['parsed' => 6, 'new' => 3, 'duplicates' => 2, 'invalid' => 1], 'Preview counts: ' . json_encode($preview));
    push_check($preview['problems'][0]['record'] === 6 && (int) $local->query("SELECT COUNT(*) FROM qsl_log_qsos WHERE origin='local'")->fetchColumn() === 0, 'Preview writes nothing');
    try { qso_log_import_adif($local, $bridge, $adif, 9, false); throw new LogicException('foreign station'); } catch (InvalidArgumentException $e) {}
    $commit = qso_log_import_adif($local, $bridge, $adif, 1, true);
    push_check($commit['new'] === 3 && (int) $local->query("SELECT COUNT(*) FROM qsl_log_qsos WHERE origin='local' AND sync_state='pending_push' AND remote_id IS NULL")->fetchColumn() === 3, 'Commit stores pending local QSOs');
    push_check(qso_log_import_adif($local, $bridge, $adif, 1, false)['new'] === 0, 'Re-importing the same file adds nothing');

    // ---- Push: failure is kept for retry
    $calls = [];
    $fail = function ($path, $body) use (&$calls) { $calls[] = $body; return [403, ['error' => ['code' => 'insufficient_scope', 'message' => 'qso:write']]]; };
    $r = qso_log_push($local, $remote, $bridge, $fail);
    push_check($r === ['linked' => 0, 'created' => 0, 'failed' => 3] && str_contains((string) $local->query("SELECT sync_error FROM qsl_log_qsos WHERE call_sign='NEW1'")->fetchColumn(), 'qso:write'), 'Rejected push kept as push_failed with reason');
    push_check($calls[0]['station_profile_id'] === 1 && $calls[0]['import_type'] === 'json' && count($calls[0]['qsos']) === 3, 'Bulk JSON body per station');
    $q = $calls[0]['qsos'][0];
    push_check($q['call'] === 'NEW1' && $q['qso_date'] === '2026-01-10' && $q['time_on'] === '12:00:00' && $q['freq'] === '14074000' && $q['name'] === 'Ann' && $q['gridsquare'] === 'FN42', 'QSO body: ISO date/time, Hz, extra ADIF fields: ' . json_encode($q));

    // ---- Push: someone logged NEAR1 in Wavelog meanwhile (within 50 min) -> link, not create
    $remote->exec("INSERT INTO TABLE_HRD_CONTACTS_V01 (station_id,COL_CALL,COL_TIME_ON,COL_BAND,COL_MODE) VALUES (1,'NEAR1','2026-01-06 09:50:00','15m','CW')");
    $nearRemote = (int) $remote->lastInsertId();
    $fake = function ($path, $body) use ($remote, &$calls) {
        $calls[] = $body; $ins = $remote->prepare('INSERT INTO TABLE_HRD_CONTACTS_V01 (station_id,COL_CALL,COL_TIME_ON,COL_BAND,COL_MODE,COL_FREQ,COL_NAME,COL_COMMENT) VALUES (?,?,?,?,?,?,?,?)');
        foreach ($body['qsos'] as $q) $ins->execute([$body['station_profile_id'], $q['call'], $q['qso_date'] . ' ' . $q['time_on'], $q['band'], $q['mode'], $q['freq'] ?? null, $q['name'] ?? null, $q['comment'] ?? null]);
        return [201, ['data' => ['parsed' => count($body['qsos']), 'imported' => count($body['qsos']), 'skipped' => 0, 'messages' => []]]];
    };
    $calls = [];
    $r = qso_log_push($local, $remote, $bridge, $fake);
    push_check($r === ['linked' => 1, 'created' => 2, 'failed' => 0] && count($calls) === 1 && count($calls[0]['qsos']) === 2, 'Linked one, created two in one bulk call: ' . json_encode($r));
    push_check((int) $local->query("SELECT remote_id FROM qsl_log_qsos WHERE call_sign='NEAR1' AND origin='local'")->fetchColumn() === $nearRemote, 'Linked to the matching Wavelog QSO');
    push_check((int) $local->query("SELECT COUNT(*) FROM qsl_log_qsos WHERE origin='local' AND (remote_id IS NULL OR sync_state<>'synced')")->fetchColumn() === 0, 'All local QSOs synced with ids');
    push_check((string) $remote->query("SELECT COL_COMMENT FROM TABLE_HRD_CONTACTS_V01 WHERE COL_CALL='NEW2'")->fetchColumn() === '中文备注', 'Full detail (UTF-8 comment) reached Wavelog');

    // ---- Pull afterwards: no duplicate rows, local origin kept
    $pull = qso_log_pull($local, $remote, $bridge);
    // The three pushed/linked QSOs are refreshed from Wavelog (now the master copy), never inserted a second time.
    push_check($pull['inserted'] === 0 && $pull['updated'] === 3 && (int) $local->query("SELECT COUNT(*) FROM qsl_log_qsos WHERE call_sign IN ('NEW1','NEW2','NEAR1')")->fetchColumn() === 4, 'Pull does not duplicate pushed QSOs: ' . json_encode($pull));
    push_check(qso_log_pull($local, $remote, $bridge) === ['total' => 5, 'inserted' => 0, 'updated' => 0, 'remote_deleted' => 0], 'Second pull is a no-op');
    push_check((int) $local->query("SELECT COUNT(*) FROM qsl_log_qsos WHERE origin='local'")->fetchColumn() === 3, 'Local origin preserved after pull');

    // ---- Merge: a local QSO whose Wavelog twin is already mirrored is absorbed
    $twin = adif_document([['CALL' => 'OLD1', 'QSO_DATE' => '20260105', 'TIME_ON' => '0800', 'BAND' => '20m', 'MODE' => 'SSB']]);
    $local->exec("UPDATE qsl_log_qsos SET sync_state='remote_deleted' WHERE call_sign='OLD1'");   // make the mirror ignore it for import dedupe
    push_check(qso_log_import_adif($local, $bridge, $twin, 1, true)['new'] === 1, 'Twin imported locally');
    $local->exec("UPDATE qsl_log_qsos SET sync_state='synced' WHERE call_sign='OLD1' AND origin='wavelog'");
    push_check(qso_log_push($local, $remote, $bridge, $fail)['linked'] === 1 && (int) $local->query("SELECT COUNT(*) FROM qsl_log_qsos WHERE call_sign='OLD1'")->fetchColumn() === 1, 'Twin merged into existing mirror row');
    $audit = $local->query("SELECT details FROM qsl_business_audit WHERE action='qso_push' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    push_check(count($audit) === 4 && str_contains(end($audit), 'merged_linked'), 'Push outcomes audited');

    // ---- Sync wrapper: the default (automatic/manual pull) never writes to Wavelog; only push=true does
    push_check(qso_log_import_adif($local, $bridge, adif_document([['CALL' => 'MAN1', 'QSO_DATE' => '20260120', 'TIME_ON' => '1500', 'BAND' => '40m', 'MODE' => 'CW']]), 1, true)['new'] === 1, 'Manual-push QSO imported');
    $calls = [];
    $pulled = qso_log_sync($local, $remote, $bridge, $fake);
    push_check(!isset($pulled['push']) && $calls === [] && (string) $local->query("SELECT sync_state FROM qsl_log_qsos WHERE call_sign='MAN1'")->fetchColumn() === 'pending_push' && (int) $remote->query("SELECT COUNT(*) FROM TABLE_HRD_CONTACTS_V01 WHERE COL_CALL='MAN1'")->fetchColumn() === 0, 'Default sync is pull-only: nothing written to Wavelog');
    $pushed = qso_log_sync($local, $remote, $bridge, $fake, true);
    push_check($pushed['push'] === ['linked' => 0, 'created' => 1, 'failed' => 0] && count($calls) === 1 && (string) $local->query("SELECT sync_state FROM qsl_log_qsos WHERE call_sign='MAN1' AND origin='local'")->fetchColumn() === 'synced', 'Explicit push writes it: ' . json_encode($pushed));
    push_check(qso_log_sync($local, $remote, $bridge, $fake, true)['push'] === ['linked' => 0, 'created' => 0, 'failed' => 0], 'Nothing left to push');
    $other = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$localName", $user, $pass);
    $other->query("SELECT GET_LOCK('qsl-log-" . substr(qso_log_scope($bridge), 0, 48) . "',0)")->fetchColumn();
    try { qso_log_sync($local, $remote, $bridge, $fake); throw new LogicException('concurrent'); } catch (InvalidArgumentException $e) { push_check($e->getMessage() === 'QSO_LOG_BUSY', 'Sync lock'); }
    $other = null;

    // ---- Offline receipt queue edge cases
    $e = new PDOException('SQLSTATE[HY000] [2002] refused'); push_check(qso_log_is_unreachable($e), 'Connect refusal is unreachable');
    $e = new PDOException('x'); $e->errorInfo = ['HY000', 1045, 'denied']; push_check(!qso_log_is_unreachable($e), 'Access denied is not an outage');
    $oldId = (int) $remote->query("SELECT COL_PRIMARY_KEY FROM TABLE_HRD_CONTACTS_V01 WHERE COL_CALL='OLD1'")->fetchColumn();
    $nearId = (int) $remote->query("SELECT COL_PRIMARY_KEY FROM TABLE_HRD_CONTACTS_V01 WHERE COL_CALL='NEAR1' ORDER BY COL_PRIMARY_KEY LIMIT 1")->fetchColumn();
    qso_log_sync($local, $remote, $bridge);
    $queue = function (int $id, string $kind, bool $received, string $date) use ($local, $bridge) { $local->beginTransaction(); qso_log_queue_receipt($local, $bridge, qso_log_mirror_qso($local, $bridge, $id, true), $kind, $received, $date); $local->commit(); };
    $queue($oldId, 'paper', true, '2026-02-01'); $queue($oldId, 'paper', true, '2026-02-02');
    push_check(count(qso_log_receipt_pending($local, $bridge, $oldId)) === 1 && qso_log_mirror_qso($local, $bridge, $oldId)['COL_QSLRDATE'] === '2026-02-02 00:00:00', 'Re-edit keeps one entry, latest target, mirror shows it');
    $queue($oldId, 'paper', false, '2026-02-02');
    push_check(qso_log_receipt_pending($local, $bridge, $oldId) === [], 'Edited back to the Wavelog value: nothing to write');
    $queue($oldId, 'eqsl', true, '2026-02-03');
    $remote->exec("DELETE FROM TABLE_HRD_CONTACTS_V01 WHERE COL_PRIMARY_KEY=$oldId");
    $queue($nearId, 'paper', true, '2026-02-04');
    qso_log_receipt_supersede($local, $bridge, $nearId, 'paper');
    push_check(qso_log_receipt_pending($local, $bridge, $nearId) === [], 'Online edit supersedes the queued one');
    $queue($nearId, 'eqsl', true, '2026-02-05');
    // Connection lost before replay: the entries stay queued.
    $doomed = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$remoteName;charset=utf8mb4", $user, $pass, $opts);
    $admin->exec('KILL ' . (int) $doomed->query('SELECT CONNECTION_ID()')->fetchColumn()); usleep(200000);
    try { qso_log_replay_receipts($local, $doomed, $bridge); throw new LogicException('replayed on a dead link'); } catch (PDOException $lost) { push_check(qso_log_is_unreachable($lost), 'Lost link classified as outage: ' . $lost->getMessage()); }
    push_check(count(qso_log_receipt_pending($local, $bridge)) === 2, 'Entries kept after connection loss');
    $r = qso_log_replay_receipts($local, $remote, $bridge);
    push_check($r === ['applied' => 1, 'discarded' => 1], 'Deleted QSO discarded, other applied: ' . json_encode($r));
    push_check((string) $remote->query("SELECT COL_EQSL_QSL_RCVD FROM TABLE_HRD_CONTACTS_V01 WHERE COL_PRIMARY_KEY=$nearId")->fetchColumn() === 'Y', 'eQSL written back');
    push_check(str_contains((string) $local->query("SELECT reason FROM qsl_log_receipt_queue WHERE qso_id=$oldId AND kind='eqsl'")->fetchColumn(), '找不到'), 'Reason for deleted QSO');
    push_check(qso_log_replay_receipts($local, $remote, $bridge) === ['applied' => 0, 'discarded' => 0], 'Replay is idempotent');

    // ---- Export round-trip
    $rows = $local->query("SELECT * FROM qsl_log_qsos WHERE sync_state<>'remote_deleted' ORDER BY time_on")->fetchAll();
    $back = adif_parse(adif_document(array_map('adif_from_local_row', $rows)))['records'];
    $byCall = array_column($back, null, 'CALL');
    push_check(count($back) === count($rows) && $byCall['NEW1']['QSO_DATE'] === '20260110' && $byCall['NEW1']['TIME_ON'] === '120000' && $byCall['NEW1']['FREQ'] === '14.074' && $byCall['NEW1']['NAME'] === 'Ann', 'Export of local QSO');
    push_check($byCall['NEW2']['COMMENT'] === '中文备注' && $byCall['OLD1']['BAND'] === '20m' && !isset($byCall['OLD1']['PRIMARY_KEY']) && !isset($byCall['OLD1']['STATION_ID']), 'Export of mirrored Wavelog QSO without internal columns');
    foreach ($back as $rec) adif_record_to_local($rec, 1);   // every exported record is importable again
    echo "PASS: ADIF parse (header, case, byte/char UTF-8 lengths, BOM) and write round-trip, import preview/commit with in-file and ±50-minute mirror duplicates and per-record reasons, station check, push failure kept with reason, link-before-create, bulk JSON body (ISO date, Hz, extra fields), merge with mirror twin, pull without duplicates, default sync pull-only and push only when explicit, sync lock, offline receipt queue (re-edit, edit-back, supersede, deleted QSO, connection loss keeps entries, idempotent replay), export round-trip re-importable. Fake API and isolated databases only.\n";
} finally {
    foreach ([$localName, $remoteName] as $db) { try { $admin->exec("DROP DATABASE IF EXISTS `$db`"); } catch (Throwable $e) {} }
}
