<?php

declare(strict_types=1);
require_once __DIR__.'/password-policy.php';
require_once __DIR__.'/http-security.php';
qsl_security_headers();
qsl_request_limits();
require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/local-cache.php';
require_once __DIR__ . '/db-tls.php';
require_once __DIR__.'/operations-lock.php';
require_once __DIR__.'/business-audit.php';
try {$GLOBALS['qsl_operations_lock']=new QslOperationsLock(dirname(__DIR__,2));}
catch(RuntimeException $error){
    if(PHP_SAPI==='cli')throw $error;
    http_response_code(503);header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');header('Retry-After: 30');
    echo json_encode(['error'=>$error->getMessage()==='QSL_MAINTENANCE_BUSY'?'系统正在备份维护，请稍后重试。':'维护锁不可用，请检查 backend 目录权限。','code'=>$error->getMessage()],JSON_UNESCAPED_UNICODE);exit;
}

$configPath = __DIR__ . '/../config.php';
if (!file_exists($configPath)) {
    $configPath = __DIR__ . '/../config.example.php';
}

$config = require $configPath;
// visitor pages' public data from the local cache, before any database work (see public-cache.php)
require_once __DIR__ . '/public-cache.php';
qsl_public_cache_serve();
if (is_file(__DIR__ . '/platform.php')) {
    require_once __DIR__ . '/platform.php';
    try { platform_context(); }
    catch (QslSchemaException $error) { handle_cors(); header('Cache-Control: no-store'); json_response(['error'=>$error->getMessage(),'code'=>'QSL_SCHEMA_UNAVAILABLE'],503); }
    catch (Throwable $error) { json_response(['error'=>'平台账号服务暂不可用。'],503); }
}
date_default_timezone_set($config['app']['timezone'] ?? 'Asia/Hong_Kong');

function app_config(): array
{
    global $config;
    return $config;
}

function handle_cors(): void
{
    // Unconfigured means same-origin only; '*' must be opted into explicitly.
    $allowed = app_config()['app']['cors_allowed_origins'] ?? [];
    if (!is_array($allowed)) $allowed = [];
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $allowOrigin = '';

    if ($allowed === ['*']) {
        $allowOrigin = '*';
    } elseif ($origin !== '' && in_array($origin, $allowed, true)) {
        $allowOrigin = $origin;
        header('Vary: Origin');
    }

    if ($allowOrigin !== '') {
        header('Access-Control-Allow-Origin: ' . $allowOrigin);
    }
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Admin-Token');
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Content-Type: application/json; charset=utf-8');

    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $db = app_config()['db'];
    if(isset($GLOBALS['platform_root_config']['db'])&&$db===$GLOBALS['platform_root_config']['db']) {
        try {$pdo=platform_db();return $pdo;}
        catch(QslSchemaException $error){if(PHP_SAPI==='cli')throw $error;json_response(['error'=>$error->getMessage(),'code'=>'QSL_SCHEMA_UNAVAILABLE'],503);}
    }
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $db['host'],
        $db['port'],
        $db['database'],
        $db['charset'] ?? 'utf8mb4'
    );

    $connection = new PDO($dsn, $db['username'], $db['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        // PHP-FPM: each worker reuses its connection (checked with a ping) instead of reconnecting to a database that
        // may be far away; a new connection costs 0.3–1.4 s, a reused one one round trip. Locks: qso_gallery_lock.
        PDO::ATTR_PERSISTENT => PHP_SAPI === 'fpm-fcgi',
    ] + db_tls_options($db));
    try { qsl_schema_cached($connection, dirname(__DIR__, 2), $db); }
    catch (QslSchemaException $error) {
        if (PHP_SAPI === 'cli') throw $error;
        json_response(['error' => $error->getMessage()], 503);
    }
    $pdo = $connection;
    return $pdo;
}

