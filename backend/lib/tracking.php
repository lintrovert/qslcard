<?php
declare(strict_types=1);
// Shipment tracking for shipping records (qsl_cards). Manual by default: carrier + tracking number, a link to a
// tracking page, and statuses set by hand. Optional automatic lookup (off until the owner adds an API key):
// 17TRACK (preferred), Kuaidi100 or 51Tracking, run by a PHP-native schedule after page responses (no cron/systemd).
require_once __DIR__ . '/business-audit.php';
require_once __DIR__ . '/agreement.php';

const TRACKING_DEFAULT_CARRIER = 'cn_letter';
const TRACKING_STATUSES = ['in_transit', 'delivered', 'returned', 'exception'];
const TRACKING_UNIVERSAL_URL = 'https://t.17track.net/#nums={no}';
const TRACKING_PUBLIC_QUERY_SECONDS = 3600;
const TRACKING_PROVIDERS = ['none', '17track', 'kuaidi100', '51tracking'];
/** our carrier code => 51Tracking courier code (anything else: asked from its courier detection) */
const TRACKING_51_COURIERS = ['chinapost' => 'china-post', 'ems' => 'china-ems', 'sf' => 'sf-express', 'hkpost' => 'hong-kong-post', 'jd' => 'jd', 'yto' => 'yto',
    'zto' => 'zto', 'sto' => 'sto', 'yunda' => 'yunda', 'dhl' => 'dhl', 'fedex' => 'fedex', 'ups' => 'ups'];   // visitor tracking on: at most one live lookup per card per hour

/** code => [name_zh, name_en, link template ({no}) or '' for none, Kuaidi100 company code or '' when not queryable] */
function tracking_carriers(): array {
    return [
        'cn_letter' => ['中国邮政平信', 'China Post ordinary letter', '', ''],
        'chinapost' => ['中国邮政（挂号/小包）', 'China Post (registered / small packet)', TRACKING_UNIVERSAL_URL, 'youzhengguonei'],
        'ems' => ['EMS', 'EMS', TRACKING_UNIVERSAL_URL, 'ems'],
        'sf' => ['顺丰速运', 'SF Express', TRACKING_UNIVERSAL_URL, 'shunfeng'],
        'hkpost' => ['香港邮政', 'Hongkong Post', TRACKING_UNIVERSAL_URL, 'hkpost'],
        'jd' => ['京东物流', 'JD Logistics', TRACKING_UNIVERSAL_URL, 'jd'],
        'yto' => ['圆通速递', 'YTO Express', TRACKING_UNIVERSAL_URL, 'yuantong'],
        'zto' => ['中通快递', 'ZTO Express', TRACKING_UNIVERSAL_URL, 'zhongtong'],
        'sto' => ['申通快递', 'STO Express', TRACKING_UNIVERSAL_URL, 'shentong'],
        'yunda' => ['韵达快递', 'Yunda Express', TRACKING_UNIVERSAL_URL, 'yunda'],
        'dhl' => ['DHL', 'DHL', 'https://www.dhl.com/global-en/home/tracking/tracking-express.html?submit=1&tracking-id={no}', 'dhl'],
        'fedex' => ['FedEx', 'FedEx', 'https://www.fedex.com/fedextrack/?trknbr={no}', 'fedex'],
        'ups' => ['UPS', 'UPS', 'https://www.ups.com/track?tracknum={no}', 'ups'],
        'other' => ['其他', 'Other', '', ''],
    ];
}

/** Carrier name in a mail / page language. Brand names stay as they are; postal and generic names are translated. */
function tracking_carrier_name(string $code, string $language): string {
    if (!isset(tracking_carriers()[$code])) $code = 'other';
    $carrier = tracking_carriers()[$code];
    $local = [
        'cn_letter' => ['ja' => '中国郵政 普通郵便', 'fr' => 'China Post, lettre ordinaire', 'ru' => 'Почта Китая, простое письмо'],
        'chinapost' => ['ja' => '中国郵政（書留・小形包装物）', 'fr' => 'China Post (recommandé / petit paquet)', 'ru' => 'Почта Китая (заказное / мелкий пакет)'],
        'hkpost' => ['ja' => '香港郵政', 'fr' => 'Hongkong Post', 'ru' => 'Почта Гонконга'],
        'other' => ['ja' => 'その他', 'fr' => 'Autre', 'ru' => 'Другое'],
    ];
    if ($language === 'zh') return $carrier[0];
    return $local[$code][$language] ?? $carrier[1];
}

