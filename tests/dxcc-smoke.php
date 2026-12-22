<?php
declare(strict_types=1);
// DXCC map data (dxcc.php): every current entity of the bundled country file with its position, worked entities from the
// log (the QSO's DXCC number, else the call sign's) with counts, confirmations (paper / LoTW / eQSL), bands and the
// newest 30 QSOs, all stations counted, QSOs without an entity and other logs left out. Isolated database only.
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
require __DIR__ . '/../backend/lib/dxcc.php';
require __DIR__ . '/log-fixture.php';
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$name = 'qsl_dxcc_' . bin2hex(random_bytes(4));
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
try {
    $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
    $pdo = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$name;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    foreach (['stations.sql', 'qso-log.sql'] as $file) $pdo->exec(file_get_contents(__DIR__ . '/../database/' . $file));

    // the bundled country file: current entities once each, by name, with a position
    $data = dxcc_map_data($pdo); $entities = $data['entities']; $byAdif = array_column($entities, null, 'adif');
    check(array_keys($data) === ['entities', 'totals'] && $data['totals'] === ['entities' => count($entities), 'worked' => 0, 'confirmed' => 0], 'Empty log: nothing worked: ' . json_encode($data['totals']));
    check(count($entities) >= 335 && count($entities) <= 345 && count($byAdif) === count($entities), 'Current entities once each: ' . count($entities));
    $names = array_column($entities, 'name'); $sorted = $names; sort($sorted, SORT_STRING);
    check($names === $sorted && !in_array('Sicily', $names, true) && !in_array('Shetland Islands', $names, true), 'Sorted by name, without areas that are no DXCC entities');
    foreach ($entities as $e) check($e['worked'] === null && abs($e['lat']) <= 90 && abs($e['lon']) <= 180 && $e['adif'] > 0 && in_array($e['cont'], DXCC_CONTINENTS, true), 'Entity: ' . json_encode($e));
    $japan = $byAdif[339];
    check($japan['name'] === 'Japan' && $japan['prefix'] === 'JA' && $japan['cont'] === 'AS' && $japan['cqz'] === 25 && $japan['ituz'] === 45 && $japan['lon'] > 130 && $japan['lon'] < 145, 'Japan (east longitude positive): ' . json_encode($japan));

    // rules the file cannot express: KG4 + two letters only is Guantanamo Bay, /R and /C after 3D2 are Rotuma and Conway Reef
    foreach (['KG4AB' => 105, 'KG4AB/P' => 105, 'K1XYZ/KG4' => 105, 'KG4/K1XYZ' => 105, 'KG4ABC' => 291, 'KG4ABC/P' => 291, 'KG4A' => 291, 'KG4V' => 291, '3D2AB' => 176, '3D2AB/R' => 460, '3D2AB/C' => 489, '3D2AB/P' => 176, 'VR2/BA1ABC' => 321, 'BA1ABC/VR2' => 321] as $call => $adif)
        check((dxcc_lookup($call)['adif'] ?? 0) === $adif, "$call → $adif: " . json_encode(dxcc_lookup($call)));
    $us = dxcc_lookup('KG4ABC');
    check($us['cqz'] === 5 && $us['ituz'] === 8 && $us['cont'] === 'NA', 'KG4ABC: zones of district 4: ' . json_encode($us));

    // the log
    fixture_station($pdo, 1, 'BA1TEST', 'OL72'); fixture_station($pdo, 2, 'BA1TEST/P');
    for ($i = 0; $i < 35; $i++) fixture_qso($pdo, 100 + $i, 1, 'JA1A' . chr(65 + $i % 26), sprintf('2026-03-%02d 12:%02d', 1 + intdiv($i, 2), $i), $i % 2 ? '15m' : '20m', 'FT8', $i === 3 ? ['QSL_RCVD' => 'Y'] : []);
    fixture_qso($pdo, 200, 1, 'VR2ZZZ', '2026-11-18 10:45', '40m', 'SSB', ['EQSL_QSL_RCVD' => 'Y']);
    fixture_qso($pdo, 201, 2, 'BV9X', '2026-11-18 10:45', '40m', 'SSB', ['LOTW_QSL_RCVD' => 'Y']);           // another station of the account counts too
    fixture_qso($pdo, 202, 1, 'BG0AA', '2026-11-18 10:45', '40m', 'SSB', ['DXCC' => '24']);                  // the logged DXCC number wins over the call sign
    fixture_qso($pdo, 203, 1, 'R1ANM/MM', '2026-11-18 10:45', '40m', 'SSB');                                  // at sea: no entity
    fixture_qso($pdo, 204, 1, 'JA0LAST', '2026-12-01 00:00', '6m', 'MFSK', ['SUBMODE' => 'FT4']);
    fixture_qso($pdo, 205, 1, 'DL1XX', '2026-11-18 10:45', '40m', 'CW');
    $pdo->exec("UPDATE qsl_log_qsos SET source='" . str_repeat('9', 64) . "' WHERE qso_id=205");             // not this account's log
    $data = dxcc_map_data($pdo); $byAdif = array_column($data['entities'], null, 'adif');
    $japan = $byAdif[339]['worked'];
    check($japan['count'] === 36 && $japan['confirmed'] === 1 && count($japan['qsos']) === DXCC_RECENT_QSOS, 'Japan: ' . json_encode(['count' => $japan['count'], 'confirmed' => $japan['confirmed'], 'listed' => count($japan['qsos'])]));
    check($japan['qsos'][0] === ['call' => 'JA0LAST', 'time' => '2026-12-01 00:00', 'band' => '6m', 'mode' => 'FT4', 'qsl' => false, 'lotw' => false, 'eqsl' => false], 'Newest first, mode as known: ' . json_encode($japan['qsos'][0]));
    check($japan['bands'] === ['6m', '20m', '15m'], 'Bands once each, newest first: ' . json_encode($japan['bands']));
    check($byAdif[321]['worked']['confirmed'] === 1 && $byAdif[321]['worked']['qsos'][0]['eqsl'] === true, 'eQSL counts as confirmed');
    check($byAdif[386]['worked']['confirmed'] === 1 && $byAdif[386]['worked']['qsos'][0]['lotw'] === true, 'Other station, LoTW counts as confirmed');
    check($byAdif[24]['worked']['count'] === 1 && $byAdif[318]['worked'] === null, 'The DXCC number in the log wins');
    check($byAdif[230]['worked'] === null && $data['totals']['worked'] === 4 && $data['totals']['confirmed'] === 3, 'Another log and QSOs without an entity left out: ' . json_encode($data['totals']));
    echo "PASS: DXCC map data — " . count($data['entities']) . " current entities from the bundled country file with positions, worked entities from the log (DXCC number first, then the call sign) with counts, paper / LoTW / eQSL confirmations, bands and the newest 30 QSOs, every station counted, other logs and maritime QSOs left out. Isolated database only.\n";
} finally { try { $admin->exec("DROP DATABASE IF EXISTS `$name`"); } catch (Throwable $e) {} }