function json_response(array $payload, int $status = 200): void
{
    if (isset($GLOBALS['platform_tenant'])) {
        $tenant=$GLOBALS['platform_tenant']['id'];
        if (isset($payload['data']['token'])) $payload['data']['token']=$tenant.'.'.$payload['data']['token'];
        if (isset($payload['data']['public_token'])) $payload['data']['tenant_id']=$tenant;
        if (isset($payload['data']) && is_array($payload['data'])) foreach ($payload['data'] as &$item) {if(is_array($item)&&isset($item['public_token']))$item['tenant_id']=$tenant;} unset($item);
    }
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function read_json(): array
{
    return qsl_json_input();
}

function admin_account(PDO $pdo, array $app, bool $lock = false): array
{
    $version = $app['auth_version'] ?? '';
    if (empty($app['admin_password_hash']) || !is_string($version) || $version === '' || strlen($version) > 64) {
        throw new RuntimeException('管理员账号尚未安装。');
    }
    $sql = 'SELECT install_version,password_hash,email,auth_version FROM qsl_admin_accounts WHERE install_version=?';
    $stmt = $pdo->prepare($sql); $stmt->execute([$version]);
    $account = $stmt->fetch();
    if (!$account) {
        // Installation versions keep a reinstall separate from prior online changes.
        $pdo->prepare('INSERT IGNORE INTO qsl_admin_accounts (install_version,password_hash,email,auth_version) VALUES (?,?,?,?)')
            ->execute([$version, $app['admin_password_hash'], $app['admin_email'] ?? '', $version]);
    }
    if ($lock || !$account) {
        $stmt = $pdo->prepare($sql . ' FOR UPDATE'); $stmt->execute([$version]); $account = $stmt->fetch();
    }
    if (!$account) throw new RuntimeException('管理员资料无法读取。');
    $account['username'] = $app['admin_username'];
    return $account;
}

function admin_request_token(): string
{
    $provided = $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '';
    if (strpos($_SERVER['HTTP_AUTHORIZATION'] ?? '', 'Bearer ') === 0) $provided = substr($_SERVER['HTTP_AUTHORIZATION'], 7);
    return $provided;
}

function admin_session_valid(PDO $pdo, string $token, string $version): bool
{
    $stmt = $pdo->prepare('SELECT token_hash FROM admin_sessions WHERE token_hash=? AND auth_version=? AND expires_at > UTC_TIMESTAMP()');
    $stmt->execute([hash('sha256', $token), $version]);
    return (bool) $stmt->fetchColumn();
}

// Session lifetime. Not saved: ends after ADMIN_SESSION_IDLE_MINUTES without requests. Saved ("save sign-in"):
// ADMIN_SESSION_REMEMBER_DAYS, renewed on use, until the user signs out. Both slide forward on every request (at most
// once a minute). Which kind a session is follows from how far its expiry lies beyond its last use (over a day = saved),
// so no extra column is needed and sessions from before this rule (8 hours) count as not saved.
const ADMIN_SESSION_IDLE_MINUTES = 60;
const ADMIN_SESSION_REMEMBER_DAYS = 30;

function admin_session_touch(PDO $pdo, string $tokenHash): void
{
    $pdo->prepare('UPDATE admin_sessions s JOIN admin_session_details d ON d.token_hash=s.token_hash
        SET s.expires_at=IF(TIMESTAMPDIFF(SECOND,d.last_seen_at,s.expires_at)>86400,DATE_ADD(UTC_TIMESTAMP(),INTERVAL ' . ADMIN_SESSION_REMEMBER_DAYS . ' DAY),DATE_ADD(UTC_TIMESTAMP(),INTERVAL ' . ADMIN_SESSION_IDLE_MINUTES . ' MINUTE)),
            d.last_seen_at=UTC_TIMESTAMP()
        WHERE s.token_hash=? AND d.last_seen_at<=DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) AND s.expires_at>UTC_TIMESTAMP()')->execute([$tokenHash]);
}

/**
 * A new session for this account (inside the caller's transaction): the token to hand to the browser. It ends after
 * an hour without requests unless the user then chooses to save the sign-in (api/auth.php?action=remember).
 */
function admin_session_issue(PDO $pdo, array $account): string
{
    $pdo->exec('DELETE FROM admin_sessions WHERE expires_at <= UTC_TIMESTAMP()');
    $token = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO admin_sessions (token_hash,auth_version,expires_at) VALUES (?,?,DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . ADMIN_SESSION_IDLE_MINUTES . ' MINUTE))')->execute([hash('sha256', $token), $account['auth_version']]);
    $agent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 1024);
    if (!preg_match('//u', $agent)) $agent = '';
    $agent = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $agent);
    preg_match('/^.{0,255}/us', $agent, $match);
    $pdo->prepare('INSERT INTO admin_session_details (token_hash,created_at,last_seen_at,user_agent) VALUES (?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),?)')
        ->execute([hash('sha256', $token), trim($match[0] ?? '')]);
    return $token;
}

function admin_session_remember(PDO $pdo, string $token): void
{
    $hash = hash('sha256', $token);
    $pdo->prepare('UPDATE admin_session_details SET last_seen_at=UTC_TIMESTAMP() WHERE token_hash=?')->execute([$hash]);
    $pdo->prepare('UPDATE admin_sessions SET expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL ' . ADMIN_SESSION_REMEMBER_DAYS . ' DAY) WHERE token_hash=? AND expires_at>UTC_TIMESTAMP()')->execute([$hash]);
}

/** Whether the request carries a valid sign-in; refuses nothing (for answers that tell the signed-in owner more). */
function admin_signed_in(): bool
{
    $token = admin_request_token(); $app = app_config()['app'];
    if ($token === '') return false;
    if (empty($app['admin_password_hash'])) return ($app['admin_token'] ?? '') !== '' && hash_equals($app['admin_token'], $token);
    try {
        $s = db()->prepare('SELECT 1 FROM admin_sessions s JOIN qsl_admin_accounts a ON a.auth_version=s.auth_version WHERE a.install_version=? AND s.token_hash=? AND s.expires_at>UTC_TIMESTAMP()');
        $s->execute([$app['auth_version'] ?? '', hash('sha256', $token)]);
        return (bool) $s->fetchColumn();
    } catch (Throwable $error) { return false; }
}

