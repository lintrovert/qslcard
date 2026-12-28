<?php
declare(strict_types=1);
// Public received-card gallery: off by default, opt-out hiding, exposed fields limited to call sign / month / 4-char grid,
// unreceived and hidden images never served, tenant parameter refused, admin-only controls, audit, cache headers,
// hidden mark kept when QSO images move to a card. Isolated DB, local PHP server.
function gallery_check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$name = 'qsl_gallery_test_' . bin2hex(random_bytes(5));
$root = sys_get_temp_dir() . '/' . $name;
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$pdo = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$server = null; $port = 0;
function gallery_http(string $path, ?array $data = null, string $method = 'GET', string $token = ''): array {
    global $port; $headers = [];
    $c = curl_init('http://127.0.0.1:' . $port . '/public/api/' . $path);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Admin-Token: ' . $token],
        CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$headers) { if (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $headers[strtolower(trim($k))] = trim($v); } return strlen($line); }]);
    if ($data !== null) curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($data));
    $body = curl_exec($c); $code = curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
    return [$code, json_decode((string) $body, true), (string) $body, $headers];
}
try {
    $pdo->exec('CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4');
    mkdir($root . '/public/api', 0700, true); mkdir($root . '/backend/lib', 0700, true); mkdir($root . '/database');
    require __DIR__ . '/vault-fixture.php'; copy_vault_fixture($root);
    foreach (glob(__DIR__ . '/../database/*.sql') as $f) copy($f, $root . '/database/' . basename($f));
    foreach (glob(__DIR__ . '/../backend/lib/*.php') as $f) copy($f, $root . '/backend/lib/' . basename($f));
    foreach (glob(__DIR__ . '/../public/api/*.php') as $f) copy($f, $root . '/public/api/' . basename($f));
    $config = ['db' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $name, 'username' => $user, 'password' => $pass],
        'app' => ['site_name' => 'Gallery Fixture', 'admin_token' => 'gallery-admin'], 'mail' => ['enabled' => false], 'notifications' => ['enabled' => false]];
    file_put_contents($root . '/backend/config.php', '<?php return ' . var_export($config, true) . ';');
    $socket = stream_socket_server('tcp://127.0.0.1:0'); $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1); fclose($socket);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root], [['pipe', 'r'], ['file', $root . '/server.log', 'a'], ['file', $root . '/server.log', 'a']], $pipes, $root);
    for ($i = 0; $i < 40 && gallery_http('gallery.php')[0] === 0; $i++) usleep(100000);
    $pdo->exec('USE `' . $name . '`');

    // Fixtures: received card with 2 images, unreceived card with 1 image, received QSO receipt with 1 image
    $card = function (string $call, int $received, string $grid, string $date) use ($pdo): int {
        $pdo->prepare("INSERT INTO qsl_cards(record_no,call_sign,sent_date,address,visitor_message,status,public_token,incoming_card_received) VALUES(?,?,?,?,?,'sent',?,?)")
            ->execute(['SECRET-REC-' . $call, $call, '2026-10-01', 'Secret Street 1', 'secret visitor note', bin2hex(random_bytes(16)), $received]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO qsl_incoming_details(card_id,incoming_received_at,incoming_grid) VALUES(?,?,?)')->execute([$id, $date, $grid]);
        return $id;
    };
    $image = function (string $table, string $parent, int $parentId, string $tag) use ($pdo): int {
        $pdo->prepare("INSERT INTO $table($parent,image_data,thumbnail,width,height) VALUES(?,?,?,640,400)")->execute([$parentId, 'FULL-' . $tag, 'THUMB-' . $tag]);
        return (int) $pdo->lastInsertId();
    };
    $c1 = $card('JA1PUB', 1, 'PM95AB', '2026-11-03'); $i1 = $image('qsl_card_images', 'card_id', $c1, 'A'); $i2 = $image('qsl_card_images', 'card_id', $c1, 'B');
    $c2 = $card('JA2NOT', 0, 'PM85', '2026-11-04'); $i3 = $image('qsl_card_images', 'card_id', $c2, 'C');
    $pdo->prepare("INSERT INTO qsl_qso_receipts(source,remote_source,qso_id,call_sign,qso_time,station_id,received,incoming_received_at,incoming_grid) VALUES(?,?,?,?,?,?,1,?,?)")
        ->execute([str_repeat('s', 64), str_repeat('r', 64), 77, 'BV2QSO', '2026-09-01 10:00:00', 1, '2026-10-20', 'pl05']);
    $r1 = (int) $pdo->lastInsertId(); $q1 = $image('qsl_qso_images', 'receipt_id', $r1, 'Q');

    // Off by default
    $off = gallery_http('gallery.php'); gallery_check($off[0] === 404 && ($off[3]['cache-control'] ?? '') === 'no-store', 'Gallery closed by default');
    gallery_check(gallery_http('gallery.php?image=c' . $i1)[0] === 404, 'Images unavailable while closed');
    gallery_check(gallery_http('gallery-settings.php', ['action' => 'switch', 'enabled' => true], 'POST')[0] === 401, 'Switch requires admin');
    gallery_check(gallery_http('gallery-settings.php', ['action' => 'switch', 'enabled' => true], 'POST', 'gallery-admin')[0] === 200, 'Admin opens gallery');

    // Public listing: only received, only whitelisted fields
    $list = gallery_http('gallery.php'); gallery_check($list[0] === 200, 'Gallery readable: ' . $list[2]);
    gallery_check(str_contains($list[3]['cache-control'] ?? '', 'public'), 'Listing is publicly cacheable');
    $items = $list[1]['data']['items']; $calls = array_column($items, 'call_sign');
    gallery_check($calls === ['JA1PUB', 'BV2QSO'], 'Only received cards, newest month first: ' . json_encode($calls));
    gallery_check($items[0]['month'] === '2026-11' && $items[0]['grid'] === 'PM95' && $items[1]['grid'] === 'PL05' && count($items[0]['images']) === 2, 'Month and 4-char grid only');
    gallery_check(array_keys($items[0]) === ['call_sign', 'month', 'grid', 'eyeball', 'eqsl', 'images'] && $items[0]['eyeball'] === false && array_keys($items[0]['images'][0]) === ['id', 'width', 'height'], 'No extra fields exposed');
    foreach (['Secret Street', 'secret visitor note', 'SECRET-REC', '2026-11-03', 'PM95AB', 'public_token'] as $secret) gallery_check(!str_contains($list[2], $secret), 'Listing leaks ' . $secret);
    gallery_check($items[0]['images'][0]['id'] === 'c' . $i1 && $items[1]['images'][0]['id'] === 'q' . $q1, 'Opaque public image ids');

    // Image serving rules
    $thumb = gallery_http('gallery.php?image=c' . $i1 . '&size=thumb'); gallery_check($thumb[0] === 200 && $thumb[2] === 'THUMB-A' && ($thumb[3]['content-type'] ?? '') === 'image/jpeg', 'Thumbnail served');
    gallery_check(gallery_http('gallery.php?image=q' . $q1)[2] === 'FULL-Q', 'QSO image served');
    gallery_check(gallery_http('gallery.php?image=c' . $i3)[0] === 404, 'Unreceived card image refused');
    foreach (['c0', 'x1', 'c1 OR 1=1', '../config', 'c' . str_repeat('9', 25)] as $bad) gallery_check(gallery_http('gallery.php?image=' . rawurlencode($bad))[0] === 404, 'Bad image id refused: ' . $bad);
    gallery_check(gallery_http('gallery.php?tenant=' . str_repeat('a', 32))[0] >= 400, 'Tenant parameter refused');

    // Hide / show
    gallery_check(gallery_http('gallery-settings.php', ['action' => 'hide', 'image' => (string) $i2], 'POST')[0] === 401, 'Hide requires admin');
    gallery_check(gallery_http('gallery-settings.php', ['action' => 'hide', 'image' => (string) $i2], 'POST', 'gallery-admin')[1]['data']['hidden'] === true, 'Image hidden');
    gallery_check(count(gallery_http('gallery.php')[1]['data']['items'][0]['images']) === 1 && gallery_http('gallery.php?image=c' . $i2)[0] === 404, 'Hidden image gone from listing and endpoint');
    gallery_http('gallery-settings.php', ['action' => 'hide', 'image' => 'qso:' . $q1], 'POST', 'gallery-admin');
    gallery_check(array_column(gallery_http('gallery.php')[1]['data']['items'], 'call_sign') === ['JA1PUB'], 'Record with all images hidden disappears');
    $admin = gallery_http('received.php', null, 'GET', 'gallery-admin')[1]['data'];
    $flags = []; foreach ($admin['cards'] as $row) foreach ($row['images'] as $img) $flags[(string) $img['id']] = $img['hidden'];
    gallery_check($flags[(string) $i2] === true && $flags['qso:' . $q1] === true && $flags[(string) $i1] === false && $admin['public_gallery']['enabled'] === true, 'Admin list shows hidden flags');
    gallery_http('gallery-settings.php', ['action' => 'show', 'image' => (string) $i2], 'POST', 'gallery-admin');
    gallery_check(gallery_http('gallery.php?image=c' . $i2)[0] === 200, 'Shown again');
    gallery_check(gallery_http('gallery-settings.php', ['action' => 'hide', 'image' => '999999'], 'POST', 'gallery-admin')[0] === 422 && gallery_http('gallery-settings.php', ['action' => 'hide', 'image' => 'qso:x'], 'POST', 'gallery-admin')[0] === 422, 'Unknown/invalid image refused');

    // Hidden mark follows a QSO image when the receipt is adopted by a card
    require_once $root . '/backend/lib/received.php'; require_once $root . '/backend/lib/qso-gallery.php';
    $c3 = $card('BV2QSO', 1, 'PL05', '2026-10-20');
    $pdo->beginTransaction(); qso_gallery_adopt($pdo, str_repeat('s', 64), 77, $c3, 'BV2QSO'); $pdo->commit();
    $moved = (int) $pdo->query('SELECT id FROM qsl_card_images WHERE card_id=' . $c3)->fetchColumn();
    gallery_check($moved > 0 && (int) $pdo->query("SELECT COUNT(*) FROM qsl_gallery_hidden WHERE kind='card' AND image_id=$moved")->fetchColumn() === 1
        && (int) $pdo->query("SELECT COUNT(*) FROM qsl_gallery_hidden WHERE kind='qso'")->fetchColumn() === 0, 'Hidden mark moved with adopted image');
    gallery_check(gallery_http('gallery.php?image=c' . $moved)[0] === 404, 'Adopted hidden image stays private');

    // eQSL pictures: private until chosen one by one, whatever the rule for the paper cards
    $logKey = qso_log_key($pdo);
    $pdo->prepare("INSERT INTO qsl_log_qsos(source,qso_id,station_id,call_sign,time_on,gridsquare,eqsl_rcvd,eqsl_rcvd_date,raw,row_hash) VALUES(?,501,1,'JA9EQ','2026-12-01 10:00:00','PM96ab','Y','2026-12-02 00:00:00','{}',?)")->execute([$logKey, str_repeat('0', 64)]);
    $eqsl = function (string $tag) use ($pdo, $logKey): int { $pdo->prepare('INSERT INTO qsl_eqsl_images(source,qso_id,image_data,thumbnail,width,height) VALUES(?,501,?,?,640,400)')->execute([$logKey, 'FULL-' . $tag, 'THUMB-' . $tag]); return (int) $pdo->lastInsertId(); };
    $e1 = $eqsl('E1'); $e2 = $eqsl('E2');
    gallery_check(!str_contains(gallery_http('gallery.php')[2], 'JA9EQ') && gallery_http('gallery.php?image=e' . $e1)[0] === 404, 'eQSL images private by default');
    gallery_check(gallery_http('gallery-settings.php', ['action' => 'show', 'image' => 'eqsl:' . $e1], 'POST')[0] === 401, 'Choosing an eQSL requires admin');
    gallery_check(gallery_http('gallery-settings.php', ['action' => 'show', 'image' => 'eqsl:' . $e1], 'POST', 'gallery-admin')[1]['data']['hidden'] === false, 'One eQSL image made public');
    $item = array_values(array_filter(gallery_http('gallery.php')[1]['data']['items'], static fn($i) => $i['eqsl']));
    gallery_check($item === [['call_sign' => 'JA9EQ', 'month' => '2026-12', 'grid' => 'PM96', 'eyeball' => false, 'eqsl' => true, 'images' => [['id' => 'e' . $e1, 'width' => 640, 'height' => 400]]]], 'Only the chosen eQSL image listed: ' . json_encode($item));
    gallery_check(gallery_http('gallery.php?image=e' . $e1)[2] === 'FULL-E1' && gallery_http('gallery.php?image=e' . $e2)[0] === 404, 'Only the chosen eQSL image served');
    gallery_check(!str_contains(gallery_http('received.php', null, 'GET', 'gallery-admin')[2], 'eqsl:'), 'The admin list leaves eQSLs out by default');
    $pdo->exec("UPDATE qsl_log_qsos SET eqsl_rcvd='N' WHERE qso_id=501");
    gallery_check(gallery_http('gallery.php?image=e' . $e1)[0] === 404 && !str_contains(gallery_http('gallery.php')[2], 'JA9EQ'), 'An eQSL taken back leaves the public page');
    $pdo->exec("UPDATE qsl_log_qsos SET eqsl_rcvd='Y' WHERE qso_id=501");
    gallery_http('gallery-settings.php', ['action' => 'hide', 'image' => 'eqsl:' . $e1], 'POST', 'gallery-admin');
    gallery_check(gallery_http('gallery.php?image=e' . $e1)[0] === 404, 'eQSL image private again');

    // Deleting an image clears its hidden mark; closing hides everything again
    gallery_http('card-images.php?id=' . $moved, null, 'DELETE', 'gallery-admin');
    gallery_check((int) $pdo->query("SELECT COUNT(*) FROM qsl_gallery_hidden WHERE kind='card' AND image_id=$moved")->fetchColumn() === 0, 'Deleted image leaves no hidden mark');
    gallery_http('gallery-settings.php', ['action' => 'switch', 'enabled' => false], 'POST', 'gallery-admin');
    gallery_check(gallery_http('gallery.php')[0] === 404 && gallery_http('gallery.php?image=c' . $i1)[0] === 404, 'Closing removes public access');
    $actions = $pdo->query("SELECT action FROM qsl_business_audit WHERE action IN ('settings_gallery','gallery_hide','gallery_show') ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    gallery_check($actions === ['settings_gallery', 'gallery_hide', 'gallery_hide', 'gallery_show', 'gallery_show', 'gallery_hide', 'settings_gallery'], 'Gallery actions audited: ' . json_encode($actions));
    echo "PASS: public gallery closed by default, admin-only switch and hide/show, only received cards, call sign/month/4-char grid only (no address, message, record number, exact date or token), opaque ids and strict image rules, tenant refused, hidden marks follow adopted images and clear on delete, closing revokes access, audit and cache headers. Isolated DB only.\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    try { $pdo->exec('DROP DATABASE IF EXISTS `' . $name . '`'); } catch (Throwable $e) {}
    if (is_dir($root)) { $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); @rmdir($root); }
}