/** Carrier recognised from the number's format, or null when no rule matches (then the chosen carrier is kept). */
function tracking_detect(string $number): ?string {
    $n = strtoupper(preg_replace('/\s+/', '', $number));
    if ($n === '') return null;
    $rules = [
        '/^(7000|7120)[0-9]*$/D' => 'cn_letter',          // China Post ordinary-letter barcode
        '/^R[A-Z][0-9]{9}CN$/D' => 'chinapost',           // registered letter (UPU S10, CN)
        '/^[LUC][A-Z][0-9]{9}CN$/D' => 'chinapost',       // small packet / e-commerce / parcel (CN)
        '/^E[A-Z][0-9]{9}CN$/D' => 'ems',                 // EMS international
        '/^[A-Z]{2}[0-9]{9}HK$/D' => 'hkpost',            // any UPU S10 item ending HK
        '/^SF[0-9A-Z]{6,}$/D' => 'sf',
        '/^JD[A-Z]?[0-9A-Z]{6,}$/D' => 'jd',
        '/^YT[0-9]{10,15}$/D' => 'yto',
        '/^1Z[0-9A-Z]{16}$/D' => 'ups',
    ];
    foreach ($rules as $pattern => $carrier) if (preg_match($pattern, $n)) return $carrier;
    return null;
}

/** Carrier code from a code, Chinese/English name or common short name (CSV input); null when unknown. */
function tracking_carrier_lookup(string $value): ?string {
    $v = strtolower(preg_replace('/[\s()（）\/]+/u', '', $value));
    if ($v === '') return null;
    $aliases = ['平信' => 'cn_letter', '中国邮政平信' => 'cn_letter', '挂号' => 'chinapost', '挂号信' => 'chinapost', '中国邮政' => 'chinapost', '邮政' => 'chinapost', 'chinapost' => 'chinapost',
        '顺丰' => 'sf', 'sf' => 'sf', '香港邮政' => 'hkpost', 'hkpost' => 'hkpost', '京东' => 'jd', '圆通' => 'yto', '中通' => 'zto', '申通' => 'sto', '韵达' => 'yunda', '其他' => 'other'];
    if (isset($aliases[$v])) return $aliases[$v];
    foreach (tracking_carriers() as $code => [$zh, $en]) if (in_array($v, [$code, strtolower(preg_replace('/[\s()（）\/]+/u', '', $zh)), strtolower(preg_replace('/[\s()（）\/]+/u', '', $en))], true)) return $code;
    return null;
}

/** Link to a tracking page, or '' (ordinary letters and numbers without a link). */
function tracking_url(string $carrier, string $number, string $customUrl = ''): string {
    if ($number === '') return '';
    if ($carrier === 'other') return $customUrl === '' ? '' : str_replace('{no}', rawurlencode($number), $customUrl);
    $template = tracking_carriers()[$carrier][2] ?? '';
    return $template === '' ? '' : str_replace('{no}', rawurlencode($number), $template);
}

/** Validates manual input; carrier is detected from the number when not given. */
function tracking_input(array $data): array {
    $number = strtoupper(preg_replace('/\s+/', '', (string) ($data['tracking_no'] ?? '')));
    if (!preg_match('/^[0-9A-Z-]{0,64}$/D', $number)) throw new InvalidArgumentException('运单号只能包含字母、数字和短横线，最长 64 位。');
    $carrier = $data['carrier'] ?? '';
    if (!is_string($carrier)) throw new InvalidArgumentException('承运商格式不正确。');
    if ($carrier === '') $carrier = tracking_detect($number) ?? TRACKING_DEFAULT_CARRIER;
    if (!isset(tracking_carriers()[$carrier])) throw new InvalidArgumentException('不支持的承运商。');
    $custom = trim((string) ($data['custom_url'] ?? ''));
    if ($carrier !== 'other') $custom = '';
    if ($custom !== '') {
        $parts = parse_url(str_replace('{no}', 'X', $custom));
        if (strlen($custom) > 500 || !$parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || preg_match('/[\s<>"]/', $custom)) throw new InvalidArgumentException('查询链接须为 HTTPS 地址，可用 {no} 代表运单号。');
    }
    $status = $data['status'] ?? 'in_transit';
    if (!in_array($status, TRACKING_STATUSES, true)) throw new InvalidArgumentException('物流状态不正确。');
    $note = trim((string) ($data['note'] ?? ''));
    if (mb_strlen($note) > 300) throw new InvalidArgumentException('备注过长。');
    return ['carrier' => $carrier, 'tracking_no' => $number, 'custom_url' => $custom, 'status' => $status, 'note' => $note];
}