function require_admin(): void
{
    if (!empty(app_config()['app']['admin_password_hash'])) {
        $provided = admin_request_token();
        if ($provided === '') { json_response(['error' => '请先登录管理员账号。'], 401); }
        try {
            $pdo = db();
            $stmt=$pdo->prepare('SELECT s.token_hash,(d.last_seen_at<=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 MINUTE)) AS touch_session FROM admin_sessions s JOIN qsl_admin_accounts a ON a.auth_version=s.auth_version LEFT JOIN admin_session_details d ON d.token_hash=s.token_hash WHERE a.install_version=? AND s.token_hash=? AND s.expires_at>UTC_TIMESTAMP()');
            $stmt->execute([app_config()['app']['auth_version']??'',hash('sha256',$provided)]);
            $session=$stmt->fetch();
            if ($session) {
                if(!empty($session['touch_session']))admin_session_touch($pdo,$session['token_hash']);
                return;
            }
        } catch (Throwable $error) { json_response(['error' => '登录服务暂时不可用。'], 503); }
        json_response(['error' => '登录已过期，请重新登录。'], 401);
    }
    $token = app_config()['app']['admin_token'] ?? '';
    if ($token === '') {
        json_response(['error' => '请先配置管理员 Token。'], 503);
    }

    $provided = $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '';
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';

    if (strpos($auth, 'Bearer ') === 0) {
        $provided = substr($auth, 7);
    }

    if (!hash_equals($token, $provided)) {
        json_response(['error' => '无管理员权限。'], 401);
    }
}

function require_fields(array $data, array $fields): void
{
    foreach ($fields as $field) {
        if (!isset($data[$field]) || trim((string) $data[$field]) === '') {
            json_response(['error' => '缺少必填字段：' . $field], 422);
        }
    }
}

function normalize_date(?string $date): ?string
{
    $date = trim((string) $date);
    if ($date === '') {
        return null;
    }

    $parsed = DateTime::createFromFormat('Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date) {
        json_response(['error' => '日期格式必须是 YYYY-MM-DD。'], 422);
    }

    return $date;
}

/**
 * New card IDs, "QSL-20261227-K7M4": the last part is read off a label and typed by hand, so it is four characters
 * without those easily mistaken for another (0 O, 1 I L) and without vowels, which could spell words. Cards made
 * before keep their eight-character IDs. An ID only names a card; the receipt page needs the card's own token.
 */
function card_numbers(PDO $pdo, int $count): array
{
    $prefix = 'QSL-' . date('Ymd') . '-'; $characters = '23456789BCDFGHJKMNPQRSTVWXYZ'; $numbers = [];
    for ($round = 0; count($numbers) < $count; $round++) {
        $length = 4 + intdiv($round, 20);   // a day with hundreds of thousands of cards goes on with longer ones
        $batch = [];
        for ($i = count($numbers); $i < $count; $i++) {
            $number = $prefix;
            for ($n = 0; $n < $length; $n++) $number .= $characters[random_int(0, strlen($characters) - 1)];
            if (!isset($numbers[$number])) $batch[$number] = true;
        }
        if (!$batch) continue;
        $s = $pdo->prepare('SELECT record_no FROM qsl_cards WHERE record_no IN (' . implode(',', array_fill(0, count($batch), '?')) . ')');
        $s->execute(array_keys($batch));
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $taken) unset($batch[$taken]);
        $numbers += $batch;
    }
    return array_keys($numbers);
}
function generate_record_no(PDO $pdo): string { return card_numbers($pdo, 1)[0]; }

function generate_public_token(PDO $pdo): string
{
    do {
        $token = bin2hex(random_bytes(16));
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM qsl_cards WHERE public_token = ?');
        $stmt->execute([$token]);
    } while ((int) $stmt->fetchColumn() > 0);

    return $token;
}

function validate_return_address($address): string
{
    if (!is_string($address) || strlen($address) > 8000) {
        json_response(['error' => '回邮地址格式不正确或内容过长。'], 422);
    }
    return trim($address);
}

function owner_return_address(): string
{
    $address = db()->query('SELECT return_address FROM qsl_owner_settings WHERE id = 1')->fetchColumn();
    return $address === false ? '' : (string) $address;
}

function validate_incoming_card_received($value): int
{
    if (!in_array($value, [true, false, 0, 1, '0', '1'], true)) {
        json_response(['error' => '来卡状态必须是开关值。'], 422);
    }
    return (int) $value;
}

function card_public_shape(array $card): array
{
    $result = [
        'record_no' => $card['record_no'],
        'call_sign' => $card['call_sign'],
        'sent_date' => $card['sent_date'],
        'received_date' => $card['received_date'],
        'status' => $card['status'],
        'incoming_card_received' => (bool) $card['incoming_card_received'],
    ];
    // an item is no card exchange: nothing is asked back
    if (($card['card_kind'] ?? '') === 'item') return $result + ['item' => true];
    if ($card['status'] === 'received' && !empty($card['received_date']) && !$result['incoming_card_received']) {
        $override = trim((string) ($card['return_address'] ?? ''));
        $result['return_address'] = $override !== '' ? $override : owner_return_address();
    }
    return $result;
}
