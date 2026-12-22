<?php
declare(strict_types=1);
// The encrypted local cache (round trip, no plain text on disk, key / owner isolation, tampering, expiry, size and file
// limits) and the log's own queries: a list page takes two bounded queries whatever the size of the log, pages do not
// overlap, filters are exact to the minute, marks for a whole page take one query, and card snapshots are written in
// one statement per batch. Isolated database and folder only.
require __DIR__ . '/../backend/lib/schema.php';
require __DIR__ . '/../backend/lib/local-cache.php';
require __DIR__ . '/log-fixture.php';
function app_config(): array { return ['app' => ['admin_token' => 'fixture'], 'db' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => 'qsl_perf_fixture']]; }
function perf_check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
class PerfPDO extends PDO {
    public int $prepared = 0;
    public function prepare(string $query, array $options = []): PDOStatement|false { $this->prepared++; return parent::prepare($query, $options); }
}
$name = 'qsl_perf_' . bin2hex(random_bytes(5)); $root = sys_get_temp_dir() . '/' . $name;
$pdo = new PerfPDO('mysql:host=127.0.0.1;charset=utf8mb4', getenv('QSL_TEST_DB_USER') ?: 'root', getenv('QSL_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
try {
    mkdir($root . '/backend/tenant-config', 0700, true);
    file_put_contents($root . '/backend/tenant-config/.vault-runtime.php', '<?php return ' . var_export(base64_encode(random_bytes(32)), true) . ';');
    qsl_cache_write('fixture', 'owner-a', ['private' => 'private-fixture-only'], 10, $root);
    perf_check(qsl_cache_read('fixture', 'owner-a', $root)['data']['private'] === 'private-fixture-only', 'Encrypted cache roundtrip');
    $path = qsl_cache_path('fixture', 'owner-a', $root); $cipher = file_get_contents($path);
    perf_check(!str_contains($cipher, 'private-fixture-only'), 'Cache plaintext leakage');
    perf_check(qsl_cache_read('fixture', 'owner-b', $root) === null, 'Cache key isolation');
    file_put_contents(qsl_cache_path('fixture', 'owner-b', $root), $cipher); perf_check(qsl_cache_read('fixture', 'owner-b', $root) === null, 'Ciphertext transplant rejected');
    $cipher[2] = $cipher[2] === 'A' ? 'B' : 'A'; file_put_contents($path, $cipher); perf_check(qsl_cache_read('fixture', 'owner-a', $root) === null, 'Tampered cache falls back');
    $expired = vault_encrypt_bytes(json_encode(['created' => time() - 20, 'expires' => time() - 10, 'data' => ['private' => 'expired']]), vault_runtime_key($root), 'qsl-cache:v1:fixture:' . hash('sha256', 'owner-a'));
    file_put_contents($path, $expired); perf_check(qsl_cache_read('fixture', 'owner-a', $root) === null, 'Expiry enforced');
    qsl_cache_write('fixture', 'too-large', ['value' => str_repeat('x', 5 * 1024 * 1024)], 10, $root);
    perf_check(qsl_cache_read('fixture', 'too-large', $root) === null, 'Oversized entry not cached');
    for ($i = 0; $i < 260; $i++) qsl_cache_write('fixture', 'limit-' . $i, ['value' => $i], 10, $root);
    perf_check(count(glob($root . '/backend/cache/*.cache')) === 256, 'Cache file cap enforced');

    $pdo->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4"); $pdo->exec("USE `$name`"); $pdo->exec("SET time_zone='+00:00'");
    ensure_qsl_schema($pdo, dirname(__DIR__));
    fixture_station($pdo, 1, 'BA1TEST'); fixture_station($pdo, 2, 'VR2JOE');
    $pdo->beginTransaction();
    for ($i = 1; $i <= 63; $i++) fixture_qso($pdo, $i, $i === 63 ? 2 : 1, $i % 2 === 0 ? 'BG5TEST' : 'JA1TEST', '2026-10-' . sprintf('%02d', 1 + $i % 30) . ' 12:00', '20m', 'SSB',
        ['SUBMODE' => 'USB', 'GRIDSQUARE' => 'OM89', 'FREQ' => '14.074391', 'QSL_RCVD' => $i === 1 ? 'N' : 'Y', 'QSLRDATE' => '20261101']);
    $pdo->commit();
    qso_log_key($pdo); station_ids($pdo);   // read once per request
    $query = ['station_id' => '1', 'page' => 1, 'per_page' => 25];
    $count = static function (callable $work) use ($pdo): array { $pdo->prepared = 0; $result = $work(); return [$pdo->prepared, $result]; };
    [$small, $first] = $count(static fn() => logbook_page($pdo, 'qso', $query));
    perf_check($first['data'][0]['frequency_hz'] === 14074391 && $first['data'][0]['frequency_rx_hz'] === null, 'Raw Hz fields retained');
    perf_check($small <= 4 && count($first['data']) === 25 && $first['meta']['total'] === 62, 'A page takes a few bounded queries: ' . $small);
    $second = logbook_page($pdo, 'qso', ['page' => 2] + $query);
    perf_check(!array_intersect(array_column($first['data'], 'id'), array_column($second['data'], 'id')), 'Stable nonoverlapping pages');
    perf_check(logbook_page($pdo, 'qso', $query, 'bg5')['meta']['total'] === 31, 'Call sign filter ignores case');
    perf_check(logbook_page($pdo, 'qso', $query, '%_')['meta']['total'] === 0, 'Wildcards are plain characters');
    perf_check(logbook_page($pdo, 'qso', $query + ['qso_since' => '2026-10-01', 'qso_until' => '2026-10-01'])['meta']['total'] === 2, 'Inclusive date range');
    $time = static fn(int $id, string $at) => $pdo->exec("UPDATE qsl_log_qsos SET time_on='$at' WHERE qso_id=$id");
    $time(30, '2026-10-01 12:00:59'); $time(60, '2026-10-01 12:01:00');
    $minute = logbook_page($pdo, 'qso', $query + ['qso_since' => '2026-10-01 12:00', 'qso_until' => '2026-10-01 12:00']);
    perf_check($minute['meta']['total'] === 1 && $minute['data'][0]['id'] === 30, 'End minute includes second 59 but excludes next minute');
    $time(30, '2026-10-01 23:59:59'); $time(60, '2026-10-02 00:00:00');
    perf_check(logbook_page($pdo, 'qso', $query + ['qso_since' => '2026-10-01T23:59', 'qso_until' => '2026-10-01 23:59'])['meta']['total'] === 1, 'Minute endpoint crosses midnight correctly');
    perf_check(logbook_page($pdo, 'confirmation', $query)['meta']['total'] === 61, 'Received cards only');
    [$queries, $marks] = $count(static fn() => logbook_indicators($pdo, array_column($first['data'], 'id')));
    perf_check($queries === 1 && count($marks) === 25, 'All marks of a page in one query');

    [$queries] = $count(static fn() => card_qso_snapshot($pdo, logbook_rows($pdo, null, range(1, 63))));
    perf_check($queries === 2 && (int) $pdo->query('SELECT COUNT(*) FROM qsl_qso_snapshots')->fetchColumn() === 63, 'Snapshots read and written in one statement each: ' . $queries);
    // the filters use the log's indexes, also in a large log
    $plan = $pdo->query("EXPLAIN SELECT qso_id FROM qsl_log_qsos WHERE source='" . qso_log_key($pdo) . "' AND call_sign='JA9NONE'")->fetch();
    perf_check(($plan['key'] ?? null) !== null, 'Call sign look-up uses an index: ' . json_encode($plan));
    echo "PASS: encrypted bounded local cache, tamper / expiry / owner isolation, log pages in a few queries, exact date, minute and call sign filters, one query for the marks, batch snapshots. Local fixtures only.\n";
} finally {
    $pdo->exec("DROP DATABASE IF EXISTS `$name`");
    if (is_dir($root) && str_starts_with(realpath($root), realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'qsl_perf_')) { foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname()); rmdir($root); }
}
