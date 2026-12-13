<?php
declare(strict_types=1);
// Operation log retention and archives (backend/lib/audit-archive.php, api/audit-archive.php), on isolated databases:
// keep-forever default (nothing moves), period checks, the expiry edge (a minute past the period moves, a minute short
// stays), moved records leave the live log in the same transaction, the move is itself logged (system or owner), each
// account's own schema only, merging into a month already archived, a new part past the size limit, an archive whose
// checksum fails stops the move (live records stay) and the readback, readback by date range with filters and 50-a-page
// cursors, CSV (BOM, oldest first, no spreadsheet formulas), the platform log with account names, both tables in the
// backup manifest; then over HTTP: sign-in, defaults, refused periods, save and move with audit, readback, CSV download,
// the platform log for the system administrator only (a member gets 403 and only their own business log).
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function refused(callable $call, string $message, string $class = InvalidArgumentException::class): void {
    try { $call(); } catch (Throwable $error) { check($error instanceof $class, $message . ' (' . get_class($error) . ': ' . $error->getMessage() . ')'); return; }
    check(false, $message . ' (accepted)');
}
$suffix = bin2hex(random_bytes(5)); $nameA = 'qsl_audit_a_' . $suffix; $nameB = 'qsl_audit_b_' . $suffix; $nameSite = 'qsl_audit_site_' . $suffix;
$root = sys_get_temp_dir() . '/qsl_audit_' . $suffix; $server = null; $memberSchema = null;
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, $opts);
function app_config(): array { return ['app' => ['admin_token' => 'fixture'], 'db' => []]; }
require __DIR__ . '/../backend/lib/schema.php';
require __DIR__ . '/../backend/lib/business-audit.php';
require __DIR__ . '/../backend/lib/platform-audit.php';
require __DIR__ . '/../backend/lib/audit-archive.php';

/** Business record $minutes minutes old. */
function old_record(PDO $pdo, int $minutes, string $entity = 'card', string $actor = 'owner', array $details = ['fields' => ['address']]): int {
    $pdo->prepare('INSERT INTO qsl_business_audit (actor,entity,entity_id,action,details,created_at) VALUES (?,?,?,?,?,UTC_TIMESTAMP()-INTERVAL ? MINUTE)')
        ->execute([$actor, $entity, '7', $entity === 'card' ? 'card_update' : 'settings_map', json_encode($details), $minutes]);
    return (int) $pdo->lastInsertId();
}
function live_ids(PDO $pdo, string $table = 'qsl_business_audit'): array { return array_map('intval', $pdo->query("SELECT id FROM $table ORDER BY id")->fetchAll(PDO::FETCH_COLUMN)); }
/** [status, decoded JSON, raw body, lower-case headers] */
function http(string $path, ?array $body = null, string $token = 'isolated-test-token', string $method = 'GET'): array {
    global $port;
    $c = curl_init('http://127.0.0.1:' . $port . '/public/api/' . $path);
    $headers = ['Content-Type: application/json']; if ($token !== '') $headers[] = 'X-Admin-Token: ' . $token;
    $responseHeaders = [];
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $headers, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HEADERFUNCTION => static function ($c, $line) use (&$responseHeaders) { $p = strpos($line, ':'); if ($p) $responseHeaders[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1)); return strlen($line); }]);
    if ($body !== null) curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($body));
    $raw = (string) curl_exec($c); $status = curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
    return [$status, json_decode($raw, true), $raw, $responseHeaders];
}

