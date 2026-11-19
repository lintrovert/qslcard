<?php
declare(strict_types=1);
// DXCC map data (dxcc.php): current entities only (deleted ones, "none" and rows without a usable position left out),
// worked entities from the local QSO mirror (COL_DXCC in `raw`) with counts, confirmations (paper / LoTW / eQSL), bands
// and the newest 30 QSOs, other stations and remote-deleted rows ignored; Wavelog read directly while the mirror is
// empty; Wavelog not contacted at all once the entity list is cached and the mirror answers. Isolated databases only.
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function app_config(): array { return ['app' => ['site_name' => 'T'], 'wavelog' => ['callsign' => 'BA1TEST']]; }
require __DIR__ . '/runtime-key-fixture.php';
require __DIR__ . '/../backend/lib/dxcc.php';
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$remoteName = 'qsl_dxcc_r_' . bin2hex(random_bytes(4)); $localName = 'qsl_dxcc_l_' . bin2hex(random_bytes(4));
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$connect = static fn(string $db) => new PDO("mysql:host=127.0.0.1;port=3306;dbname=$db;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
try {
    $admin->exec("CREATE DATABASE `$remoteName` CHARACTER SET utf8mb4"); $admin->exec("CREATE DATABASE `$localName` CHARACTER SET utf8mb4");
    $remote = $connect($remoteName); $local = $connect($localName);
    $remote->exec('CREATE TABLE dxcc_entities (adif SMALLINT NOT NULL PRIMARY KEY, name VARCHAR(150), prefix VARCHAR(30), cqz SMALLINT, ituz SMALLINT, cont VARCHAR(5), `long` FLOAT, lat FLOAT, `end` DATETIME NULL, start DATETIME NULL)');
    $remote->exec("INSERT INTO dxcc_entities VALUES (0,'- NONE -','',0,0,'',0,0,NULL,NULL),(339,'JAPAN','JA',25,45,'AS',139.8,35.7,NULL,NULL),(321,'HONG KONG','VR',24,44,'AS',114.2,22.3,NULL,NULL),
        (24,'BOUVET','3Y/B',38,67,'AF',3.4,-54.4,NULL,NULL),(81,'GERMANY (DELETED)','DL',14,28,'EU',10,51,'1990-10-02 00:00:00',NULL),(500,'NOWHERE','ZZ',1,1,'XX',999,999,NULL,NULL)");
    $remote->exec('CREATE TABLE TABLE_HRD_CONTACTS_V01 (COL_PRIMARY_KEY INT PRIMARY KEY, station_id INT, COL_CALL VARCHAR(32), COL_TIME_ON DATETIME, COL_BAND VARCHAR(10), COL_MODE VARCHAR(20), COL_SUBMODE VARCHAR(20), COL_QSL_RCVD VARCHAR(2), COL_EQSL_QSL_RCVD VARCHAR(2), COL_DXCC INT, COL_LOTW_QSL_RCVD VARCHAR(2))');
    $remote->exec("INSERT INTO TABLE_HRD_CONTACTS_V01 VALUES (1,1,'JA1AAA','2026-05-01 08:44:00','20m','FT8',NULL,'N','N',339,'Y'),(2,1,'VR2ZZZ','2026-11-18 10:45:00','40m','SSB',NULL,'N','N',321,'N'),(3,2,'DL1XX','2026-01-01 00:00:00','20m','CW',NULL,'Y','N',81,'N')");
    $local->exec(file_get_contents(__DIR__ . '/../database/qso-log.sql'));
    $bridge = ['enabled' => true, 'station_ids' => [1], 'database' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $remoteName, 'username' => $user, 'password' => $pass]];
    $opened = 0; $open = static function () use (&$opened, $remote): PDO { $opened++; return $remote; };

    // mirror still empty: Wavelog itself; only current entities with a position
    $data = dxcc_map_data($local, $open, $bridge);
    check(array_column($data['entities'], 'adif') === [24, 321, 339], 'Current entities with a position, by name: ' . json_encode(array_column($data['entities'], 'adif')));
    check($data['from'] === 'wavelog' && $data['totals'] === ['entities' => 3, 'worked' => 2, 'confirmed' => 1], 'From Wavelog while the mirror is empty: ' . json_encode($data['totals']));
    $byAdif = array_column($data['entities'], null, 'adif');
    check($byAdif[339]['cont'] === 'AS' && $byAdif[339]['cqz'] === 25 && $byAdif[339]['lat'] === 35.7 && $byAdif[339]['worked']['qsos'][0] === ['call' => 'JA1AAA', 'time' => '2026-05-01 08:44', 'band' => '20m', 'mode' => 'FT8', 'qsl' => false, 'lotw' => true, 'eqsl' => false], 'Japan: ' . json_encode($byAdif[339]));
    check($byAdif[24]['worked'] === null, 'Bouvet not worked');
    check($opened === 1, 'One Wavelog connection for the list and the QSOs');

    // the mirror: COL_DXCC from `raw`; other stations and remote-deleted rows ignored; newest 30 listed
    $source = receipt_source($bridge); $ins = $local->prepare('INSERT INTO qsl_log_qsos (source,remote_id,origin,sync_state,station_id,call_sign,time_on,band,mode,submode,qsl_rcvd,eqsl_rcvd,raw,row_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $add = static function (int $id, int $station, string $call, string $time, string $band, string $mode, int $dxcc, string $qsl = 'N', string $eqsl = 'N', string $lotw = 'N', string $state = 'synced', string $submode = '') use ($ins, $source) {
        $raw = json_encode(['COL_CALL' => $call, 'COL_DXCC' => (string) $dxcc, 'COL_LOTW_QSL_RCVD' => $lotw]);
        $ins->execute([$source, $id, 'wavelog', $state, $station, $call, $time, $band, $mode, $submode, $qsl, $eqsl, $raw, hash('sha256', $raw)]);
    };
    for ($i = 0; $i < 35; $i++) $add(100 + $i, 1, 'JA' . $i, sprintf('2026-03-%02d 12:%02d:00', 1 + intdiv($i, 2), $i), $i % 2 ? '15m' : '20m', 'FT8', 339, $i === 3 ? 'Y' : 'N');
    $add(200, 1, 'VR2ZZZ', '2026-11-18 10:45:00', '40m', 'SSB', 321, 'N', 'Y');
    $add(201, 2, 'BV9X', '2026-11-18 10:45:00', '40m', 'SSB', 24);                                // another station
    $add(202, 1, 'GONE', '2026-11-18 10:45:00', '40m', 'SSB', 24, 'N', 'N', 'N', 'remote_deleted');  // deleted in Wavelog
    $add(203, 1, 'NODX', '2026-11-18 10:45:00', '40m', 'SSB', 0);                                 // no entity
    $add(204, 1, 'JA0LAST', '2026-12-01 00:00:00', '6m', 'MFSK', 339, 'N', 'N', 'N', 'synced', 'FT4');
    $opened = 0;
    $data = dxcc_map_data($local, $open, $bridge); $byAdif = array_column($data['entities'], null, 'adif');
    check($data['from'] === 'mirror' && $opened === 0, 'Mirror answers and the entity list is cached: Wavelog not contacted (' . $opened . ')');
    $japan = $byAdif[339]['worked'];
    check($japan['count'] === 36 && $japan['confirmed'] === 1 && count($japan['qsos']) === DXCC_RECENT_QSOS && $japan['qsos'][0]['call'] === 'JA0LAST' && $japan['qsos'][0]['mode'] === 'FT4', 'Japan from the mirror: ' . json_encode(['count' => $japan['count'], 'confirmed' => $japan['confirmed'], 'first' => $japan['qsos'][0]]));
    check($japan['bands'] === ['6m', '20m', '15m'], 'Bands once each, newest first: ' . json_encode($japan['bands']));
    check($byAdif[321]['worked']['confirmed'] === 1 && $byAdif[321]['worked']['qsos'][0]['eqsl'] === true, 'eQSL counts as confirmed');
    check($byAdif[24]['worked'] === null && $data['totals'] === ['entities' => 3, 'worked' => 2, 'confirmed' => 2], 'Other station and deleted rows ignored: ' . json_encode($data['totals']));
    echo "PASS: DXCC map data — current entities with a position only (deleted, none and bad positions left out), worked entities from the QSO mirror with counts, paper / LoTW / eQSL confirmations, bands and the newest 30 QSOs, other stations and Wavelog-deleted rows ignored, Wavelog read while the mirror is empty and not contacted once the list is cached. Isolated databases only.\n";
} finally { foreach ([$remoteName, $localName] as $db) { try { $admin->exec("DROP DATABASE IF EXISTS `$db`"); } catch (Throwable $e) {} } }