function tracking_status_label(string $status, string $language = 'zh'): string {
    $labels = ['zh' => ['in_transit' => '运输中', 'delivered' => '已投递', 'returned' => '已退回', 'exception' => '异常'],
               'en' => ['in_transit' => 'In transit', 'delivered' => 'Delivered', 'returned' => 'Returned', 'exception' => 'Exception']];
    return $labels[$language === 'zh' ? 'zh' : 'en'][$status] ?? $status;
}

function tracking_get(PDO $pdo, int $cardId, bool $events = true): ?array {
    $s = $pdo->prepare('SELECT * FROM qsl_card_tracking WHERE card_id=?'); $s->execute([$cardId]); $row = $s->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $carrier = tracking_carriers()[$row['carrier']] ?? tracking_carriers()['other'];
    $row['carrier_name'] = $carrier[0]; $row['carrier_name_en'] = $carrier[1];
    $row['url'] = tracking_url($row['carrier'], $row['tracking_no'], $row['custom_url']);
    if ($events) {
        $e = $pdo->prepare('SELECT occurred_at,description,location,source FROM qsl_tracking_events WHERE card_id=? ORDER BY occurred_at DESC,id DESC LIMIT 100');
        $e->execute([$cardId]); $row['events'] = $e->fetchAll(PDO::FETCH_ASSOC);
    }
    unset($row['provider_registered']);
    return $row;
}

/**
 * What the recipient sees on the QR confirmation page (no internal events or errors) — only when the owner has
 * switched visitor tracking on (Settings → 物流查询; off by default).
 */
function tracking_public(PDO $pdo, int $cardId, bool $mayQuery = false, ?callable $http = null): ?array {
    $settings = tracking_settings($pdo); $live = $settings['public_tracking'];
    $t = tracking_get($pdo, $cardId, false);
    if (!$t) return null;
    // Off: only what the owner has looked up by hand ("立即查询"), shown as a dated snapshot that does not update.
    if (!$live && empty($t['manual_checked_at'])) return null;
    // On: a live lookup when the visitor opens the page, at most once an hour per card, never for finished parcels.
    if ($live && $mayQuery && $settings['provider'] !== 'none' && $t['tracking_no'] !== '' && $t['carrier'] !== 'cn_letter' && !in_array($t['status'], ['delivered', 'returned'], true)
        && ($t['last_checked_at'] === null || strtotime($t['last_checked_at'] . ' UTC') < time() - TRACKING_PUBLIC_QUERY_SECONDS) && agreement_background_allowed($pdo)) {
        try { tracking_refresh($pdo, $cardId, $http); $t = tracking_get($pdo, $cardId, false); } catch (Throwable $e) { /* keep the stored result */ }
    }
    $names = [];
    foreach (['zh', 'en', 'ja', 'fr', 'ru'] as $language) $names[$language] = tracking_carrier_name($t['carrier'], $language);
    // the carrier's own events only: the owner's notes and manual marks stay internal
    $e = $pdo->prepare("SELECT occurred_at,description,location FROM qsl_tracking_events WHERE card_id=? AND source<>'manual' ORDER BY occurred_at DESC,id DESC LIMIT 30");
    $e->execute([$cardId]);
    return ['carrier' => $t['carrier'], 'carrier_name' => $t['carrier_name'], 'carrier_name_en' => $t['carrier_name_en'], 'carrier_names' => $names, 'tracking_no' => $t['tracking_no'], 'url' => $t['url'], 'status' => $t['status'],
        'live' => $live, 'updated_at' => $t['last_checked_at'], 'events' => $e->fetchAll(PDO::FETCH_ASSOC)];
}

function tracking_event(PDO $pdo, int $cardId, string $at, string $description, string $location, string $source): void {
    $description = mb_substr(trim($description), 0, 500); $location = mb_substr(trim($location), 0, 200);
    if ($description === '') return;
    $pdo->prepare('INSERT IGNORE INTO qsl_tracking_events (card_id,occurred_at,description,location,source,event_hash) VALUES (?,?,?,?,?,?)')
        ->execute([$cardId, $at, $description, $location, $source, hash('sha256', $at . '|' . $description . '|' . $location)]);
}