try {
    foreach ([$nameA, $nameB] as $name) $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
    $a = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$nameA;charset=utf8mb4", $user, $pass, $opts); ensure_qsl_schema($a, dirname(__DIR__));
    $b = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$nameB;charset=utf8mb4", $user, $pass, $opts); ensure_qsl_schema($b, dirname(__DIR__));
    $day = 1440;

    // ---- the backup takes both tables (every table in the manifest)
    $manifest = array_merge(...array_values(array_map('array_keys', qsl_schema_manifest())));
    check(in_array('qsl_audit_retention', $manifest, true) && in_array('qsl_audit_archives', $manifest, true), 'Both tables in the schema manifest (backed up)');

    // ---- period checks
    foreach ([0, 30, 365, 3650] as $ok) check(audit_retention_days($ok) === $ok, "Period $ok accepted");
    foreach ([29, 3651, -1, '365', 365.0, null, true] as $bad) refused(static fn() => audit_retention_days($bad), 'Period refused: ' . json_encode($bad));
    refused(static fn() => audit_retention($a, 'security'), 'Unknown log refused');

    // ---- default: every record kept
    $expired = [old_record($a, 400 * $day), old_record($a, 365 * $day + 1, 'settings')];
    $kept = [old_record($a, 365 * $day - 1), old_record($a, 30 * $day), old_record($a, 0)];
    $bIds = [old_record($b, 900 * $day), old_record($b, 5)];
    check(audit_retention($a, 'business') === ['retention_days' => 0, 'last_run_at' => null, 'last_moved' => 0], 'Keep-forever default');
    check(audit_archive_run($a, 'business') === 0 && live_ids($a) === array_merge($expired, $kept) && audit_archive_list($a, 'business') === [], 'Nothing moves by default');

    // ---- a year: a minute past moves, a minute short stays; the move is logged by the system; the other account untouched
    check(audit_retention_save($a, 'business', 365) === true && audit_retention_save($a, 'business', 365) === false, 'Save reports a change once');
    check(audit_archive_run($a, 'business') === 2, 'Two expired records moved');
    $live = live_ids($a);
    check(array_slice($live, 0, 3) === $kept && count($live) === 4, 'Unexpired records untouched: ' . json_encode($live));
    $note = $a->query("SELECT actor,entity,entity_id,details FROM qsl_business_audit WHERE action='audit_archive'")->fetch();
    check($note && $note['actor'] === 'system' && $note['entity'] === 'settings' && json_decode($note['details'], true) === ['count' => 2], 'The move itself logged by the system: ' . json_encode($note));
    $state = audit_retention($a, 'business');
    check($state['retention_days'] === 365 && $state['last_moved'] === 2 && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) $state['last_run_at']), 'Last run recorded: ' . json_encode($state));
    check(live_ids($b) === $bIds && (int) $b->query('SELECT COUNT(*) FROM qsl_audit_archives')->fetchColumn() === 0, 'Another account\'s log untouched');
    $list = audit_archive_list($a, 'business');
    check(array_sum(array_column($list, 'count')) === 2 && count($list) === ((substr(gmdate('Y-m', time() - 400 * 86400), 0, 7) === substr(gmdate('Y-m', time() - 365 * 86400 - 60), 0, 7)) ? 1 : 2), 'Archived months listed: ' . json_encode($list));
    check(audit_archive_run($a, 'business') === 0 && (int) $a->query("SELECT COUNT(*) FROM qsl_business_audit WHERE action='audit_archive'")->fetchColumn() === 1, 'A run with nothing expired moves and logs nothing');

    // ---- merging into a month already archived (fixed month, so the test does not depend on today's date)
    $insertAt = $a->prepare('INSERT INTO qsl_business_audit (actor,entity,entity_id,action,details,created_at) VALUES (?,?,?,?,?,?)');
    $at = static function (string $time, string $entity = 'card', string $actor = 'owner') use ($a, $insertAt): int {
        $insertAt->execute([$actor, $entity, '9', $entity === 'card' ? 'card_update' : 'settings_map', json_encode(['fields' => ['sent_date']]), $time]); return (int) $a->lastInsertId();
    };
    $march = [$at('2023-03-01 00:00:00'), $at('2023-03-31 23:59:59', 'settings')];
    check(audit_archive_run($a, 'business') === 2, 'March moved');
    $first = $a->query("SELECT row_count,part FROM qsl_audit_archives WHERE log='business' AND period='2023-03'")->fetchAll();
    $march[] = $at('2023-03-15 12:00:00');
    check(audit_archive_run($a, 'business') === 1, 'Late March record moved');
    $merged = $a->query("SELECT row_count,part,first_id,last_id,first_at,last_at FROM qsl_audit_archives WHERE log='business' AND period='2023-03'")->fetchAll();
    check($first === [['row_count' => 2, 'part' => 1]] && count($merged) === 1 && (int) $merged[0]['row_count'] === 3 && (int) $merged[0]['first_id'] === min($march) && (int) $merged[0]['last_id'] === max($march)
        && $merged[0]['first_at'] === '2023-03-01 00:00:00' && $merged[0]['last_at'] === '2023-03-31 23:59:59', 'Merged into the same month: ' . json_encode($merged));

    // ---- a new part once a month's text passes the limit
    $big = str_repeat('x', 60000); $bigIds = [];
    $insertBig = $a->prepare("INSERT INTO qsl_business_audit (actor,entity,entity_id,action,details,created_at) VALUES ('owner','card','1','card_update',?,'2023-03-20 10:00:00')");
    for ($i = 0; $i < 145; $i++) { $insertBig->execute([json_encode(['fields' => [$big . $i]])]); $bigIds[] = (int) $a->lastInsertId(); }
    check(audit_archive_run($a, 'business') === 145, 'Large records moved');
    $parts = $a->query("SELECT part,row_count,text_bytes FROM qsl_audit_archives WHERE log='business' AND period='2023-03' ORDER BY part")->fetchAll();
    check(count($parts) === 2 && (int) $parts[0]['row_count'] === 3 && (int) $parts[1]['row_count'] === 145 && (int) $parts[1]['text_bytes'] > AUDIT_ARCHIVE_PART_BYTES, 'Second part past the size limit: ' . json_encode($parts));
    $a->exec('DELETE FROM qsl_audit_archives WHERE part=2');   // keep the rest of the test small

    // ---- a failed checksum: the move stops, the record stays live; the readback refuses that month
    $good = $a->query("SELECT payload_sha256 FROM qsl_audit_archives WHERE period='2023-03'")->fetchColumn();
    $a->exec("UPDATE qsl_audit_archives SET payload_sha256=REPEAT('0',64) WHERE period='2023-03'");
    $stuck = $at('2023-03-10 08:00:00');
    refused(static fn() => audit_archive_run($a, 'business'), 'Corrupt archive stops the move', RuntimeException::class);
    check(in_array($stuck, live_ids($a), true) && (int) $a->query("SELECT row_count FROM qsl_audit_archives WHERE period='2023-03'")->fetchColumn() === 3, 'Record stays live, archive unchanged');
    refused(static fn() => audit_archive_read($a, 'business', ['from' => '2023-03-01', 'to' => '2023-03-31']), 'Corrupt archive refused on read', RuntimeException::class);
    $a->prepare("UPDATE qsl_audit_archives SET payload_sha256=? WHERE period='2023-03'")->execute([$good]);
    check(audit_archive_run($a, 'business') === 1 && !in_array($stuck, live_ids($a), true), 'Moves again once the archive checks out');

    // ---- readback: range, filters, 50 a page newest first, shape of the live list
    $june = [];
    for ($i = 0; $i < 120; $i++) $june[] = $at(sprintf('2023-06-%02d %02d:00:00', 1 + intdiv($i, 24), $i % 24), $i % 3 === 0 ? 'settings' : 'card', $i === 5 ? '=HYPERLINK("x")' : 'owner');
    $at('2023-07-01 00:00:00');
    check(audit_archive_run($a, 'business') === 121, 'June and July moved');
    $page = audit_archive_read($a, 'business', ['from' => '2023-06-01', 'to' => '2023-06-30']);
    $ids = array_map('intval', array_column($page['items'], 'id'));
    $expect = array_reverse($june);
    check($ids === array_slice($expect, 0, 50) && $page['next_before'] === (string) $expect[49] && isset($page['actions']['card_update']), 'First page: newest 50 of June');
    $item = $page['items'][0];
    check(array_keys($item) === ['id', 'actor', 'entity', 'entity_id', 'action', 'details', 'created_at'] && $item['details'] === ['fields' => ['sent_date']] && preg_match('/^2023-06-05T23:00:00Z$/', $item['created_at']), 'Live-list shape: ' . json_encode($item));
    $all = $ids; $before = $page['next_before'];
    while ($before !== null) { $next = audit_archive_read($a, 'business', ['from' => '2023-06-01', 'to' => '2023-06-30', 'before' => $before]); $all = array_merge($all, array_map('intval', array_column($next['items'], 'id'))); $before = $next['next_before']; }
    check($all === $expect, 'Every June record once, in order, over three pages');
    $settings = audit_archive_read($a, 'business', ['from' => '2023-06-01', 'to' => '2023-06-30', 'entity' => 'settings']);
    check(count($settings['items']) === 40 && $settings['next_before'] === null && !array_diff(array_unique(array_column($settings['items'], 'entity')), ['settings']), 'Category filter');
    $day2 = audit_archive_read($a, 'business', ['from' => '2023-06-02', 'to' => '2023-06-02']);
    check(array_map('intval', array_column($day2['items'], 'id')) === array_reverse(array_slice($june, 24, 24)), 'One day only');
    $span = audit_archive_read($a, 'business', ['from' => '2023-03-01', 'to' => '2023-07-31', 'entity' => 'settings']);
    check(count($span['items']) === 41 && $span['items'][0]['created_at'] === '2023-06-05T21:00:00Z', 'Across months, newest first');
    check(audit_archive_read($a, 'business', ['from' => '2024-01-01', 'to' => '2024-01-31']) === ['items' => [], 'next_before' => null, 'actions' => business_audit_actions()], 'Empty range');
    foreach ([['from' => '2023-06-31', 'to' => '2023-07-01'], ['from' => '2023-06-01'], ['from' => '2023-07-01', 'to' => '2023-06-01'], ['from' => '2023/06/01', 'to' => '2023-06-30'],
        ['from' => '2023-06-01', 'to' => '2023-06-30', 'before' => '0'], ['from' => '2023-06-01', 'to' => '2023-06-30', 'entity' => 'Card;'], ['from' => ['x'], 'to' => '2023-06-30']] as $bad) {
        refused(static fn() => audit_archive_read($a, 'business', $bad), 'Readback refused: ' . json_encode($bad));
    }

    // ---- CSV: BOM, header, oldest first, no formulas
    $out = fopen('php://temp', 'w+b');
    check(audit_archive_csv($a, 'business', ['from' => '2023-06-01', 'to' => '2023-06-30', 'before' => '1'], $out) === 120, 'CSV counts the whole range (a page cursor is ignored)');
    rewind($out); $csv = stream_get_contents($out); fclose($out);
    check(str_starts_with($csv, "\xEF\xBB\xBF"), 'CSV starts with a BOM');
    $lines = array_map(static fn(string $l) => str_getcsv($l, ',', '"', ''), array_values(array_filter(explode("\n", substr($csv, 3)), 'strlen')));
    check($lines[0] === ['id', 'time_utc', 'actor', 'action', 'action_name', 'entity', 'entity_id', 'details'] && count($lines) === 121, 'CSV header and rows');
    check($lines[1] === [(string) $june[0], '2023-06-01 00:00:00', 'owner', 'settings_map', '修改地图设置', 'settings', '9', '{"fields":["sent_date"]}'], 'Oldest first: ' . json_encode($lines[1]));
    check($lines[6][2] === "'=HYPERLINK(\"x\")", 'A formula-looking cell is defused: ' . $lines[6][2]);

    // ---- the platform log (kept with the system administrator's schema), names looked up when read
    $memberId = str_repeat('ab', 16); $goneId = str_repeat('cd', 16);
    $a->prepare("INSERT INTO qsl_platform_users (id,username,password_hash,email,callsign,status,install_version,created_at) VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP())")
        ->execute([$memberId, 'member_x', 'x', 'x@example.test', 'BG0XYZ', 'active', str_repeat('e', 32)]);
    $insertPlatform = $a->prepare('INSERT INTO qsl_platform_audit (actor,action,target,details,created_at) VALUES (?,?,?,?,UTC_TIMESTAMP()-INTERVAL ? DAY)');
    $insertPlatform->execute(['root', 'create', $memberId, '{"method":"admin"}', 200]);
    $insertPlatform->execute(['root', 'delete_user', $goneId, '{"status":"deleted"}', 120]);
    $insertPlatform->execute([$memberId, 'invite', str_repeat('f', 64), '{"days":7}', 100]);
    $insertPlatform->execute(['root', 'registration', 'platform', '{"enabled":true}', 10]);
    check(audit_retention($a, 'platform')['retention_days'] === 0 && audit_archive_run($a, 'platform') === 0, 'Platform log kept by default');
    audit_retention_save($a, 'platform', 90);
    check(audit_archive_run($a, 'platform', 20000, 'owner') === 3, 'Platform records past 90 days moved');
    $platformLive = $a->query('SELECT actor,action,details FROM qsl_platform_audit ORDER BY id')->fetchAll();
    check(count($platformLive) === 2 && $platformLive[0]['action'] === 'registration' && $platformLive[1] === ['actor' => 'root', 'action' => 'audit_archive', 'details' => '{"count":3}'], 'Recent record kept, move logged by the administrator: ' . json_encode($platformLive));
    $from = gmdate('Y-m-d', time() - 400 * 86400); $to = gmdate('Y-m-d');
    $read = audit_archive_read($a, 'platform', ['from' => $from, 'to' => $to]);
    check(array_column($read['items'], 'action') === ['invite', 'delete_user', 'create'] && isset($read['actions']['audit_archive']), 'Platform readback newest first');
    $create = $read['items'][2];
    check($create['target_name'] === 'member_x' && $create['target_callsign'] === 'BG0XYZ' && $create['actor_name'] === null && $create['details'] === ['method' => 'admin']
        && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $create['created_at']), 'Names joined, live-list time format: ' . json_encode($create));
    check($read['items'][1]['target_name'] === null && $read['items'][1]['target'] === $goneId, 'A deleted account keeps its id');
    check(array_column(audit_archive_read($a, 'platform', ['from' => $from, 'to' => $to, 'user' => $memberId])['items'], 'action') === ['invite', 'create']
        && array_column(audit_archive_read($a, 'platform', ['from' => $from, 'to' => $to, 'action' => 'delete_user'])['items'], 'action') === ['delete_user'], 'Platform filters: account (actor or target) and action');
    refused(static fn() => audit_archive_read($a, 'platform', ['from' => $from, 'to' => $to, 'action' => 'nope']), 'Unknown platform action refused');
    refused(static fn() => audit_archive_read($a, 'platform', ['from' => $from, 'to' => $to, 'user' => 'ROOT']), 'Bad platform account refused');
    $out = fopen('php://temp', 'w+b'); audit_archive_csv($a, 'platform', ['from' => $from, 'to' => $to], $out); rewind($out);
    $rows = array_map(static fn(string $l) => str_getcsv($l, ',', '"', ''), array_values(array_filter(explode("\n", substr(stream_get_contents($out), 3)), 'strlen'))); fclose($out);
    check($rows[0] === ['id', 'time_utc', 'actor', 'action', 'action_name', 'target', 'details'] && array_column(array_slice($rows, 1), 3) === ['create', 'delete_user', 'invite'] && $rows[1][4] === '管理员创建账号', 'Platform CSV');
    check((int) $a->query("SELECT COUNT(*) FROM qsl_audit_archives WHERE log='platform'")->fetchColumn() >= 1 && array_sum(array_column(audit_archive_list($a, 'platform'), 'count')) === 3
        && array_sum(array_column(audit_archive_list($a, 'business'), 'count')) === 2 + 3 + 1 + 121, 'Each log has its own archives');

    // ==== over HTTP: a sandboxed site (token sign-in for the system administrator) plus one member
    $admin->exec("CREATE DATABASE `$nameSite` CHARACTER SET utf8mb4");
    foreach (['/public/api', '/backend/lib', '/backend/tenant-config', '/backend/cache', '/database'] as $dir) mkdir($root . $dir, 0700, true);
    require __DIR__ . '/vault-fixture.php'; copy_vault_fixture($root);
    file_put_contents($root . '/backend/tenant-config/.vault-runtime.php', '<?php return ' . var_export(base64_encode(random_bytes(32)), true) . ';');
    foreach (['public/api', 'backend/lib', 'database'] as $dir) foreach (glob(__DIR__ . '/../' . $dir . '/*') as $file) if (is_file($file)) copy($file, $root . '/' . $dir . '/' . basename($file));
    file_put_contents($root . '/backend/config.php', '<?php return ' . var_export(['db' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $nameSite, 'username' => $user, 'password' => $pass],
        'app' => ['admin_token' => 'isolated-test-token', 'admin_username' => 'rootadmin', 'timezone' => 'UTC'], 'mail' => ['enabled' => false]], true) . ';');
    $socket = stream_socket_server('tcp://127.0.0.1:0'); $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1); fclose($socket);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root], [['pipe', 'r'], ['file', $root . '/server.log', 'a'], ['file', $root . '/server.log', 'a']], $pipes, $root);
    for ($i = 0; $i < 50 && http('audit-archive.php?log=business')[0] !== 200; $i++) usleep(100000);
    $site = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$nameSite;charset=utf8mb4", $user, $pass, $opts);

    check(http('audit-archive.php?log=business', null, '')[0] === 401 && http('audit-archive.php', ['log' => 'business', 'retention_days' => 90], 'wrong', 'PUT')[0] === 401, 'Sign-in needed');
    [$status, $body] = http('audit-archive.php?log=business');
    check($status === 200 && $body['data'] === ['log' => 'business', 'retention_days' => 0, 'last_run_at' => null, 'last_moved' => 0, 'archives' => [], 'moved' => 0], 'Defaults over HTTP: ' . json_encode($body));
    check(http('audit-archive.php?log=security')[0] === 422 && http('audit-archive.php?log=business', null, 'isolated-test-token', 'DELETE')[0] === 405, 'Unknown log and method refused');
    foreach ([29, 3651, '90', null] as $bad) check(http('audit-archive.php', ['log' => 'business', 'retention_days' => $bad], 'isolated-test-token', 'PUT')[0] === 422, 'Refused over HTTP: ' . json_encode($bad));
    $siteInsert = $site->prepare("INSERT INTO qsl_business_audit (actor,entity,entity_id,action,details,created_at) VALUES ('rootadmin','card','3','card_update','{\"fields\":[\"address\"]}',?)");
    foreach (['2024-02-03 04:05:06', '2024-02-20 10:00:00', '2024-03-01 00:00:00'] as $time) $siteInsert->execute([$time]);
    $siteInsert->execute([gmdate('Y-m-d H:i:s', time() - 3600)]);
    [$status, $body, $raw] = http('audit-archive.php', ['log' => 'business', 'retention_days' => 90], 'isolated-test-token', 'PUT');
    check($status === 200 && $body['data']['retention_days'] === 90 && $body['data']['moved'] === 3 && $body['data']['last_moved'] === 3
        && array_column($body['data']['archives'], 'period') === ['2024-03', '2024-02'] && array_column($body['data']['archives'], 'count') === [1, 2], 'Saved and moved: ' . $raw);
    $notes = $site->query("SELECT actor,action,details FROM qsl_business_audit WHERE action IN ('settings_audit','audit_archive') ORDER BY id")->fetchAll();
    check($notes === [['actor' => 'token', 'action' => 'settings_audit', 'details' => '{"fields":["retention_days"]}'], ['actor' => 'token', 'action' => 'audit_archive', 'details' => '{"count":3}']], 'Change and move logged: ' . json_encode($notes));
    check(http('audit-archive.php', ['log' => 'business', 'retention_days' => 90], 'isolated-test-token', 'PUT')[1]['data']['moved'] === 0
        && (int) $site->query("SELECT COUNT(*) FROM qsl_business_audit WHERE action='settings_audit'")->fetchColumn() === 1, 'An unchanged save is not logged again');
    [$status, $body] = http('audit-archive.php?log=business&from=2024-02-01&to=2024-02-29');
    check($status === 200 && array_column($body['data']['items'], 'created_at') === ['2024-02-20T10:00:00Z', '2024-02-03T04:05:06Z'] && $body['data']['next_before'] === null, 'Readback over HTTP');
    check(http('audit-archive.php?log=business&from=2024-02-30&to=2024-03-01')[0] === 422, 'Bad date refused over HTTP');
    [$status, , $csv, $headers] = http('audit-archive.php?log=business&from=2024-01-01&to=2024-12-31&format=csv');
    check($status === 200 && str_starts_with($headers['content-type'] ?? '', 'text/csv') && ($headers['content-disposition'] ?? '') === 'attachment; filename="qsl-business-log-2024-01-01-2024-12-31.csv"'
        && str_starts_with($csv, "\xEF\xBB\xBFid,time_utc") && substr_count(trim($csv), "\n") === 3, 'CSV download: ' . json_encode($headers));
    check(http('audit-archive.php?log=business&from=2024-12-31&to=2024-01-01&format=csv')[0] === 422, 'A refused CSV range answers with its message');
    [$status, $body] = http('audit-archive.php', ['log' => 'platform', 'retention_days' => 365], 'isolated-test-token', 'PUT');
    check($status === 200 && $body['data']['log'] === 'platform' && $body['data']['retention_days'] === 365
        && $site->query("SELECT details FROM qsl_platform_audit WHERE action='audit_retention'")->fetchColumn() === '{"retention_days":365}', 'Platform period saved and logged');

    // a member: only their own business log; never the platform log
    $member = ['username' => 'member_a', 'password' => 'FixturePassword!123', 'email' => 'a@example.test', 'callsign' => 'VR2ABC'];
    [$status, $body, $raw] = http('platform.php', ['action' => 'create'] + $member, 'isolated-test-token', 'POST');
    check($status === 201, 'Member created: ' . $raw); $memberSchema = 'qsl_u_' . $body['data']['id'];
    $memberToken = http('auth.php', ['username' => 'member_a', 'password' => $member['password']], '', 'POST')[1]['data']['token'] ?? '';
    check($memberToken !== '', 'Member signed in');
    check(http('audit-archive.php?log=platform', null, $memberToken)[0] === 403 && http('audit-archive.php', ['log' => 'platform', 'retention_days' => 30], $memberToken, 'PUT')[0] === 403, 'Member refused the platform log');
    [$status, $body] = http('audit-archive.php?log=business', null, $memberToken);
    check($status === 200 && $body['data']['retention_days'] === 0 && $body['data']['archives'] === [], 'Member sees their own (empty) business log state');
    check(http('audit-archive.php', ['log' => 'business', 'retention_days' => 30], $memberToken, 'PUT')[0] === 200
        && (int) $admin->query("SELECT retention_days FROM `$memberSchema`.qsl_audit_retention WHERE log='business'")->fetchColumn() === 30
        && (int) $site->query("SELECT retention_days FROM qsl_audit_retention WHERE log='business'")->fetchColumn() === 90, 'Member period saved in their own schema only');

    echo "PASS: audit archive — $checks checks: keep-forever default, period checks, expiry edge, moved with the live delete in one transaction, move logged, own schema only, month merge, new part past the size limit, failed checksum stops move and read, readback by range / category / pages, CSV (BOM, oldest first, formulas defused), platform log with names and filters, backup manifest; HTTP sign-in, save and move, readback, CSV download, platform log for the system administrator only\n";
} finally {
    if ($server) { proc_terminate($server); proc_close($server); }
    if (is_dir($root)) { $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); } @rmdir($root); }
    foreach (array_filter([$nameA, $nameB, $nameSite, $memberSchema]) as $db) { try { $admin->exec("DROP DATABASE IF EXISTS `$db`"); } catch (Throwable $e) {} }
}
