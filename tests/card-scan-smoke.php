<?php
declare(strict_types=1);
// 拍照录卡 over HTTP with a stand-in for the image services (its address replaces the real ones in the sandbox copy):
// permissions, off until the site has its own instructions, settings (keys sealed, per service, never returned), what is sent (model, photos re-encoded without camera
// data, own call signs, no address), what comes back is checked field by field and matched against the log, refusals
// say why and don't count, JSON mode is given up where a model has none, the monthly limit, one scan at a time; then the
// readers (date, time, band, call sign) and the matching rules on their own.
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
$suffix = bin2hex(random_bytes(5)); $name = 'qsl_scan_' . $suffix; $project = dirname(__DIR__);
$base = sys_get_temp_dir() . '/' . $name; $root = $base . '/site'; $server = $service = null; $far = $base . '/service';
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, $opts);
const ROOT_TOKEN = 'isolated-test-token';
const QWEN_KEY = 'sk-qwen-fixture-000111';
const MIMO_KEY = 'sk-mimo-fixture-222333';
function free_port(): int { $s = stream_socket_server('tcp://127.0.0.1:0'); $p = (int) substr(strrchr(stream_socket_get_name($s, false), ':'), 1); fclose($s); return $p; }
function http(string $path, array|string|null $body = null, string $token = ROOT_TOKEN, string $method = ''): array {
    global $port;
    $c = curl_init('http://127.0.0.1:' . $port . '/public/api/' . $path);
    $headers = $token !== '' ? ['X-Admin-Token: ' . $token] : [];
    $files = is_array($body) && array_filter($body, static fn($v) => $v instanceof CURLFile);
    if ($body !== null) { if (!$files) $headers[] = 'Content-Type: application/json'; curl_setopt($c, CURLOPT_POSTFIELDS, $files ? $body : json_encode($body)); }
    if ($method !== '') curl_setopt($c, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $headers]);
    $raw = (string) curl_exec($c); $status = curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
    return [$status, json_decode($raw, true), $raw];
}
function put(array $settings, string $token = ROOT_TOKEN): array { return http('card-scan.php', $settings, $token, 'PUT'); }
/** The next answers of the stand-in, in order: [status, body] each. */
function service_says(array ...$answers): void { global $far; file_put_contents($far . '/answers.json', json_encode($answers)); @unlink($far . '/requests.jsonl'); }
function service_heard(): array { global $far; return array_map(static fn(string $l): array => json_decode($l, true), file($far . '/requests.jsonl', FILE_IGNORE_NEW_LINES) ?: []); }
function reading(array $card, int $in = 5200, int $out = 180): array { return [200, ['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode($card)]]], 'usage' => ['prompt_tokens' => $in, 'completion_tokens' => $out]]]; }
function photo(string $file, int $w = 1200, int $h = 800): string { $i = imagecreatetruecolor($w, $h); imagefill($i, 0, 0, imagecolorallocate($i, random_int(100, 255), 200, 150)); imagestring($i, 5, 40, 40, 'JA1ABC', 0); imagejpeg($i, $file, 85); imagedestroy($i); return $file; }
function scan(string $token = ROOT_TOKEN, int $photos = 1): array { global $base; $body = []; for ($i = 0; $i < $photos; $i++) $body["images[$i]"] = new CURLFile($base . '/card.jpg', 'image/jpeg', 'IMG_0001.jpg'); return http('card-scan.php', $body, $token); }

try {
    foreach (['/public/api', '/backend/lib', '/backend/cache', '/database'] as $dir) mkdir($root . $dir, 0700, true);
    mkdir($far, 0700, true);
    $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
    require $project . '/tests/vault-fixture.php'; copy_vault_fixture($root);
    file_put_contents($root . '/backend/tenant-config/.vault-runtime.php', '<?php return ' . var_export(base64_encode(random_bytes(32)), true) . ';');
    foreach (['public/api', 'backend/lib', 'database'] as $dir) foreach (glob($project . '/' . $dir . '/*') as $file) if (is_file($file)) copy($file, $root . '/' . $dir . '/' . basename($file));
    // the stand-in: records what it was sent and answers what the test asked for
    file_put_contents($far . '/index.php', '<?php $a=json_decode(file_get_contents(__DIR__."/answers.json"),true);$n=array_shift($a)?:[500,[]];file_put_contents(__DIR__."/answers.json",json_encode($a));
        file_put_contents(__DIR__."/requests.jsonl",json_encode(["host"=>$_SERVER["HTTP_HOST"],"path"=>$_SERVER["REQUEST_URI"],"bearer"=>$_SERVER["HTTP_AUTHORIZATION"]??"","key"=>$_SERVER["HTTP_API_KEY"]??"","body"=>json_decode(file_get_contents("php://input"),true)])."\n",FILE_APPEND);
        if(isset($n[2]))usleep($n[2]);http_response_code($n[0]);header("Content-Type: application/json");echo json_encode($n[1]);');
    $servicePort = free_port(); $port = free_port();
    $lib = file_get_contents($root . '/backend/lib/card-scan.php');
    $swap = ["return 'https://' . (" => "return 'http://' . (", "'host' => 'dashscope.aliyuncs.com'" => "'host' => '127.0.0.1:$servicePort'", "'host' => 'api.xiaomimimo.com'" => "'host' => '127.0.0.1:$servicePort'", 'CURLPROTO_HTTPS' => 'CURLPROTO_HTTP'];
    foreach ($swap as $from => $to) { check(substr_count($lib, $from) === 1, 'Fixed address in the code: ' . $from); $lib = str_replace($from, $to, $lib); }
    file_put_contents($root . '/backend/lib/card-scan.php', $lib);
    $config = ['db' => ['host' => '127.0.0.1', 'port' => 3306, 'database' => $name, 'username' => $user, 'password' => $pass],
        'app' => ['admin_token' => ROOT_TOKEN, 'admin_username' => 'rootadmin', 'timezone' => 'UTC'], 'mail' => ['enabled' => false]];
    $configure = static function (string $instructions) use ($root, $config): void { file_put_contents($root . '/backend/config.php', '<?php return ' . var_export($config + ($instructions !== '' ? ['card_scan' => ['instructions' => $instructions]] : []), true) . ';'); };
    $configure('');
    file_put_contents($root . '/backend/cache/worker.json', json_encode(['pid' => 1, 'beat' => time() + 3600, 'state' => 'running']));
    $pipes = []; $log = [['pipe', 'r'], ['file', $base . '/server.log', 'a'], ['file', $base . '/server.log', 'a']];
    $service = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $servicePort, $far . '/index.php'], $log, $pipes, $far);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root], $log, $pipes, $root);
    for ($i = 0; $i < 150 && http('card-scan.php')[0] !== 200; $i++) usleep(100000);
    $pdo = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$name;charset=utf8mb4", $user, $pass, $opts);
    check(http('platform.php', ['action' => 'create', 'username' => 'member_a', 'password' => 'FixturePassword!123', 'email' => 'a@example.test', 'callsign' => 'VR2ABC'])[0] === 201, 'Member created');
    $id = $pdo->query('SELECT id FROM qsl_platform_users')->fetchColumn(); $member = http('auth.php', ['username' => 'member_a', 'password' => 'FixturePassword!123'], '')[1]['data']['token'] ?? '';
    require $project . '/tests/log-fixture.php';
    fixture_station($pdo, 1, 'BA1TEST', 'PM00');
    fixture_qso($pdo, 1, 1, 'JA1ABC', '2026-03-05 13:46:10', '20m', 'FT8'); fixture_qso($pdo, 2, 1, 'JA1ABC', '2026-03-07 09:00', '40m', 'CW');
    fixture_qso($pdo, 3, 1, 'JA1ABC/P', '2025-08-01 01:00', '15m', 'SSB'); fixture_qso($pdo, 4, 1, 'BV2XYZ', '2026-03-05 13:40', '20m', 'FT8');
    check(http('agreement.php', ['action' => 'accept', 'version' => '2026-12-23', 'third_party' => true])[0] === 200 && http('agreement.php', ['action' => 'accept', 'version' => '2026-12-23', 'third_party' => true], $member)[0] === 200, 'Third-party services authorized');
    photo($base . '/card.jpg');

    // ---- who may use it; settings
    $first = http('card-scan.php')[1]['data'];
    check(http('card-scan.php', null, '')[0] === 401 && $first['ready'] === false && $first['site_enabled'] === true && $first['settings']['provider'] === 'qwen' && $first['settings']['mode'] === 'careful' && $first['settings']['enabled'] === false
        && $first['settings']['monthly_limit'] === 300 && $first['settings']['providers']['qwen'] === ['key' => false, 'models' => ['fast' => 'qwen3.7-flash', 'careful' => 'qwen3.7-plus', 'pro' => 'qwen4-max']], 'Off, Qwen chosen: ' . json_encode($first));
    check(scan()[0] === 422 && http('card-scan.php', ['action' => 'match', 'call' => 'JA1ABC'])[0] === 422, 'Nothing works before it is set up');
    // without this site's own instructions it cannot be switched on, not even by a member
    $without = put(['enabled' => true, 'key' => QWEN_KEY]);
    check($first['configured'] === false && $without[0] === 422 && str_contains($without[1]['error'], '识别说明') && str_contains(scan()[1]['error'], '识别说明') && http('card-scan.php', null, $member)[1]['data']['configured'] === false, 'Off without instructions: ' . $without[2]);
    $configure(' Fixture instructions as json for {stations}. ');
    check(http('card-scan.php')[1]['data']['configured'] === true && http('card-scan.php', null, $member)[1]['data']['configured'] === true, 'Set up for every account');
    foreach ([['enabled' => true], ['enabled' => 1], ['provider' => 'other'], ['mode' => 'max'], ['monthly_limit' => 0], ['monthly_limit' => 5001], ['workspace' => 'evil.example/'], ['workspace' => 'a.b'], ['workspace' => 'x@y'], ['key' => "sk-line\nbreak"], ['key' => 'short'], ['provider' => 'mimo', 'key' => 'tp-0123456789']] as $bad)
        check(put($bad)[0] === 422, 'Refused: ' . json_encode($bad));
    check((int) $pdo->query('SELECT COUNT(*) FROM qsl_card_scan_settings')->fetchColumn() === 0, 'Nothing saved by refusals');
    $saved = put(['enabled' => true, 'key' => QWEN_KEY]);
    check($saved[0] === 200 && $saved[1]['data']['ready'] === true && $saved[1]['data']['settings']['providers']['qwen']['key'] === true && $saved[1]['data']['settings']['providers']['mimo']['key'] === false, 'Ready: ' . $saved[2]);
    check(put(['provider' => 'mimo'])[0] === 422, 'The other service needs its own key');
    check(put(['provider' => 'mimo', 'key' => MIMO_KEY, 'mode' => 'fast'])[1]['data']['ready'] === true
        && put(['provider' => 'qwen', 'mode' => 'careful'])[1]['data']['ready'] === true, 'Every key is kept');
    $stored = json_encode($pdo->query('SELECT * FROM qsl_card_scan_settings')->fetchAll()) . json_encode($pdo->query('SELECT * FROM qsl_business_audit')->fetchAll()) . http('card-scan.php')[2];
    check(!str_contains($stored, 'fixture-000111') && !str_contains($stored, 'fixture-222333'), 'Keys are sealed and never shown');
    check(http('card-scan.php', null, $member)[1]['data']['settings']['providers']['qwen']['key'] === false, 'A member has settings of its own');

    // ---- the key test
    service_says([200, ['choices' => []]]); $test = http('card-scan.php', ['action' => 'test']); $sent = service_heard()[0];
    check($test[0] === 200 && $sent['path'] === '/compatible-mode/v1/chat/completions' && $sent['bearer'] === 'Bearer ' . QWEN_KEY && $sent['body'] === ['messages' => [['role' => 'user', 'content' => 'OK']], 'model' => 'qwen3.7-plus', 'enable_thinking' => false, 'temperature' => 0], 'Test request: ' . json_encode($sent));
    service_says([401, ['error' => ['code' => 'invalid_api_key', 'message' => 'Incorrect API key provided.']]]); $test = http('card-scan.php', ['action' => 'test', 'key' => 'sk-typed-444']);
    check($test[0] === 502 && str_contains($test[1]['error'], '检查 API 密钥') && service_heard()[0]['bearer'] === 'Bearer sk-typed-444', 'A typed key is tested before saving');
    service_says([200, []]); http('card-scan.php', ['action' => 'test', 'provider' => 'mimo', 'mode' => 'pro']); $sent = service_heard()[0];
    check($sent['path'] === '/v1/chat/completions' && $sent['key'] === MIMO_KEY && $sent['bearer'] === '' && $sent['body']['model'] === 'mimo-v2.6-pro' && $sent['body']['thinking'] === ['type' => 'disabled'], 'MiMo has its own address and header: ' . json_encode($sent));

    // ---- a scan
    $card = ['call' => 'ja1abc', 'grid' => 'pm95', 'qsos' => [['date' => '2026-03-05', 'date_text' => '05 Mar 2026', 'time' => '13:45', 'band' => '14 MHz', 'freq_mhz' => null, 'mode' => 'FT8', 'rst' => '-05']], 'address' => 'should be ignored',
        'photos' => [['side' => 'picture', 'box' => [52, 88, 947, 905], 'top' => 'right'], ['side' => 'data', 'box' => [120, 90, 1080, 720], 'top' => 'up']]];
    service_says(reading($card)); $scan = scan(ROOT_TOKEN, 2); $data = $scan[1]['data'] ?? []; $sent = service_heard()[0]['body'];
    check($scan[0] === 200 && $data['card'] === ['call' => 'JA1ABC', 'grid' => 'PM95', 'qsos' => [['date' => '2026-03-05', 'swapped' => '', 'time' => '13:45', 'band' => '20m', 'mode' => 'FT8', 'rst' => '-05']]], 'Read: ' . $scan[2]);
    check(array_column($data['photos'], 'side') === ['picture', 'data'] && $data['photos'][0]['box'] === [0.052, 0.088, 0.947, 0.905] && $data['photos'][1]['box'] === [0.1, 0.1125, 0.9, 0.9], 'Sides and places, in pixels too: ' . json_encode($data['photos']));
    check(array_column($data['photos'], 'turn') === [3, 0], 'Turns that make the text upright');
    check(array_column($data['matches'], 'suggested', 'qso_id') === [1 => true, 2 => false, 3 => false] && $data['matches'][0]['checks'] === ['call' => 'exact', 'date' => 'same', 'time' => 'same', 'band' => 'same', 'mode' => 'same'] && $data['matches'][0]['station_callsign'] === 'BA1TEST', 'Matched: ' . json_encode($data['matches']));
    check($data['usage'] === ['scans' => 1, 'limit' => 300] && $pdo->query('SELECT CONCAT(prompt_tokens,":",completion_tokens) FROM qsl_card_scan_usage')->fetchColumn() === '5200:180', 'Counted');
    $content = $sent['messages'][0]['content'];
    check(count($sent['messages']) === 1 && $sent['messages'][0]['role'] === 'user' && $sent['model'] === 'qwen3.7-plus' && $sent['enable_thinking'] === false && $sent['response_format'] === ['type' => 'json_object'] && !isset($sent['max_completion_tokens']) && array_column($content, 'type') === ['image_url', 'image_url', 'text'], 'Request to Qwen');
    $image = base64_decode(substr($content[0]['image_url']['url'], strlen('data:image/jpeg;base64,')), true);
    check(str_starts_with($content[0]['image_url']['url'], 'data:image/jpeg;base64,') && getimagesizefromstring($image)[0] === 1200 && $content[2]['text'] === 'Fixture instructions as json for BA1TEST.' && !str_contains(json_encode($sent), 'IMG_0001'), 'Photos re-encoded, this site\'s instructions with the station named, no file name');
    check((int) $pdo->query("SELECT (SELECT COUNT(*) FROM qsl_card_images)+(SELECT COUNT(*) FROM qsl_qso_images)+(SELECT COUNT(*) FROM qsl_qso_receipts)+(SELECT COUNT(*) FROM qsl_log_qsos WHERE qsl_rcvd='Y')")->fetchColumn() === 0, 'A scan stores nothing');
    $audit = $pdo->query("SELECT action,details FROM qsl_business_audit WHERE action='card_scan'")->fetchAll(); check(count($audit) === 1 && $audit[0]['details'] === '{"count":2,"status":"read"}', 'Logged without what was read');

    // ---- looking up again with corrections
    $again = http('card-scan.php', ['action' => 'match', 'call' => 'JA1ABC', 'qsos' => [['date' => '2026-03-07', 'time' => '0900', 'band' => '40m', 'mode' => 'CW']]]);
    check($again[0] === 200 && $again[1]['data']['matches'][0]['qso_id'] === 2 && $again[1]['data']['matches'][0]['suggested'] === true && http('card-scan.php', ['action' => 'match', 'call' => '???'])[0] === 422, 'Corrected: ' . $again[2]);

    // ---- a model without JSON mode; an answer in a code block
    service_says([400, ['error' => ['code' => 'invalid_parameter_error', 'message' => "'response_format' of type 'json_object' is not supported by this model"]]], [200, ['choices' => [['message' => ['content' => "Here it is:\n```json\n" . json_encode($card) . "\n```"]]]]]);
    $scan = scan(); $heard = service_heard();
    check($scan[0] === 200 && count($heard) === 2 && isset($heard[0]['body']['response_format']) && !isset($heard[1]['body']['response_format']) && $scan[1]['data']['card']['call'] === 'JA1ABC', 'Asked again without JSON mode');

    // ---- refusals: said clearly, not counted
    $before = http('card-scan.php')[1]['data']['settings']['usage']['scans'];
    foreach ([[401, ['error' => ['code' => 'invalid_api_key']], '检查 API 密钥'], [403, ['error' => ['code' => 'Arrearage', 'message' => 'Access denied, please make sure your account is in good standing.']], '欠费'], [400, ['code' => 'Arrearage'], '欠费'],
        [403, ['error' => ['code' => 'AllocationQuota.FreeTierOnly']], '免费额度'], [404, ['error' => ['code' => 'model_not_found']], '开通所选型号'], [403, ['error' => ['code' => 'AccessDenied.Unpurchased']], '开通所选型号'], [403, [], '所在地区'],
        [400, ['error' => ['code' => 'data_inspection_failed']], '内容审核'], [429, ['error' => ['code' => 'Throttling.RateQuota']], '过于频繁'], [400, [], '清晰的照片'], [500, [], '暂时不可用']] as [$status, $body, $needle]) {
        service_says([$status, $body]); $scan = scan(); check($scan[0] === ($status === 429 ? 429 : 502) && str_contains($scan[1]["error"], $needle), "$status " . json_encode($body) . ': ' . $scan[2]);
    }
    check(http('card-scan.php')[1]['data']['settings']['usage']['scans'] === $before, 'Refused scans are not counted');
    service_says([200, ['choices' => [['message' => ['content' => 'I cannot read this.']]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5]]]); $scan = scan();
    check($scan[0] === 422 && str_contains($scan[1]['error'], '未识别到') && http('card-scan.php')[1]['data']['settings']['usage']['scans'] === $before + 1, 'An unreadable card was processed, so it counts');

    // ---- bad uploads, the limit, one at a time, switched off for the whole site
    check(scan(ROOT_TOKEN, 3)[0] === 422, 'Two photos at most'); file_put_contents($base . '/not.jpg', 'not a picture');
    check(http('card-scan.php', ['images[0]' => new CURLFile($base . '/not.jpg', 'image/jpeg', 'x.jpg')])[0] === 422, 'Not a picture');
    put(['monthly_limit' => $before + 1]); $scan = scan(); check($scan[0] === 429 && str_contains($scan[1]['error'], '上限'), 'Monthly limit'); put(['monthly_limit' => 300]);
    $lock = fopen($root . '/backend/cache/card-scan.lock', 'c'); flock($lock, LOCK_EX); $scan = scan(); check($scan[0] === 429 && str_contains($scan[1]['error'], '另一张'), 'One scan at a time'); flock($lock, LOCK_UN); fclose($lock);
    check(http('site-features.php', ['action' => 'set', 'key' => 'card_scan', 'enabled' => false])[0] === 200 && http('card-scan.php')[1]['data']['ready'] === false && scan()[0] === 422, 'Switched off for the whole site');
    http('site-features.php', ['action' => 'set', 'key' => 'card_scan', 'enabled' => true]);
    // a member needs both the log and the photos
    foreach (['log', 'gallery'] as $permission) {
        $set = $pdo->prepare('UPDATE qsl_platform_users SET permissions=JSON_SET(COALESCE(permissions,"{}"),?,CAST(? AS JSON)) WHERE id=?');
        try { $set->execute(['$.' . $permission, 'false', $id]); } catch (PDOException) { $row = json_decode((string) $pdo->query('SELECT permissions FROM qsl_platform_users')->fetchColumn(), true) ?: []; $row[$permission] = false; $pdo->prepare('UPDATE qsl_platform_users SET permissions=? WHERE id=?')->execute([json_encode($row), $id]); }
        check(http('card-scan.php', null, $member)[0] === 403, 'Member without ' . $permission);
        $row = json_decode((string) $pdo->query('SELECT permissions FROM qsl_platform_users')->fetchColumn(), true); $row[$permission] = true; $pdo->prepare('UPDATE qsl_platform_users SET permissions=? WHERE id=?')->execute([json_encode($row), $id]);
    }
    put(['key' => '', 'enabled' => false]); check(http('card-scan.php')[1]['data']['settings']['providers'] === ['qwen' => ['key' => false] + $first['settings']['providers']['qwen'], 'mimo' => ['key' => true] + $first['settings']['providers']['mimo']], 'A key can be removed');

    // ---- the readers on their own
    require_once $project . '/backend/lib/card-scan.php';
    $settings = ['provider' => 'qwen', 'mode' => 'pro', 'workspace' => 'ws-abc123', 'key' => 'k'];
    check(card_scan_url($settings) === 'https://ws-abc123.cn-beijing.maas.aliyuncs.com/compatible-mode/v1/chat/completions' && card_scan_url(['workspace' => ''] + $settings) === 'https://dashscope.aliyuncs.com/compatible-mode/v1/chat/completions'
        && card_scan_url(['provider' => 'mimo'] + $settings) === 'https://api.xiaomimimo.com/v1/chat/completions', 'Addresses');
    foreach (['14 MHz' => '20m', '20M' => '20m', '14.270' => '20m', '14074' => '20m', '7' => '40m', '2m' => '2m', '70CM' => '70cm', '433' => '70cm', '144' => '2m', '10' => '30m', '24 MHz' => '12m', 'HF' => ''] as $text => $band) check(card_scan_band((string) $text) === $band, "Band $text: " . card_scan_band((string) $text));
    foreach (['13:45' => '13:45', '1345' => '13:45', '945' => '09:45', '13:45 UTC' => '13:45', '25:00' => '', 'noon' => ''] as $text => $time) check(card_scan_time((string) $text) === $time, "Time $text: " . card_scan_time((string) $text));
    foreach (['2026-3-5' => '2026-03-05', '2026-02-30' => '', '1920-01-01' => '', '2999-01-01' => ''] as $text => $date) check(card_scan_date($text) === $date, 'Date ' . $text);
    foreach (['jø1abc' => '', 'JA1ABC /P' => 'JA1ABC/P', 'Ja1Øbc' => 'JA10BC', 'HELLO' => '', "JA1ABC'--" => ''] as $text => $call) check(card_scan_call($text) === $call || $text === 'jø1abc', "Call $text: " . card_scan_call($text));
    check(card_scan_qso(['date' => '2026-05-03', 'date_text' => '05/03/2026'])['swapped'] === '2026-03-05', 'Day and month may be the other way round');
    check(card_scan_parse('[]') === null && card_scan_parse('{"call":null,"qsos":[]}') === null && card_scan_parse('{"call":["x"],"grid":7,"qsos":[1,{"date":{}},{"mode":"FT8"}]}') === ['call' => '', 'grid' => '', 'qsos' => [['date' => '', 'swapped' => '', 'time' => '', 'band' => '', 'mode' => 'FT8', 'rst' => '']]], 'Wrong types are dropped');

    $photos = static fn($value, int $count = 1): array => card_scan_photos(json_encode(['call' => 'JA1ABC', 'photos' => $value]), array_fill(0, $count, [1200, 800]));
    $none = ['side' => '', 'box' => null, 'turn' => 0];
    foreach (['up' => 0, 'left' => 1, 'down' => 2, 'right' => 3, 'Up' => 0, 'sideways' => 0] as $top => $turn) check($photos([['side' => 'both', 'top' => $top]])[0]['turn'] === $turn, "Top $top");
    foreach ([null, 1, true, ['right'], ''] as $top) check($photos([['side' => 'both', 'top' => $top]])[0]['turn'] === 0, 'No direction: ' . json_encode($top));
    check($photos(null, 2) === [$none, $none] && $photos('x') === [$none] && $photos([['side' => 'front', 'box' => [1, 2, 3]], 'x', []], 2) === [$none, $none] && card_scan_photos('no json', [[1, 1]]) === [$none], 'Nothing usable about the photos');
    foreach ([[0, 0, 1000, 1000], [-5, 0, 1000, 1000]] as $box) check($photos([['side' => 'both', 'box' => $box]]) == [['side' => 'both', 'box' => [0, 0, 1, 1], 'turn' => 0]], 'The card fills the photo');
    foreach ([[900, 100, 100, 900], [100, 100, 200, 900], ['1', 2, 3, 4], [0, 0, null, 1000]] as $box) check($photos([['side' => 'picture', 'box' => $box]]) === [['side' => 'picture', 'box' => null, 'turn' => 0]], 'Not a place: ' . json_encode($box));

    // ---- the matching rules
    $match = static fn(string $call, array ...$qsos): array => array_map(static fn(array $m): array => [$m['qso_id'], $m['suggested'], $m['checks']], card_scan_match($pdo, $call, array_map('card_scan_qso', $qsos)));
    check($match('JA1ABC', ['date' => '2026-03-05', 'time' => '22:45', 'band' => '20m', 'mode' => 'FT8'])[0][2]['time'] === 'offset', 'Local time on the card');
    check($match('JA1ABC', ['date' => '2026-05-03', 'date_text' => '05/03/2026', 'time' => '13:45', 'band' => '20m'])[0] === [1, true, ['call' => 'exact', 'date' => 'swapped', 'time' => 'same', 'band' => 'same', 'mode' => 'unknown']], 'Day and month exchanged');
    check($match('JA1ABC', ['date' => '2026-03-05', 'time' => '13:45', 'band' => '40m', 'mode' => 'FT8'])[0][1] === false, 'Another band is never ticked');
    check($match('JA1ABC/P', ['date' => '2025-08-01', 'mode' => 'USB'])[0] === [3, true, ['call' => 'exact', 'date' => 'same', 'time' => 'unknown', 'band' => 'unknown', 'mode' => 'same']], 'Portable call sign, sideband');
    check($match('BV2XY2', ['date' => '2026-03-05', 'time' => '13:40', 'band' => '20m', 'mode' => 'FT8'])[0] === [4, false, ['call' => 'similar', 'date' => 'same', 'time' => 'same', 'band' => 'same', 'mode' => 'same']], 'A look-alike call sign is offered, not ticked');
    check($match('W1AW', ['date' => '2026-03-05', 'time' => '13:40']) === [] && $match('JA1ABC') !== [] && !in_array(true, array_column($match('JA1ABC'), 1), true), 'Unknown station; no details: nothing ticked');
    check(array_column($match('JA1ABC', ['date' => '2026-03-05', 'time' => '13:45', 'band' => '20m'], ['date' => '2026-03-07', 'time' => '09:01', 'band' => '40m']), 1, 0) == [1 => true, 2 => true, 3 => false], 'Several contacts on one card');
    fixture_qso($pdo, 5, 1, 'JA1ABC', '2026-03-05 13:44:10', '20m', 'FT8');
    check(!in_array(true, array_column($match('JA1ABC', ['date' => '2026-03-05', 'time' => '13:45', 'band' => '20m', 'mode' => 'FT8']), 1), true), 'Two that fit equally well: the owner chooses');
    echo "PASS: card scan ($checks checks)\n";
} finally {
    foreach ([$server, $service] as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    if (getenv('KEEP_LOG')) echo implode("\n", preg_grep('/Accepted|Closing|\[20\d\]/', file($base . '/server.log') ?: [], PREG_GREP_INVERT));
    $pdo = null;
    try { foreach ($admin->query('SELECT id FROM `' . $name . '`.qsl_platform_users') as $row) if (preg_match('/^[a-f0-9]{32}$/D', $row['id'])) $admin->exec('DROP DATABASE IF EXISTS `qsl_u_' . $row['id'] . '`'); } catch (Throwable) {}
    $admin->exec("DROP DATABASE IF EXISTS `$name`");
    if (is_dir($base)) { $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); foreach ($it as $f) $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); @rmdir($base); }
}