/** Manual save (inside the caller's transaction or on its own). Records a status-change event and an audit entry. */
function tracking_save(PDO $pdo, int $cardId, array $data): array {
    $in = tracking_input($data);
    $s = $pdo->prepare('SELECT * FROM qsl_card_tracking WHERE card_id=? FOR UPDATE'); $s->execute([$cardId]); $old = $s->fetch(PDO::FETCH_ASSOC);
    $numberChanged = !$old || $old['tracking_no'] !== $in['tracking_no'] || $old['carrier'] !== $in['carrier'];
    $statusChanged = !$old || $old['status'] !== $in['status'];
    $now = gmdate('Y-m-d H:i:s');
    $pdo->prepare('INSERT INTO qsl_card_tracking (card_id,carrier,tracking_no,custom_url,status,status_source,status_at) VALUES (?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE carrier=VALUES(carrier),tracking_no=VALUES(tracking_no),custom_url=VALUES(custom_url),status=VALUES(status),
        status_source=IF(?,VALUES(status_source),status_source),status_at=IF(?,VALUES(status_at),status_at),
        provider_registered=IF(?,\'\',provider_registered),last_checked_at=IF(?,NULL,last_checked_at),check_error=IF(?,\'\',check_error),manual_checked_at=IF(?,NULL,manual_checked_at)')
        ->execute([$cardId, $in['carrier'], $in['tracking_no'], $in['custom_url'], $in['status'], 'manual', $now, (int) $statusChanged, (int) $statusChanged, (int) $numberChanged, (int) $numberChanged, (int) $numberChanged, (int) $numberChanged]);
    // a new number: the carrier events of the old one no longer apply (the owner's own notes stay)
    if ($old && $numberChanged) $pdo->prepare("DELETE FROM qsl_tracking_events WHERE card_id=? AND source<>'manual'")->execute([$cardId]);
    if ($statusChanged || $in['note'] !== '') tracking_event($pdo, $cardId, $now, ($statusChanged ? '手动标记：' . tracking_status_label($in['status']) : '备注') . ($in['note'] !== '' ? ' · ' . $in['note'] : ''), '', 'manual');
    $fields = [];
    if ($numberChanged) $fields[] = 'tracking_no';
    if ($statusChanged) $fields[] = 'status';
    if ($in['note'] !== '') $fields[] = 'note';
    if ($fields) business_audit($pdo, 'tracking_update', 'card', (string) $cardId, ['fields' => $fields, 'status' => $in['status']]);
    return $in;
}

// ---------- automatic lookup (optional) ----------

function tracking_settings(PDO $pdo): array {
    $row = $pdo->query('SELECT * FROM qsl_tracking_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC) ?: ['provider' => 'none', 'interval_hours' => 12, 'secret' => '', 'updated_at' => null];
    $secret = [];
    if ($row['secret'] !== '') {
        require_once __DIR__ . '/credential-vault.php';
        try { $secret = vault_open('tracking:settings', $row['secret']); } catch (Throwable $e) { $secret = []; }
    }
    return ['provider' => $row['provider'], 'interval_hours' => (int) $row['interval_hours'], 'secret' => $secret, 'updated_at' => $row['updated_at'], 'public_tracking' => !empty($row['public_tracking']), 'auto_query' => !empty($row['auto_query'])];
}

/** Settings as shown to the owner: keys are write-only, only "is set" flags are returned. */
function tracking_settings_public(PDO $pdo): array {
    $s = tracking_settings($pdo);
    return ['provider' => $s['provider'], 'interval_hours' => $s['interval_hours'], 'key_17track' => ($s['secret']['17track_key'] ?? '') !== '',
        'key_kuaidi100' => ($s['secret']['kuaidi100_key'] ?? '') !== '' && ($s['secret']['kuaidi100_customer'] ?? '') !== '', 'key_51tracking' => ($s['secret']['51tracking_key'] ?? '') !== '', 'updated_at' => $s['updated_at'], 'public_tracking' => $s['public_tracking'], 'auto_query' => $s['auto_query']];
}

function tracking_settings_save(PDO $pdo, array $data): array {
    $provider = $data['provider'] ?? 'none';
    if (!in_array($provider, TRACKING_PROVIDERS, true)) throw new InvalidArgumentException('不支持的查询服务。');
    $hours = filter_var($data['interval_hours'] ?? 12, FILTER_VALIDATE_INT);
    if ($hours === false || $hours < 1 || $hours > 168) throw new InvalidArgumentException('查询间隔须为 1～168 小时。');
    $current = tracking_settings($pdo); $secret = $current['secret'];
    $public = array_key_exists('public_tracking', $data) ? $data['public_tracking'] : $current['public_tracking'];   // omitted = keep
    if (!is_bool($public)) throw new InvalidArgumentException('访客物流开关格式不正确。');
    // query mode: automatic (scheduled) or manual (only "立即查询" by the owner, or visitors when allowed); omitted = keep
    $auto = array_key_exists('auto_query', $data) ? $data['auto_query'] : $current['auto_query'];
    if (!is_bool($auto)) throw new InvalidArgumentException('查询方式格式不正确。');
    // every service keeps its own key: switching services never clears the others
    foreach (['17track_key' => 200, 'kuaidi100_key' => 200, 'kuaidi100_customer' => 200, '51tracking_key' => 200] as $key => $max) {
        if (!array_key_exists($key, $data)) continue;   // omitted = keep; '' = clear
        $value = $data[$key];
        if (!is_string($value) || strlen($value) > $max || preg_match('/[\x00-\x20]/', $value)) throw new InvalidArgumentException('API 密钥格式不正确。');
        if ($value === '') unset($secret[$key]); else $secret[$key] = $value;
    }
    if ($provider === '17track' && ($secret['17track_key'] ?? '') === '') throw new InvalidArgumentException('启用 17TRACK 前请填写 API 密钥。');
    if ($provider === 'kuaidi100' && (($secret['kuaidi100_key'] ?? '') === '' || ($secret['kuaidi100_customer'] ?? '') === '')) throw new InvalidArgumentException('启用快递100 前请填写 customer 和 key。');
    if ($provider === '51tracking' && ($secret['51tracking_key'] ?? '') === '') throw new InvalidArgumentException('启用 51Tracking 前请填写 API 密钥。');
    require_once __DIR__ . '/credential-vault.php';
    $sealed = $secret ? vault_seal('tracking:settings', $secret) : '';
    $pdo->prepare('INSERT INTO qsl_tracking_settings (id,provider,interval_hours,secret,public_tracking,auto_query) VALUES (1,?,?,?,?,?) ON DUPLICATE KEY UPDATE provider=VALUES(provider),interval_hours=VALUES(interval_hours),secret=VALUES(secret),public_tracking=VALUES(public_tracking),auto_query=VALUES(auto_query)')
        ->execute([$provider, $hours, $sealed, (int) $public, (int) $auto]);
    business_audit($pdo, 'settings_tracking', 'settings', 'tracking', ['status' => $provider, 'kind' => $public ? 'public' : 'private']);
    return tracking_settings_public($pdo);
}

/** POST JSON/form (or GET) to a provider over HTTPS only. Returns [status, decoded body]. Tests inject their own. */
function tracking_http(string $url, array $headers, string $body, string $method = 'POST'): array {
    $c = curl_init($url);
    curl_setopt_array($c, $method === 'GET' ? [CURLOPT_HTTPGET => true] : [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body]);
    curl_setopt_array($c, [ CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true]);
    $raw = curl_exec($c); $status = (int) curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
    if ($raw === false) throw new RuntimeException('查询服务暂时无法连接');
    return [$status, json_decode((string) $raw, true) ?: []];
}

/** Normalised result: ['status' => one of TRACKING_STATUSES|null, 'events' => [[at, description, location]], 'error' => string] */
function tracking_query_17track(array $secret, string $number, bool $register, callable $http): array {
    $headers = ['Content-Type: application/json', '17token: ' . $secret['17track_key']];
    $base = 'https://api.17track.net/track/v2.2/';
    if ($register) {
        [$code, $body] = $http($base . 'register', $headers, json_encode([['number' => $number]]));
        if ($code === 401 || $code === 403) return ['status' => null, 'events' => [], 'error' => '17TRACK 拒绝访问，请检查 API 密钥'];
        $rejected = $body['data']['rejected'][0]['error']['code'] ?? null;
        if ($rejected !== null && (int) $rejected !== -18019901) return ['status' => null, 'events' => [], 'error' => '17TRACK 未接受该单号：' . mb_substr((string) ($body['data']['rejected'][0]['error']['message'] ?? ''), 0, 120)];
    }
    [$code, $body] = $http($base . 'gettrackinfo', $headers, json_encode([['number' => $number]]));
    if ($code === 401 || $code === 403) return ['status' => null, 'events' => [], 'error' => '17TRACK 拒绝访问，请检查 API 密钥'];
    $info = $body['data']['accepted'][0]['track_info'] ?? null;
    if (!is_array($info)) return ['status' => null, 'events' => [], 'error' => '17TRACK 暂无该单号的信息'];
    $latest = (string) ($info['latest_status']['status'] ?? ''); $sub = (string) ($info['latest_status']['sub_status'] ?? '');
    $status = match (true) {
        $latest === 'Delivered' => 'delivered',
        str_contains($sub, 'Return') => 'returned',
        in_array($latest, ['Exception', 'DeliveryFailure', 'Expired'], true) => 'exception',
        in_array($latest, ['InTransit', 'InfoReceived', 'AvailableForPickup', 'OutForDelivery'], true) => 'in_transit',
        default => null,
    };
    $events = [];
    foreach (($info['tracking']['providers'][0]['events'] ?? []) as $e) {
        $time = strtotime((string) ($e['time_utc'] ?? $e['time_iso'] ?? ''));
        if ($time) $events[] = [gmdate('Y-m-d H:i:s', $time), (string) ($e['description'] ?? ''), (string) ($e['location'] ?? '')];
    }
    return ['status' => $status, 'events' => $events, 'error' => $status === null && !$events ? '17TRACK 暂无物流信息' : ''];
}

/**
 * 51Tracking (API v4, same layout as TrackingMore v4): add the number ("already exists" is fine), then read its result.
 * Field names of both v4 (delivery_status, checkpoint_date / tracking_detail / location) and the older v2
 * (status, Date / StatusDescription / Details) are read. Times without an offset are taken as China time for Chinese
 * carriers, UTC otherwise.
 */
function tracking_query_51tracking(array $secret, string $carrier, string $number, callable $http): array {
    $base = 'https://api.51Tracking.com/v4/';
    $headers = ['Content-Type: application/json', 'Tracking-Api-Key: ' . $secret['51tracking_key']];
    $denied = ['status' => null, 'events' => [], 'error' => '51Tracking 拒绝访问，请检查 API 密钥'];
    $meta = static fn(array $body): int => (int) ($body['meta']['code'] ?? 0);
    $code = TRACKING_51_COURIERS[$carrier] ?? '';
    if ($code === '') {
        [$status, $body] = $http($base . 'couriers/detect', $headers, json_encode(['tracking_number' => $number]));
        if ($status === 401 || $status === 403 || $meta($body) === 401) return $denied;
        $code = (string) ($body['data'][0]['courier_code'] ?? '');
        if ($code === '') return ['status' => null, 'events' => [], 'error' => '51Tracking 无法识别该单号的承运商'];
    }
    [$status, $body] = $http($base . 'trackings/create', $headers, json_encode(['tracking_number' => $number, 'courier_code' => $code]));
    if ($status === 401 || $status === 403 || $meta($body) === 401) return $denied;
    if (!in_array($meta($body), [200, 201, 4101, 4016], true) && $meta($body) !== 0) return ['status' => null, 'events' => [], 'error' => '51Tracking：' . mb_substr((string) ($body['meta']['message'] ?? ('HTTP ' . $status)), 0, 120)];
    $item = is_array($body['data'] ?? null) && (isset($body['data']['origin_info']) || isset($body['data']['delivery_status'])) ? $body['data'] : null;
    if (!$item || empty($item['origin_info']['trackinfo'])) {
        [$status, $body] = $http($base . 'trackings/get?' . http_build_query(['tracking_numbers' => $number, 'courier_code' => $code]), $headers, '', 'GET');
        if ($status === 401 || $status === 403 || $meta($body) === 401) return $denied;
        $data = $body['data'] ?? null;
        $item = is_array($data) ? (array_is_list($data) ? ($data[0] ?? null) : $data) : null;
        if (!is_array($item)) return ['status' => null, 'events' => [], 'error' => '51Tracking 暂无该单号的信息'];
    }
    $state = strtolower((string) ($item['delivery_status'] ?? $item['status'] ?? ''));
    $sub = strtolower((string) ($item['substatus'] ?? ''));
    $mapped = match (true) {
        $state === 'delivered' => 'delivered',
        str_contains($sub, 'return') => 'returned',
        in_array($state, ['exception', 'undelivered', 'expired'], true) => 'exception',
        in_array($state, ['transit', 'pickup', 'inforeceived'], true) => 'in_transit',
        default => null,
    };
    $china = in_array($carrier, ['chinapost', 'ems', 'sf', 'jd', 'yto', 'zto', 'sto', 'yunda', 'cn_letter'], true);
    $events = [];
    foreach ([$item['origin_info']['trackinfo'] ?? [], $item['destination_info']['trackinfo'] ?? []] as $list) foreach ((array) $list as $e) {
        if (!is_array($e)) continue;
        $raw = trim((string) ($e['checkpoint_date'] ?? $e['Date'] ?? ''));
        if ($raw === '') continue;
        $time = preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $raw) ? strtotime($raw) : strtotime($raw . ($china ? ' Asia/Shanghai' : ' UTC'));
        $description = (string) ($e['tracking_detail'] ?? $e['StatusDescription'] ?? '');
        $location = (string) ($e['location'] ?? (isset($e['tracking_detail']) ? '' : ($e['Details'] ?? '')));
        if ($time) $events[] = [gmdate('Y-m-d H:i:s', $time), $description, $location];
    }
    return ['status' => $mapped, 'events' => $events, 'error' => $mapped === null && !$events ? '51Tracking 暂无物流信息' : ''];
}

function tracking_query_kuaidi100(array $secret, string $carrier, string $number, callable $http): array {
    $com = tracking_carriers()[$carrier][3] ?? '';
    if ($carrier === 'chinapost' && str_ends_with($number, 'CN')) $com = 'youzhengguoji';
    if ($com === '') return ['status' => null, 'events' => [], 'error' => '快递100 不支持此承运商'];
    $param = json_encode(['com' => $com, 'num' => $number, 'resultv2' => '1'], JSON_UNESCAPED_UNICODE);
    $form = http_build_query(['customer' => $secret['kuaidi100_customer'], 'sign' => strtoupper(md5($param . $secret['kuaidi100_key'] . $secret['kuaidi100_customer'])), 'param' => $param]);
    [$code, $body] = $http('https://poll.kuaidi100.com/poll/query.do', ['Content-Type: application/x-www-form-urlencoded'], $form);
    if (!isset($body['state'])) return ['status' => null, 'events' => [], 'error' => '快递100：' . mb_substr((string) ($body['message'] ?? ('HTTP ' . $code)), 0, 120)];
    $state = (string) $body['state'];
    $status = match (true) {
        $state === '3' || str_starts_with($state, '30') => 'delivered',
        in_array($state, ['4', '6', '14'], true) || str_starts_with($state, '40') => 'returned',
        $state === '2' || str_starts_with($state, '20') => 'exception',
        default => 'in_transit',
    };
    $events = [];
    foreach (($body['data'] ?? []) as $e) {
        $time = strtotime(((string) ($e['ftime'] ?? $e['time'] ?? '')) . ' Asia/Shanghai');
        if ($time) $events[] = [gmdate('Y-m-d H:i:s', $time), (string) ($e['context'] ?? ''), (string) ($e['areaName'] ?? $e['location'] ?? '')];
    }
    return ['status' => $status, 'events' => $events, 'error' => ''];
}

/** Queries one record with the configured provider and stores status + events. Returns the stored tracking row. */
function tracking_refresh(PDO $pdo, int $cardId, ?callable $http = null, bool $manual = false): array {
    $settings = tracking_settings($pdo);
    if ($settings['provider'] === 'none') throw new InvalidArgumentException('尚未启用自动查询，请在物流查询设置中填写 API 密钥并选择服务。');
    $s = $pdo->prepare('SELECT * FROM qsl_card_tracking WHERE card_id=?'); $s->execute([$cardId]); $row = $s->fetch(PDO::FETCH_ASSOC);
    if ($row && $row['carrier'] === 'cn_letter') throw new InvalidArgumentException('中国邮政平信无法在线查询，请手动更新状态。');
    if (!$row || $row['tracking_no'] === '') throw new InvalidArgumentException('该记录尚无运单号。');
    $http = $http ?? 'tracking_http';
    try {
        $result = match ($settings['provider']) {
            '17track' => tracking_query_17track($settings['secret'], $row['tracking_no'], $row['provider_registered'] !== '17track', $http),
            '51tracking' => tracking_query_51tracking($settings['secret'], $row['carrier'], $row['tracking_no'], $http),
            default => tracking_query_kuaidi100($settings['secret'], $row['carrier'], $row['tracking_no'], $http),
        };
    } catch (Throwable $error) { $result = ['status' => null, 'events' => [], 'error' => $error instanceof RuntimeException ? $error->getMessage() : '查询失败']; }
    $pdo->beginTransaction();
    try {
        foreach ($result['events'] as [$at, $description, $location]) tracking_event($pdo, $cardId, $at, $description, $location, $settings['provider']);
        $last = $result['events'] ? $result['events'][0] : null;
        foreach ($result['events'] as $e) if ($last === null || $e[0] > $last[0]) $last = $e;
        $pdo->prepare('UPDATE qsl_card_tracking SET last_checked_at=UTC_TIMESTAMP(),check_error=?,
            provider_registered=IF(?=\'17track\' AND ?=\'\',\'17track\',provider_registered),
            status_source=IF(? IS NULL OR ?=status,status_source,?),status_at=IF(? IS NULL OR ?=status,status_at,UTC_TIMESTAMP()),status=COALESCE(?,status),
            last_event=IF(?=\'\',last_event,?),manual_checked_at=IF(?,UTC_TIMESTAMP(),manual_checked_at) WHERE card_id=?')   // MySQL applies SET left to right: compare before status changes
            ->execute([mb_substr($result['error'], 0, 300), $settings['provider'], $result['error'], $result['status'], $result['status'], $settings['provider'], $result['status'], $result['status'], $result['status'],
                $last ? $last[1] : '', $last ? mb_substr($last[1] . ($last[2] !== '' ? ' · ' . $last[2] : ''), 0, 500) : '', (int) $manual, $cardId]);
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    return tracking_get($pdo, $cardId);
}

/** Records due for an automatic lookup: has a number, not ordinary letters, not finished, card from the last 180 days. */
function tracking_due(PDO $pdo, int $intervalHours, int $limit = 20): array {
    $s = $pdo->prepare("SELECT t.card_id FROM qsl_card_tracking t JOIN qsl_cards c ON c.id=t.card_id
        WHERE t.tracking_no<>'' AND t.carrier<>'cn_letter' AND t.status IN ('in_transit','exception') AND c.created_at>UTC_TIMESTAMP()-INTERVAL 180 DAY
        AND (t.last_checked_at IS NULL OR t.last_checked_at<UTC_TIMESTAMP()-INTERVAL ? HOUR) ORDER BY t.last_checked_at IS NOT NULL, t.last_checked_at LIMIT " . max(1, $limit));
    $s->execute([$intervalHours]); return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
}

/** PHP-native schedule (automatic query mode only): called from site.php; at most once an hour per site, after the response. */
function tracking_schedule_background(): void {
    try {
        if (PHP_SAPI === 'cli') return;
        if (!empty($GLOBALS['platform_tenant']) && !platform_permissions($GLOBALS['platform_tenant'])['cards']) return;
        $dir = dirname(__DIR__) . '/cache';
        if (!is_dir($dir) || !is_writable($dir)) return;
        $scope = substr(hash('sha256', (string) (app_config()['db']['database'] ?? '')), 0, 16);
        $path = $dir . '/tracking-tick-' . $scope . '.txt';
        $handle = @fopen($path, 'c+'); if (!$handle) return;
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) return;
            clearstatcache(true, $path);
            if ((int) trim((string) stream_get_contents($handle)) > time() - 3600) return;
            ftruncate($handle, 0); rewind($handle); fwrite($handle, (string) time()); fflush($handle); @chmod($path, 0600);
        } finally { flock($handle, LOCK_UN); fclose($handle); }
        register_shutdown_function(static function (): void {
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            @set_time_limit(300); ignore_user_abort(true);
            try {
                $pdo = db(); $settings = tracking_settings($pdo);
                if ($settings['provider'] === 'none' || !$settings['auto_query'] || !agreement_background_allowed($pdo)) return;   // manual mode: no scheduled lookups
                foreach (tracking_due($pdo, $settings['interval_hours']) as $id) tracking_refresh($pdo, $id);
            } catch (Throwable $error) { error_log('Background tracking lookup failed: ' . get_class($error)); }
        });
    } catch (Throwable $error) { error_log('Tracking scheduling skipped: ' . get_class($error)); }
}
