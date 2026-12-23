<?php
declare(strict_types=1);
// LogBook: the site's own QSO log. Stations (one default, call sign with a digit, DXCC and zones from the call sign,
// not deleted while used), adding / editing / deleting QSOs (form checks, 50-minute duplicate rule, details the form does
// not show are kept, a new call sign moves the entity, refused while a card, plan or received image belongs to the QSO),
// numbering (never reused by two QSOs, nothing taken by another log), ADIF import (preview, duplicates, bad records) and
// export round trip, receipts, marks for other services, list filters, the received-cards CSV, statistics, export rows
// and the QSO map. Then the same over HTTP. Isolated databases, a sandboxed site.
require __DIR__ . '/../backend/lib/schema.php';
require __DIR__ . '/log-fixture.php';
require __DIR__ . '/../backend/lib/qso-map.php';
require __DIR__ . '/../backend/lib/dxcc.php';
require __DIR__ . '/../backend/lib/receipt-bulk.php';
function app_config(): array { return ['app' => ['admin_token' => 'fixture'], 'db' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => 'qsl_logbook_fixture']]; }
$checks = 0;
function check(bool $ok, string $message): void { global $checks; if (!$ok) throw new RuntimeException($message); $checks++; }
function refused(callable $work, string $text): void
{
    try { $work(); } catch (InvalidArgumentException $error) { check(str_contains($error->getMessage(), $text), 'Expected "' . $text . '", got "' . $error->getMessage() . '"'); return; }
    throw new RuntimeException('Not refused: ' . $text);
}
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$name = 'qsl_logbook_' . bin2hex(random_bytes(5)); $source = dirname(__DIR__);
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, $opts);
$root = null; $process = null;
try {
    $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
    $pdo = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$name;charset=utf8mb4", $user, $pass, $opts); $pdo->exec("SET time_zone='+00:00'");
    ensure_qsl_schema($pdo, $source);

    // ---- stations
    check(stations_list($pdo) === [] && station_callsign($pdo) === '', 'No station yet');
    refused(static fn() => station_save($pdo, null, ['callsign' => 'NODIGIT']), '有效呼号');
    refused(static fn() => station_save($pdo, null, ['callsign' => 'BA1TEST', 'gridsquare' => 'ZZ99']), '网格应为');
    refused(static fn() => station_save($pdo, null, ['callsign' => 'BA1TEST', 'cq_zone' => 41]), 'CQ 分区');
    $home = station_save($pdo, null, ['callsign' => 'ba1test', 'gridsquare' => 'om89aa', 'requests' => true]);
    $second = station_save($pdo, null, ['callsign' => 'VR2JOE', 'name' => 'Portable']);
    $list = stations_list($pdo);
    check(count($list) === 2 && $list[0]['id'] === $home && $list[0]['callsign'] === 'BA1TEST' && $list[0]['gridsquare'] === 'OM89AA' && $list[0]['dxcc'] === 318 && $list[0]['is_default'] && !$list[1]['is_default'],
        'First station: upper case, entity from the call sign, default: ' . json_encode($list, JSON_UNESCAPED_UNICODE));
    check($list[1]['dxcc'] === 321 && station_callsign($pdo) === 'BA1TEST', 'Second station, site call sign');
    station_save($pdo, $second, ['callsign' => 'VR2JOE', 'is_default' => true]);
    check(station_callsign($pdo) === 'VR2JOE' && count(array_filter(stations_list($pdo), static fn($s) => $s['is_default'])) === 1, 'One default only');
    station_save($pdo, $second, ['callsign' => 'VR2JOE', 'active' => false, 'is_default' => true]);
    check(station_callsign($pdo) === 'BA1TEST', 'An inactive station cannot be the default');
    station_save($pdo, $second, ['callsign' => 'VR2JOE', 'active' => true]);

    // ---- adding QSOs
    $new = static fn(array $more = []) => $more + ['station_id' => $home, 'call' => 'ja1aaa', 'time_on' => '2026-03-01 08:44', 'band' => '', 'freq_mhz' => '14.074', 'mode' => 'mfsk', 'submode' => 'ft4',
        'rst_sent' => '-05', 'rst_rcvd' => '-12', 'gridsquare' => 'pm95ab', 'tx_pwr' => '50', 'name' => '太郎', 'comment' => 'first'];
    refused(static fn() => logbook_create($pdo, $new(['call' => '!!'])), '呼号无效');
    refused(static fn() => logbook_create($pdo, $new(['time_on' => '2026-02-30 08:44'])), '通联时间无效');
    refused(static fn() => logbook_create($pdo, $new(['time_on' => gmdate('Y-m-d H:i', time() + 2 * 86400)])), '通联时间无效');
    refused(static fn() => logbook_create($pdo, $new(['freq_mhz' => 'x'])), '频率应为');
    refused(static fn() => logbook_create($pdo, $new(['freq_mhz' => ''])), '请选择波段');
    refused(static fn() => logbook_create($pdo, $new(['mode' => ''])), '请填写模式');
    refused(static fn() => logbook_create($pdo, $new(['gridsquare' => 'P'])), '网格应为');
    refused(static fn() => logbook_create($pdo, $new(['tx_pwr' => '-1'])), '发射功率');
    refused(static fn() => logbook_create($pdo, $new(['station_id' => 999])), '请选择台站');
    refused(static fn() => logbook_create($pdo, $new(['dxcc' => '998'])), 'DXCC 实体无效');
    check(logbook_status($pdo)['total'] === 0, 'Nothing saved by refused forms');
    $first = logbook_create($pdo, $new());
    $q = logbook_qso($pdo, $first['id']);
    check($first === ['state' => 'saved', 'id' => 1] && $q['call_sign'] === 'JA1AAA' && $q['band'] === '20m' && $q['freq_hz'] === 14074000 && $q['time_on'] === '2026-03-01 08:44:00' && $q['gridsquare'] === 'PM95AB'
        && logbook_mode($q) === 'FT4' && $q['adif']['DXCC'] === '339' && $q['adif']['CONT'] === 'AS' && $q['adif']['NAME'] === '太郎', 'Band from frequency, entity from call sign: ' . json_encode($q, JSON_UNESCAPED_UNICODE));
    refused(static fn() => logbook_create($pdo, $new(['time_on' => '2026-03-01 09:30'])), '未重复添加');
    check(logbook_create($pdo, $new(['time_on' => '2026-03-01 09:40']))['id'] === 2, 'Same call an hour later is another QSO');
    check(logbook_create($pdo, $new(['station_id' => $second]))['id'] === 3, 'The other station has its own QSO');

    // ---- editing
    $form = static fn(array $more, int $id = 1) => $more + array_diff_key(logbook_edit_values(logbook_qso($pdo, $id)), ['freq_hz' => 1, 'freq_rx_hz' => 1]) + ['freq_mhz' => '14.074', 'freq_rx_mhz' => ''];
    logbook_patch($pdo, [1 => ['LOTW_QSL_SENT' => 'Y', 'APP_TEST' => 'kept']]);
    check(logbook_update($pdo, 1, $form([])) === ['state' => 'unchanged', 'id' => 1], 'Saving without a change does nothing');
    check(logbook_update($pdo, 1, $form(['comment' => 'changed', 'rst_rcvd' => '-10']))['state'] === 'saved', 'Edited');
    $q = logbook_qso($pdo, 1);
    check($q['adif']['COMMENT'] === 'changed' && $q['rst_rcvd'] === '-10' && $q['adif']['LOTW_QSL_SENT'] === 'Y' && $q['adif']['APP_TEST'] === 'kept' && $q['adif']['NAME'] === '太郎', 'Details the form does not show are kept');
    logbook_update($pdo, 1, $form(['call' => 'DL1AAA']));
    $q = logbook_qso($pdo, 1);
    check($q['adif']['DXCC'] === '230' && $q['adif']['CONT'] === 'EU', 'The entity follows a new call sign: ' . json_encode($q['adif'], JSON_UNESCAPED_UNICODE));
    logbook_update($pdo, 1, $form(['call' => 'JA1AAA']));
    logbook_update($pdo, 1, $form(['dxcc' => '291']));
    check(logbook_qso($pdo, 1)['adif']['DXCC'] === '291' && logbook_qso($pdo, 1)['adif']['CONT'] === 'NA', 'A chosen entity is kept, continent follows it');
    logbook_update($pdo, 1, $form(['dxcc' => '339']));
    refused(static fn() => logbook_update($pdo, 77, $form([])), '未找到该 QSO');
    $log = $pdo->query("SELECT action,details FROM qsl_business_audit WHERE entity='qso' ORDER BY id")->fetchAll();
    check(count(array_filter($log, static fn($r) => $r['action'] === 'qso_create')) === 3 && $log[3]['action'] === 'qso_edit' && json_decode($log[3]['details'], true) === ['call_sign' => 'JA1AAA', 'fields' => ['rst_rcvd', 'comment']],
        'Changes audited by field name, no values: ' . json_encode($log[3], JSON_UNESCAPED_UNICODE));

    // ---- further ADIF fields
    logbook_update($pdo, 1, $form(['extra' => ['SOTA_REF' => 'ja/kn-001', 'POTA_REF' => 'jp-0001 , JP-0002', 'CNTY' => 'Yokohama', 'PROP_MODE' => 'SAT', 'SAT_NAME' => 'so-50', 'CQZ' => '25']])); $a = logbook_qso($pdo, 1)['adif'];
    check([$a['SOTA_REF'], $a['POTA_REF'], $a['CNTY'], $a['SAT_NAME'], $a['APP_TEST']] === ['JA/KN-001', 'JP-0001,JP-0002', 'Yokohama', 'SO-50', 'kept'], 'Further fields: ' . json_encode($a, JSON_UNESCAPED_UNICODE));
    check(logbook_update($pdo, 1, $form([]))['state'] === 'unchanged' && logbook_edit_values(logbook_qso($pdo, 1))['extra']['CNTY'] === 'Yokohama', 'Unchanged');
    foreach ([['IOTA' => 'AS7'], ['CQZ' => '41'], ['SOTA_REF' => 'X'], ['STX' => 'a'], ['SIG' => '<b>']] as $bad) refused(static fn() => logbook_update($pdo, 1, $form(['extra' => $bad])), '字段内容无效');
    logbook_patch($pdo, [1 => ['IOTA' => 'odd']]); check(logbook_update($pdo, 1, $form(['name' => 'Taro']))['state'] === 'saved' && logbook_qso($pdo, 1)['adif']['IOTA'] === 'odd', 'What another program stored does not block the form');
    logbook_update($pdo, 1, $form(['call' => 'DL1AAA'])); check(logbook_qso($pdo, 1)['adif']['CQZ'] === '14', 'Zones follow a new call sign, unless changed as well'); logbook_update($pdo, 1, $form(['call' => 'JA1AAA', 'name' => '太郎', 'extra' => array_fill_keys(array_keys(LOGBOOK_EXTRA), '')])); check(!array_intersect_key(logbook_qso($pdo, 1)['adif'], ['SOTA_REF' => 1, 'IOTA' => 1, 'SAT_NAME' => 1]), 'Emptied');

    // ---- receipts and marks for other services
    $pdo->beginTransaction(); logbook_receipt($pdo, 1, 'paper', true, '2026-04-02'); logbook_receipt($pdo, 2, 'eqsl', true, '2026-04-03'); $pdo->commit();
    $q = logbook_qso($pdo, 1);
    check($q['qsl_rcvd'] === 'Y' && str_starts_with((string) $q['qsl_rcvd_date'], '2026-04-02') && $q['adif']['QSLRDATE'] === '20260402', 'Paper card received');
    $marks = logbook_indicators($pdo, [1, 2]);
    check($marks[1]['paper_received'] && !$marks[1]['eqsl_received'] && $marks[2]['eqsl_received'] && !$marks[2]['paper_image'], 'Marks in the list: ' . json_encode($marks));
    refused(static fn() => logbook_receipt($pdo, 1, 'paper', true, '2026-02-31'), '收卡日期无效');
    refused(static fn() => logbook_receipt($pdo, 1, 'paper', true, gmdate('Y-m-d', time() + 3 * 86400)), '不能晚于今天');
    refused(static fn() => logbook_receipt($pdo, 77, 'paper', true, '2026-04-02'), 'QSO 不存在');
    logbook_receipt($pdo, 1, 'paper', false, '2026-04-02');
    check(logbook_qso($pdo, 1)['qsl_rcvd'] === 'N' && !isset(logbook_qso($pdo, 1)['adif']['QSLRDATE']), 'Receipt withdrawn');
    check(logbook_patch($pdo, [1 => ['LOTW_QSL_SENT' => 'Y'], 2 => ['LOTW_QSL_RCVD' => 'Y'], 99 => ['X' => 'Y']]) === [2], 'Only real changes are announced, unknown numbers skipped');

    // ---- numbering and another log in the same tables
    fixture_qso($pdo, 50, $home, 'K1OTHER', '2026-01-01 00:00', '20m', 'CW');
    $pdo->exec("UPDATE qsl_log_qsos SET source='" . str_repeat('9', 64) . "' WHERE qso_id=50");
    $next = logbook_create($pdo, $new(['call' => 'VK3DDD', 'time_on' => '2026-03-05 10:00', 'mode' => 'SSB', 'submode' => '', 'gridsquare' => '']))['id'];
    check($next === 4 && logbook_status($pdo)['total'] === 4 && logbook_qso($pdo, 50) === null, 'Another log does not count here: ' . $next);
    refused(static fn() => station_delete($pdo, $home), '无法删除');

    // ---- list
    $page = logbook_page($pdo, 'qso', ['per_page' => 2]);
    check(array_column($page['data'], 'id') === [4, 2] && $page['meta'] === ['page' => 1, 'per_page' => 2, 'count' => 2, 'total' => 4, 'total_pages' => 2, 'has_more' => true], 'Newest first, paged: ' . json_encode($page['meta']));
    $ids = static fn(array $query, string $keyword = '') => array_column(logbook_page($pdo, 'qso', $query, $keyword)['data'], 'id');
    check($ids(['station_id' => (string) $second]) === [3] && $ids(['band' => '20m', 'mode' => 'FT4']) === [2, 3, 1] || $ids(['mode' => 'FT4']) === [2, 1, 3], 'Station, band and submode filters: ' . json_encode($ids(['mode' => 'FT4'])));
    check($ids([], 'vk3') === [4] && $ids([], '%') === [] && $ids(['qso_since' => '2026-03-05', 'qso_until' => '2026-03-05']) === [4] && $ids(['qso_since' => '2026-03-01 09:40', 'qso_until' => '2026-03-01 09:40']) === [2], 'Call sign and time filters');
    refused(static fn() => logbook_page($pdo, 'qso', ['station_id' => '999']), '台站不存在');
    refused(static fn() => logbook_page($pdo, 'qso', ['qso_since' => 'x']), '通联时间格式');
    $pdo->beginTransaction(); logbook_receipt($pdo, 1, 'paper', true, '2026-04-02'); $pdo->commit();
    check(array_column(logbook_page($pdo, 'confirmation', [])['data'], 'qso_id') === [1], 'Received cards only');

    // ---- deleting
    $pdo->exec("INSERT INTO qsl_cards(id,record_no,call_sign,sent_date,address,public_token) VALUES(11,'R1','JA1AAA','2026-10-31','addr','01234567890123456789012345678901')");
    card_qso_snapshot($pdo, [logbook_qso($pdo, 2)]);
    $pdo->prepare('INSERT INTO qsl_card_qsos (card_id,source,qso_id) VALUES (11,?,2)')->execute([qso_log_key($pdo)]);
    refused(static fn() => logbook_delete($pdo, 2), '已有寄送记录');
    $pdo->prepare("INSERT INTO qsl_reply_plans (source,remote_source,qso_id,call_sign,qso_time,station_id,address,notes,notice_body) VALUES (?,?,3,'JA1AAA','2026-03-01 08:44:00',?,'','','')")->execute([qso_log_key($pdo), qso_log_key($pdo), $second]);
    refused(static fn() => logbook_delete($pdo, 3), '已有回卡安排');
    check(logbook_links($pdo, 2) === ['card_id' => 11] && isset(logbook_links($pdo, 3)['plan_id']) && logbook_links($pdo, 4) === [], 'What a QSO belongs to');
    check(logbook_delete($pdo, 4) === ['state' => 'deleted', 'id' => 4] && logbook_qso($pdo, 4) === null, 'Deleted');
    refused(static fn() => logbook_delete($pdo, 4), '未找到该 QSO');

    // ---- ADIF import and export
    $adif = adif_document([
        ['CALL' => 'JA1MAP', 'QSO_DATE' => '20260310', 'TIME_ON' => '0100', 'BAND' => '20m', 'MODE' => 'FT8', 'GRIDSQUARE' => 'pm95ab', 'QSL_RCVD' => 'Y', 'NOTES' => '你好', 'APP_X_Y' => '1'],
        ['CALL' => 'JA1MAP', 'QSO_DATE' => '20260311', 'TIME_ON' => '0100', 'BAND' => '40m', 'MODE' => 'FT8', 'GRIDSQUARE' => 'PM95CD'],
        ['CALL' => 'JA2MAP', 'QSO_DATE' => '20260312', 'TIME_ON' => '0100', 'BAND' => '20m', 'MODE' => 'CW', 'GRIDSQUARE' => 'PM95'],
        ['CALL' => 'JA2MAP', 'QSO_DATE' => '20260312', 'TIME_ON' => '0120', 'BAND' => '20m', 'MODE' => 'CW'],
        ['CALL' => 'JA1AAA', 'QSO_DATE' => '20260301', 'TIME_ON' => '0850', 'BAND' => '20m', 'MODE' => 'MFSK', 'SUBMODE' => 'FT4'],
        ['CALL' => 'BV2ABC', 'QSO_DATE' => '20260313', 'TIME_ON' => '010203', 'FREQ' => '21.074', 'MODE' => 'FT8', 'NAME' => 'Lin', 'LOTW_QSL_RCVD' => 'Y'],
        ['CALL' => 'XX9BAD', 'QSO_DATE' => '20261399', 'TIME_ON' => '0100', 'BAND' => '20m', 'MODE' => 'CW'],
    ]);
    $preview = logbook_import_adif($pdo, $adif, $home, false);
    check([$preview['parsed'], $preview['new'], $preview['duplicates'], $preview['invalid'], $preview['committed']] === [7, 4, 2, 1, false] && $preview['problems'][0]['call'] === 'XX9BAD' && logbook_status($pdo)['total'] === 3, 'Preview saves nothing: ' . json_encode($preview, JSON_UNESCAPED_UNICODE));
    $done = logbook_import_adif($pdo, $adif, $home, true);
    check($done['new'] === 4 && logbook_status($pdo)['total'] === 7 && logbook_import_adif($pdo, $adif, $home, true)['new'] === 0, 'Imported once');
    check(array_column($pdo->query("SELECT qso_id FROM qsl_log_qsos WHERE source='" . qso_log_key($pdo) . "' ORDER BY qso_id")->fetchAll(), 'qso_id') === [1, 2, 3, 4, 5, 6, 7], 'Numbers without gaps or repeats');
    refused(static fn() => logbook_import_adif($pdo, $adif, 999, false), '请选择台站');
    $row = $pdo->query("SELECT * FROM qsl_log_qsos WHERE call_sign='JA1MAP' ORDER BY time_on LIMIT 1")->fetch();
    $back = adif_parse(adif_document([adif_from_local_row($row)]))['records'][0];
    check($back['NOTES'] === '你好' && $back['APP_X_Y'] === '1' && $back['QSO_DATE'] === '20260310' && $back['GRIDSQUARE'] === 'PM95AB', 'Every field survives import and export: ' . json_encode($back, JSON_UNESCAPED_UNICODE));

    // ---- received cards from a CSV
    $csv = "呼号,通联日期,通联时间,波段,模式,类型,收卡日期,网格\nBV2ABC,2026-03-13,01:10,15m,FT8,QSL,2026-04-05,PL05\nJA1MAP,2026-03-11,,,,eqsl,2026-04-06,\nJA1MAP,2026-03-10,,,,QSL,,\nNO1NE,2026-03-10,,,,QSL,,\nJA2MAP,bad,,,,QSL,,\n";
    $r = receipt_bulk_csv($pdo, $csv, false, true);
    check([$r['parsed'], $r['new'], $r['duplicates'], $r['invalid']] === [5, 2, 1, 2] && !$r['committed'] && array_column($r['matches'], 'kind') === ['paper', 'eqsl'], 'CSV preview: ' . json_encode($r, JSON_UNESCAPED_UNICODE));
    check(receipt_bulk_csv($pdo, $csv, true, true)['committed'], 'CSV saved');
    $bv = $pdo->query("SELECT * FROM qsl_log_qsos WHERE call_sign='BV2ABC'")->fetch();
    check($bv['qsl_rcvd'] === 'Y' && str_starts_with($bv['qsl_rcvd_date'], '2026-04-05') && (int) $pdo->query("SELECT received FROM qsl_qso_receipts WHERE qso_id={$bv['qso_id']}")->fetchColumn() === 1
        && (int) $pdo->query("SELECT COUNT(*) FROM qsl_reply_plans WHERE qso_id={$bv['qso_id']}")->fetchColumn() === 0, 'Marked in the log and the gallery; no reply planned by itself');
    check($pdo->query("SELECT eqsl_rcvd FROM qsl_log_qsos WHERE call_sign='JA1MAP' AND band='40m'")->fetchColumn() === 'Y' && receipt_bulk_csv($pdo, $csv, false, true)['new'] === 0, 'eQSL marked; a second run finds nothing new');

    // ---- statistics, export rows, DXCC totals
    $s = qso_log_stats($pdo, [], ''); $bands = array_column($s['bands'], 'count', 'key');
    check($s['totals']['qsos'] === 7 && $s['totals']['calls'] === 4 && $bands['20m'] === 5 && $bands['40m'] === 1 && $s['totals']['dxcc_worked'] === 2 && $s['totals']['lotw_rcvd'] === 2 && $s['totals']['paper_rcvd'] === 3, 'Totals and bands: ' . json_encode([$s['totals'], $bands]));
    check(array_column($s['continents'], 'count', 'key') === ['AS' => 7] && $s['dxcc'][0]['adif'] === 339 && $s['dxcc'][0]['count'] === 6, 'Continents and entities: ' . json_encode([$s['continents'], $s['dxcc']]));
    check(qso_log_stats($pdo, ['qso_since' => '2026-03-11', 'qso_until' => '2026-03-12'], '')['totals']['qsos'] === 2, 'Statistics follow the filters');
    $rows = qso_log_rows($pdo, [], 'BV2', 0, 100);
    check($rows['total'] === 1 && $rows['rows'][0]['name'] === 'Lin' && $rows['rows'][0]['freq_hz'] === 21074000 && $rows['rows'][0]['station_call'] === 'BA1TEST' && $rows['rows'][0]['lotw_rcvd'] === 'Y', 'Export rows with details: ' . json_encode($rows['rows'], JSON_UNESCAPED_UNICODE));
    $rows = qso_log_rows($pdo, [], '', 0, 2);
    check(count($rows['rows']) === 2 && $rows['has_more'] && $rows['rows'][0]['time_on'] >= $rows['rows'][1]['time_on'], 'Paged, newest first');
    check((dxcc_worked($pdo)[386]['confirmed'] ?? null) === 1, 'DXCC map counts the confirmed QSO');

    // ---- QSO map: 4-character squares only (a full grid is never sent), counts, confirmations, filters
    fixture_qso($pdo, 200, $home, 'XX1AAA', '2026-02-01 00:00', '20m', 'CW');
    $pdo->exec("UPDATE qsl_log_qsos SET gridsquare='ZZ99' WHERE qso_id=200");
    $m = qso_map_data($pdo, [], '');
    $square = static fn(array $m, string $grid) => array_values(array_filter($m['squares'], static fn($q) => $q['grid'] === $grid))[0] ?? null;
    $pm95 = $square($m, 'PM95');
    check($pm95['qsos'] === 6 && $pm95['calls'] === 3 && $pm95['confirmed'] === 4 && $pm95['bands'] === ['20m', '40m'] && $pm95['call_list'] === ['JA1AAA', 'JA1MAP', 'JA2MAP'] && str_starts_with($pm95['last'], '2026-03-12'), 'Map square: ' . json_encode($pm95));
    check(array_column($m['squares'], 'grid') === ['PM95'] && stripos(json_encode($m), 'PM95AB') === false, 'Only valid 4-character squares: ' . json_encode($m['squares']));
    check($m['total'] === 8 && $m['located'] === 6 && !$m['truncated'] && in_array('40m', $m['bands'], true) && in_array('FT8', $m['modes'], true) && count($m['stations']) === 2, 'Totals and choices: ' . json_encode([$m['total'], $m['located'], $m['bands'], $m['modes']]));
    check($square(qso_map_data($pdo, ['band' => '40m'], ''), 'PM95')['qsos'] === 1 && $square(qso_map_data($pdo, [], 'JA2'), 'PM95')['qsos'] === 1
        && $square(qso_map_data($pdo, ['qso_since' => '2026-03-11', 'qso_until' => '2026-03-11'], ''), 'PM95')['qsos'] === 1, 'Map follows band / call / time filters');

    // ---- the same over HTTP
    $root = sys_get_temp_dir() . '/qsl-logbook-' . bin2hex(random_bytes(5)); mkdir($root);
    $copy = static function (string $from, string $to) use (&$copy): void {
        if (is_file($from)) { if (!is_dir(dirname($to))) mkdir(dirname($to), 0700, true); copy($from, $to); return; }
        if (!is_dir($to)) mkdir($to, 0700, true);
        foreach (scandir($from) as $f) if ($f !== '.' && $f !== '..') $copy($from . '/' . $f, $to . '/' . $f);
    };
    foreach (['backend/lib', 'backend/data', 'database', 'public/api', 'dev-router.php'] as $p) if (file_exists($source . '/' . $p)) $copy($source . '/' . $p, $root . '/' . $p);
    @mkdir($root . '/backend/cache', 0700, true); @mkdir($root . '/uploads', 0700, true);
    require __DIR__ . '/vault-fixture.php'; copy_vault_fixture($root);
    $token = bin2hex(random_bytes(24));
    file_put_contents($root . '/backend/config.php', '<?php return ' . var_export(['db' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $name, 'username' => $user, 'password' => $pass], 'app' => ['admin_token' => $token, 'upload_dir' => $root . '/uploads', 'timezone' => 'UTC']], true) . ';');
    $port = random_int(20000, 50000); $command = [PHP_BINARY]; $ini = php_ini_loaded_file(); if ($ini) { $command[] = '-c'; $command[] = $ini; }
    $process = proc_open([...$command, '-S', '127.0.0.1:' . $port, '-t', $root . '/public', $root . '/dev-router.php'], [['pipe', 'r'], ['file', $root . '/server.log', 'w'], ['file', $root . '/server.err', 'w']], $pipes, $root);
    $http = static function (string $path, $body = null, ?string $auth = null, bool $raw = false) use ($port, $token): array {
        $ch = curl_init('http://127.0.0.1:' . $port . '/api/' . $path); $headers = ['Authorization: Bearer ' . ($auth ?? $token)];
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
        if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); if (!$raw) { $headers[] = 'Content-Type: application/json'; $body = json_encode($body); } curl_setopt($ch, CURLOPT_POSTFIELDS, $body); }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers); $text = (string) curl_exec($ch); $status = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        return [$status, json_decode($text, true), $text];
    };
    for ($i = 0; $i < 150 && $http('stations.php')[0] === 0; $i++) usleep(100000);
    $denied = array_map(static fn($p) => $http($p, null, 'wrong'), ['stations.php', 'qso-log.php', 'logbook.php']);
    check(array_column($denied, 0) === [401, 401, 401], 'Sign-in needed: ' . json_encode($denied) . @file_get_contents($root . '/server.err'));
    $r = $http('stations.php', ['action' => 'save', 'station' => ['callsign' => 'JA1JOE', 'gridsquare' => 'PM95']]);
    check($r[0] === 200 && array_column($r[1]['data']['stations'], 'callsign') === ['BA1TEST', 'VR2JOE', 'JA1JOE'] && count($r[1]['data']['entities']) > 300, 'Station added: ' . substr($r[2], 0, 300));
    $third = $r[1]['data']['stations'][2]['id'];
    check($http('stations.php', ['action' => 'save', 'id' => $third, 'station' => ['callsign' => 'JA1JOE/1']])[0] === 200 && $http('stations.php', ['action' => 'save', 'station' => ['callsign' => 'ABC']])[0] === 422, 'Station edited, bad call sign refused');
    check($http('stations.php', ['action' => 'delete', 'id' => $home])[0] === 422 && count($http('stations.php', ['action' => 'delete', 'id' => $third])[1]['data']['stations']) === 2, 'A used station stays, an unused one goes');
    check($pdo->query("SELECT GROUP_CONCAT(action ORDER BY id) FROM qsl_business_audit WHERE entity='station'")->fetchColumn() === 'station_create,station_update,station_delete', 'Station changes audited');
    check($http('stations.php?guess=dl1abc')[1]['data']['adif'] === 230, 'Entity guess for the form');
    $list = $http('logbook.php?per_page=5&keyword=JA1AAA')[1]['data'];
    check($list['meta']['total'] === 3 && array_column($list['rows'], 'card_id', 'id')[2] === 11 && array_column($list['rows'], 'plan_id', 'id')[3] > 0 && $list['rows'][0]['receipt_indicators']['paper_received'] !== null, 'List with card and plan: ' . json_encode($list['rows'][0]));
    check($http('logbook.php?resource=x')[0] === 422 && $http('logbook.php', ['a' => 1])[0] === 405, 'Unknown list or method refused');
    $made = $http('qso-log.php', ['action' => 'create', 'qso' => $new(['call' => 'W1AW', 'time_on' => '2026-05-01 00:00'])]);
    check($made[0] === 200 && $made[1]['data']['result']['state'] === 'saved' && $made[1]['data']['total'] === 9, 'Added: ' . substr($made[2], 0, 300));
    $id = $made[1]['data']['result']['id'];
    $edit = $http('qso-log.php?edit=' . $id)[1]['data'];
    check($edit['fields']['call'] === 'W1AW' && $edit['fields']['dxcc'] === 291 && $edit['links'] === [], 'Editor values');
    check($http('qso-log.php', ['action' => 'update', 'id' => $id, 'qso' => ['freq_mhz' => '7.074', 'band' => ''] + $edit['fields']])[1]['data']['result']['state'] === 'saved' && $http('logbook.php?band=40m&keyword=W1AW')[1]['data']['meta']['total'] === 1, 'Edited, band follows the frequency');
    check($http('qso-log.php', ['action' => 'delete', 'id' => $id])[1]['data']['total'] === 8 && $http('qso-log.php', ['action' => 'delete', 'id' => 2])[0] === 422 && $http('qso-log.php', ['action' => 'nothing'])[0] === 422, 'Deleted; refused while a card belongs to it');
    file_put_contents($root . '/in.adi', adif_document([['CALL' => 'F5AAA', 'QSO_DATE' => '20260601', 'TIME_ON' => '0100', 'BAND' => '20m', 'MODE' => 'CW']]));
    $import = $http('qso-log.php', ['data' => json_encode(['action' => 'import', 'station_id' => $home, 'commit' => true]), 'adif' => new CURLFile($root . '/in.adi', 'text/plain', 'in.adi')], null, true);
    check($import[0] === 200 && $import[1]['data']['report']['new'] === 1, 'ADIF uploaded: ' . substr($import[2], 0, 300));
    $export = $http('qso-log.php?export=1&since=2026-06-01&until=2026-06-01');
    check($export[0] === 200 && count(adif_parse($export[2])['records']) === 1 && str_contains($export[2], '<STATION_CALLSIGN:7>BA1TEST'), 'ADIF downloaded with the station call sign: ' . substr($export[2], 0, 400));
    check($http('qso-map.php?band=40m')[1]['data']['squares'][0]['grid'] === 'PM95' && $http('qso-log.php?stats=1')[1]['data']['totals']['qsos'] === 9 && $http('dxcc.php')[0] === 200, 'Map, statistics and DXCC answer');
    check(!preg_match('/(Fatal error|Warning|Notice|Deprecated)/', (string) file_get_contents($root . '/server.err')), 'No PHP messages: ' . substr((string) file_get_contents($root . '/server.err'), -800));
    echo "PASS: LogBook — stations, add / edit / delete, numbering, ADIF import and export, receipts, CSV, filters, statistics, map and the endpoints ($checks checks)\n";
} finally {
    if ($process) { proc_terminate($process); proc_close($process); }
    if ($root) { $wipe = static function (string $dir) use (&$wipe): void { foreach (scandir($dir) ?: [] as $f) { if ($f === '.' || $f === '..') continue; $p = $dir . '/' . $f; is_dir($p) ? $wipe($p) : @unlink($p); } @rmdir($dir); }; $wipe($root); }
    try { $admin->exec("DROP DATABASE IF EXISTS `$name`"); } catch (Throwable $e) {}
}
