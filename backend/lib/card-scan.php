<?php
declare(strict_types=1);
// 拍照录卡: photos of a received QSL card are read by an image model (one HTTPS request to Alibaba Cloud's Qwen, or to
// Xiaomi MiMo when the account chooses it) and the QSO they confirm is looked up in this site's log. The model only
// reads: what it returns is checked field by field here, the look-up is ordinary code (card_scan_match), and nothing is
// stored until the owner confirms (the page then uses qso-receipt.php and card-images.php like the receipt page does).
// Off until an account enters its own API key (sealed in its database) and switches it on; 站点功能 can switch it off
// for the whole site. Photos leave this site only when the owner presses 识别. Only counts are kept (qsl_card_scan_usage).
// What the model is asked to do is this site's own text (backend/config.php, see docs/received-gallery.md); without it
// the feature stays off.
require_once __DIR__ . '/logbook.php';
require_once __DIR__ . '/received.php';
require_once __DIR__ . '/qso-gallery.php';
require_once __DIR__ . '/site-features.php';

const CARD_SCAN_IMAGES = 2;        // front and back
const CARD_SCAN_QSOS = 8;          // contacts read from one card
const CARD_SCAN_MATCHES = 12;      // QSOs offered per card
const CARD_SCAN_DEFAULT_LIMIT = 300;
/**
 * The services that can read a card; addresses are fixed here, never taken from input. mode => [model, thinking, output
 * token limit (null = the model's own), seconds to wait (nginx gives a request 120 s)].
 * qwen: Alibaba Cloud Model Studio, Beijing. The general address works for every key of that region; one with the
 *   workspace id in it is recommended and the only one that is sure to get new models, so an account may enter its id.
 *   The documentation asks not to limit the output together with JSON mode, and allows JSON only without thinking.
 * mimo: pay-as-you-go keys (sk-…); Token Plan keys belong to other addresses.
 */
const CARD_SCAN_PROVIDERS = [
    'qwen' => ['host' => 'dashscope.aliyuncs.com', 'workspace_host' => '%s.cn-beijing.maas.aliyuncs.com', 'path' => '/compatible-mode/v1/chat/completions', 'modes' => [
        'fast' => ['qwen3.7-flash', false, null, 60],
        'careful' => ['qwen3.7-plus', false, null, 90],
        'pro' => ['qwen4-max', false, null, 100],
    ]],
    'mimo' => ['host' => 'api.xiaomimimo.com', 'workspace_host' => null, 'path' => '/v1/chat/completions', 'modes' => [
        'fast' => ['mimo-v2.6-flash', false, 2000, 60],
        'careful' => ['mimo-v2.6-flash', true, 12000, 100],
        'pro' => ['mimo-v2.6-pro', true, 12000, 100],
    ]],
];

const CARD_SCAN_NO_INSTRUCTIONS = '尚未配置识别说明，无法使用拍照录卡。请由系统管理员在 backend/config.php 中填写。';

/** The service refused or failed; the message is for the owner. */
class CardScanException extends RuntimeException {}

// ---------- settings and usage ----------

/** The stored settings with the keys opened ('keys' per service, 'key' = the chosen service's). For this file only. */
function card_scan_settings(PDO $pdo): array
{
    $row = $pdo->query('SELECT enabled,provider,mode,workspace,monthly_limit,secret,updated_at FROM qsl_card_scan_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC)
        ?: ['enabled' => 0, 'provider' => 'qwen', 'mode' => 'careful', 'workspace' => '', 'monthly_limit' => CARD_SCAN_DEFAULT_LIMIT, 'secret' => '', 'updated_at' => null];
    $secret = [];
    if ($row['secret'] !== '') {
        require_once __DIR__ . '/credential-vault.php';
        try { $secret = vault_open('card-scan:settings', $row['secret']); } catch (Throwable $e) { $secret = []; }
    }
    $provider = isset(CARD_SCAN_PROVIDERS[$row['provider']]) ? $row['provider'] : 'qwen'; $keys = [];
    foreach (array_keys(CARD_SCAN_PROVIDERS) as $name) $keys[$name] = is_string($secret[$name] ?? null) ? $secret[$name] : '';
    return ['enabled' => (bool) $row['enabled'], 'provider' => $provider, 'mode' => isset(CARD_SCAN_PROVIDERS[$provider]['modes'][$row['mode']]) ? $row['mode'] : 'careful',
        'workspace' => $row['workspace'], 'monthly_limit' => (int) $row['monthly_limit'], 'keys' => $keys, 'key' => $keys[$provider], 'updated_at' => $row['updated_at']];
}

function card_scan_usage(PDO $pdo): array
{
    $s = $pdo->prepare('SELECT scans,prompt_tokens,completion_tokens FROM qsl_card_scan_usage WHERE month=?'); $s->execute([gmdate('Y-m')]);
    $row = $s->fetch(PDO::FETCH_ASSOC) ?: [];
    return ['month' => gmdate('Y-m'), 'scans' => (int) ($row['scans'] ?? 0), 'prompt_tokens' => (int) ($row['prompt_tokens'] ?? 0), 'completion_tokens' => (int) ($row['completion_tokens'] ?? 0)];
}

/** Settings as shown to the owner: keys are write-only, only whether one is saved per service is returned. */
function card_scan_settings_public(PDO $pdo): array
{
    $s = card_scan_settings($pdo); $providers = [];
    foreach (CARD_SCAN_PROVIDERS as $name => $spec) $providers[$name] = ['key' => $s['keys'][$name] !== '', 'models' => array_map(static fn(array $mode): string => $mode[0], $spec['modes'])];
    return ['enabled' => $s['enabled'], 'provider' => $s['provider'], 'mode' => $s['mode'], 'workspace' => $s['workspace'], 'monthly_limit' => $s['monthly_limit'],
        'providers' => $providers, 'usage' => card_scan_usage($pdo), 'updated_at' => $s['updated_at']];
}

/** Checks what the settings form sent; what it leaves out stays as it is. 'key' belongs to the chosen service ('' = remove it). */
function card_scan_settings_input(array $data, array $current): array
{
    $enabled = $data['enabled'] ?? $current['enabled'];
    if (!is_bool($enabled)) throw new InvalidArgumentException('开关格式不正确。');
    $provider = $data['provider'] ?? $current['provider'];
    if (!is_string($provider) || !isset(CARD_SCAN_PROVIDERS[$provider])) throw new InvalidArgumentException('不支持的识别服务。');
    $mode = $data['mode'] ?? $current['mode'];
    if (!is_string($mode) || !isset(CARD_SCAN_PROVIDERS[$provider]['modes'][$mode])) throw new InvalidArgumentException('不支持的识别方式。');
    $limit = filter_var($data['monthly_limit'] ?? $current['monthly_limit'], FILTER_VALIDATE_INT);
    if ($limit === false || $limit < 1 || $limit > 5000) throw new InvalidArgumentException('每月识别上限须为 1～5000 次。');
    // part of the address the photos are sent to: one plain host name label
    $workspace = is_string($data['workspace'] ?? $current['workspace']) ? strtolower(trim($data['workspace'] ?? $current['workspace'])) : '?';
    if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)?$/D', $workspace)) throw new InvalidArgumentException('业务空间 ID 格式不正确。');
    $keys = $current['keys'];
    if (array_key_exists('key', $data)) {
        $key = is_string($data['key']) ? trim($data['key']) : '?';
        if (strlen($key) > 200 || preg_match('/[^\x21-\x7e]/', $key) || ($key !== '' && strlen($key) < 8)) throw new InvalidArgumentException('API 密钥格式不正确。');
        if ($provider === 'mimo' && preg_match('/^t{1,2}p-/', $key)) throw new InvalidArgumentException('请填写 MiMo 按量付费的 API 密钥（sk- 开头），此处不支持 Token Plan 密钥。');
        $keys[$provider] = $key;
    }
    if ($enabled && card_scan_instructions() === '') throw new InvalidArgumentException(CARD_SCAN_NO_INSTRUCTIONS);
    if ($enabled && $keys[$provider] === '') throw new InvalidArgumentException('开启拍照录卡前请填写 API 密钥。');
    return ['enabled' => $enabled, 'provider' => $provider, 'mode' => $mode, 'workspace' => $workspace, 'monthly_limit' => $limit, 'keys' => $keys, 'key' => $keys[$provider]];
}

function card_scan_settings_save(PDO $pdo, array $data): array
{
    $new = card_scan_settings_input($data, card_scan_settings($pdo));
    require_once __DIR__ . '/credential-vault.php';
    $keys = array_filter($new['keys'], static fn(string $key): bool => $key !== '');
    $pdo->prepare('INSERT INTO qsl_card_scan_settings (id,enabled,provider,mode,workspace,monthly_limit,secret) VALUES (1,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE enabled=VALUES(enabled),provider=VALUES(provider),mode=VALUES(mode),workspace=VALUES(workspace),monthly_limit=VALUES(monthly_limit),secret=VALUES(secret)')
        ->execute([(int) $new['enabled'], $new['provider'], $new['mode'], $new['workspace'], $new['monthly_limit'], $keys ? vault_seal('card-scan:settings', $keys) : '']);
    business_audit($pdo, 'settings_card_scan', 'settings', 'card_scan', ['status' => $new['enabled'] ? 'on' : 'off', 'kind' => $new['provider'] . ':' . $new['mode']]);
    return card_scan_settings_public($pdo);
}

/** Whether this account may record cards at all: the log and the received-card photos (members: both permissions). */
function card_scan_allowed(): bool
{
    return logbook_allowed() && qso_gallery_allowed();
}

/** Whether 拍照录卡 is ready to use here: set up on this site, switched on with a key, and not switched off for the whole site. */
function card_scan_ready(PDO $pdo): bool
{
    if (!card_scan_allowed()) return false;
    $settings = card_scan_settings($pdo);
    return $settings['enabled'] && $settings['key'] !== '' && card_scan_instructions() !== '' && site_feature('card_scan');
}

/** Counts one scan before it is sent; false when this month's limit is reached. */
function card_scan_reserve(PDO $pdo, int $limit): bool
{
    $month = gmdate('Y-m');
    $pdo->prepare('INSERT IGNORE INTO qsl_card_scan_usage (month) VALUES (?)')->execute([$month]);
    $s = $pdo->prepare('UPDATE qsl_card_scan_usage SET scans=scans+1 WHERE month=? AND scans<?'); $s->execute([$month, $limit]);
    return $s->rowCount() === 1;
}

/** Takes a counted scan back: the service never processed it. */
function card_scan_refund(PDO $pdo): void
{
    $pdo->prepare('UPDATE qsl_card_scan_usage SET scans=scans-1 WHERE month=? AND scans>0')->execute([gmdate('Y-m')]);
}

// ---------- the request ----------

/** What the service is asked to do with the photos: backend/config.php 'card_scan' => ['instructions' => …]; '' = not set up. */
function card_scan_instructions(): string
{
    $text = app_config()['card_scan']['instructions'] ?? '';
    return is_string($text) ? trim($text) : '';
}

/** The request body: the photos first, then the instructions. $stations: this account's own call signs ({stations}). */
function card_scan_request(array $settings, array $jpegs, array $stations): array
{
    $own = implode(', ', array_slice(array_values(array_filter($stations, static fn($c) => is_string($c) && preg_match('/^[A-Z0-9\/]{3,32}$/D', $c))), 0, 10));

    $content = [];
    foreach ($jpegs as $jpeg) $content[] = ['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,' . base64_encode($jpeg)]];
    $content[] = ['type' => 'text', 'text' => str_replace('{stations}', $own, card_scan_instructions())];
    return ['messages' => [['role' => 'user', 'content' => $content]], 'response_format' => ['type' => 'json_object']] + card_scan_model($settings);
}

/** The part of a request that differs between the services: model, thinking, output limit, temperature. */
function card_scan_model(array $settings): array
{
    [$model, $thinking, $tokens] = CARD_SCAN_PROVIDERS[$settings['provider']]['modes'][$settings['mode']];
    $body = ['model' => $model] + ($settings['provider'] === 'qwen' ? ['enable_thinking' => $thinking] : ['thinking' => ['type' => $thinking ? 'enabled' : 'disabled']]);
    if ($tokens !== null) $body['max_completion_tokens'] = $tokens;
    if (!$thinking) $body['temperature'] = 0;   // MiMo fixes it while thinking
    return $body;
}

function card_scan_url(array $settings): string
{
    $spec = CARD_SCAN_PROVIDERS[$settings['provider']];
    return 'https://' . ($spec['workspace_host'] !== null && $settings['workspace'] !== '' ? sprintf($spec['workspace_host'], $settings['workspace']) : $spec['host']) . $spec['path'];
}

/** POST to the chosen service. Returns [HTTP status, decoded body]; status 0 = no connection. Tests pass their own. */
function card_scan_http(#[SensitiveParameter] array $settings, array $body, int $timeout): array
{
    $c = curl_init(card_scan_url($settings));
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', $settings['provider'] === 'mimo' ? 'api-key: ' . $settings['key'] : 'Authorization: Bearer ' . $settings['key']],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => $timeout, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true]);
    $raw = curl_exec($c); $status = (int) curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
    return [$raw === false ? 0 : $status, json_decode((string) $raw, true) ?: []];
}

/** The service's own error code and message (OpenAI shape, or Alibaba Cloud's flat one). */
function card_scan_fault(array $body): string
{
    $error = is_array($body['error'] ?? null) ? $body['error'] : $body; $text = '';
    foreach (['code', 'type', 'message'] as $key) if (is_string($error[$key] ?? null)) $text .= ' ' . $error[$key];
    return $text;
}

/** What a refusal means for the owner. The code decides where the same HTTP status covers several cases. */
function card_scan_error(int $status, array $body = []): string
{
    $fault = card_scan_fault($body); $has = static fn(string $pattern): bool => preg_match('/' . $pattern . '/i', $fault) === 1;
    return match (true) {
        $status === 0 => '识别服务暂时无法连接，请稍后重试。',
        $has('Arrearage|OUT_OF_SERVICE'), $status === 402 => '识别服务的账户欠费或余额不足，请充值后重试。',
        $has('FreeTierOnly|Free allocated quota|free tier') => '识别服务的免费额度已用完，请在服务商控制台关闭“仅使用免费额度”，或更换型号。',
        $has('data_?inspection|inappropriate content'), $status === 421 => '该图片未通过识别服务的内容审核。',
        $status === 401, $has('invalid_?api_?key') => '识别服务拒绝访问，请检查 API 密钥。',
        $status === 404, $has('model_?not_?(found|supported)|Model not exist|AccessDenied\.Unpurchased') => '识别服务未为该密钥开通所选型号，请在服务商控制台开通，或更换识别方式。',
        $status === 403 => '识别服务拒绝访问：该密钥无权限，或不允许从服务器所在地区访问。',
        $status === 429 => '识别服务请求过于频繁，请稍后重试。',
        $status === 400 => '识别服务无法处理本次请求，请更换清晰的照片重试。',
        default => '识别服务暂时不可用，请稍后重试。',
    };
}

/** One request; CardScanException when the service refuses. Only the status and the error code go to the server's log. */
function card_scan_call_service(array $settings, array $body, int $timeout, ?callable $http): array
{
    $http ??= 'card_scan_http';
    [$status, $answer] = $http($settings, $body, $timeout);
    if ($status === 400 && isset($body['response_format']) && preg_match('/response_format|json mode/i', card_scan_fault($answer))) {
        // a model that reads images but has no JSON mode: the instructions ask for JSON anyway
        unset($body['response_format']); [$status, $answer] = $http($settings, $body, $timeout);
    }
    if ($status === 200) return $answer;
    $error = is_array($answer['error'] ?? null) ? $answer['error'] : $answer;
    error_log('Card scan refused: ' . $settings['provider'] . ' HTTP ' . $status . ' ' . preg_replace('/[^A-Za-z0-9_.\/-]/', '', substr(is_string($error['code'] ?? null) ? $error['code'] : '', 0, 60)));
    throw new CardScanException(card_scan_error($status, $answer), $status);
}

/** Has the photos read. Returns [card (card_scan_parse), usage, photos (card_scan_photos)]; CardScanException when the service refuses. */
function card_scan_read(array $settings, array $jpegs, array $stations, ?callable $http = null): array
{
    $body = card_scan_call_service($settings, card_scan_request($settings, $jpegs, $stations), CARD_SCAN_PROVIDERS[$settings['provider']]['modes'][$settings['mode']][3], $http);
    $usage = ['prompt_tokens' => max(0, (int) ($body['usage']['prompt_tokens'] ?? 0)), 'completion_tokens' => max(0, (int) ($body['usage']['completion_tokens'] ?? 0))];
    $choice = $body['choices'][0] ?? [];
    if (($choice['finish_reason'] ?? '') === 'content_filter') return [null, $usage, []];
    $content = $choice['message']['content'] ?? '';
    if (!is_string($content)) return [null, $usage, []];
    return [card_scan_parse($content), $usage, card_scan_photos($content, array_map(static fn(string $jpeg): array => array_slice(getimagesizefromstring($jpeg) ?: [1, 1], 0, 2), $jpegs))];
}

/** A tiny text request that shows whether the key works for the chosen model (nothing about this site is sent). */
function card_scan_test(array $settings, ?callable $http = null): void
{
    if ($settings['key'] === '') throw new InvalidArgumentException('请先填写 API 密钥。');
    $body = card_scan_model($settings); unset($body['max_completion_tokens'], $body['max_tokens'], $body['reasoning_effort']);
    if (isset($body['thinking'])) $body['thinking'] = ['type' => 'disabled'];
    card_scan_call_service($settings, ['messages' => [['role' => 'user', 'content' => 'OK']]] + $body, 20, $http);
}

// ---------- what came back ----------

function card_scan_call($value): string
{
    $call = is_string($value) ? strtoupper(preg_replace('/\s+/', '', strtr($value, ['Ø' => '0', 'ø' => '0', '∅' => '0']))) : '';
    return preg_match('/^(?=.*[0-9])(?=.*[A-Z])[A-Z0-9][A-Z0-9\/]{2,31}$/D', $call) ? $call : '';
}

function card_scan_date($value): string
{
    if (!is_string($value) || !preg_match('/^([0-9]{4})-([0-9]{1,2})-([0-9]{1,2})$/D', trim($value), $m)) return '';
    if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[1] < 1945) return '';
    $date = sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
    return $date > gmdate('Y-m-d', time() + 86400) ? '' : $date;
}

function card_scan_time($value): string
{
    if (!is_string($value) && !is_int($value)) return '';
    $text = is_int($value) ? sprintf('%04d', $value) : trim($value);
    if (!preg_match('/^([0-9]{1,2}):?([0-9]{2})(?::?[0-9]{2})?\s*(?:Z|UTC|GMT)?$/Di', $text, $m) || (int) $m[1] > 23 || (int) $m[2] > 59) return '';
    return sprintf('%02d:%02d', $m[1], $m[2]);
}

/** ADIF band name from what a card shows: "20m", "20 M", "14 MHz", "14.270", 14074 (kHz), "70CM"; '' when unclear. */
function card_scan_band($band, $mhz = null): string
{
    $names = array_column(ADIF_BANDS, 0);
    $text = is_string($band) || is_int($band) || is_float($band) ? strtolower(str_replace([' ', ','], ['', '.'], (string) $band)) : '';
    if (in_array($text, $names, true)) return $text;
    $frequency = static function (float $value): string {
        if ($value >= 1800) $value /= 1000;   // kHz
        // cards often print the band as a round number of MHz, some of which lie just outside it
        $round = [10 => '30m', 18 => '17m', 24 => '12m', 5 => '60m', 1296 => '23cm'];
        return adif_band_for_mhz($value) ?: (fmod($value, 1.0) === 0.0 ? ($round[(int) $value] ?? '') : '');
    };
    if (preg_match('/^([0-9]+(?:\.[0-9]+)?)(mhz|khz)$/D', $text, $m)) return $frequency($m[2] === 'khz' ? (float) $m[1] / 1000 : (float) $m[1]);
    if (is_numeric($mhz) && (float) $mhz > 0 && ($found = $frequency((float) $mhz)) !== '') return $found;
    if (preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', $text)) return in_array($text . 'm', $names, true) && !in_array($text, ['2', '6'], true) && (float) $text >= 12 && adif_band_for_mhz((float) $text) === '' ? $text . 'm' : $frequency((float) $text);
    return '';
}

/** One contact as read (or as corrected by the owner), cleaned: ['date', 'swapped', 'time', 'band', 'mode', 'rst']. */
function card_scan_qso(array $q): array
{
    $date = card_scan_date($q['date'] ?? null); $swapped = '';
    // 05/03/2026: day and month cannot be told apart, so the other reading is tried too
    if ($date !== '' && preg_match('/^\s*[0-9]{1,2}\s*[\/.\-]\s*[0-9]{1,2}\s*[\/.\-]\s*[0-9]{2,4}\s*$/D', is_string($q['date_text'] ?? null) ? $q['date_text'] : '')) {
        [$y, $m, $d] = explode('-', $date);
        if ($m !== $d) $swapped = card_scan_date("$y-$d-$m");
    }
    $mode = is_string($q['mode'] ?? null) ? strtoupper(trim($q['mode'])) : '';
    $rst = is_string($q['rst'] ?? null) || is_int($q['rst'] ?? null) ? strtoupper(trim((string) $q['rst'])) : '';
    return ['date' => $date, 'swapped' => $swapped, 'time' => card_scan_time($q['time'] ?? null), 'band' => card_scan_band($q['band'] ?? null, $q['freq_mhz'] ?? null),
        'mode' => preg_match('/^[A-Z0-9][A-Z0-9 \/-]{1,19}$/D', $mode) ? $mode : '', 'rst' => preg_match('/^[+-]?[0-9A-Z+-]{1,9}$/D', $rst) ? $rst : ''];
}

/** The object in the model's answer, whatever is written around it (code fences, a sentence before). */
function card_scan_json(string $content): ?array
{
    $from = strpos($content, '{'); $to = strrpos($content, '}');
    $data = $from !== false && $to !== false && $to > $from ? json_decode(substr($content, $from, $to - $from + 1), true) : null;
    return is_array($data) ? $data : null;
}

/** The model's answer as checked fields: ['call', 'grid', 'qsos']; null when nothing usable came back. */
function card_scan_parse(string $content): ?array
{
    $data = card_scan_json($content);
    if ($data === null) return null;
    $grid = is_string($data['grid'] ?? null) ? strtoupper(preg_replace('/\s+/', '', $data['grid'])) : '';
    if (!preg_match('/^[A-R]{2}[0-9]{2}(?:[A-X]{2}(?:[0-9]{2})?)?$/D', $grid)) $grid = '';
    $qsos = [];
    foreach (is_array($data['qsos'] ?? null) ? array_slice(array_values($data['qsos']), 0, CARD_SCAN_QSOS) : [] as $q) {
        if (!is_array($q)) continue;
        $qso = card_scan_qso($q);
        if ($qso['date'] !== '' || $qso['time'] !== '' || $qso['band'] !== '' || $qso['mode'] !== '') $qsos[] = $qso;
    }
    $card = ['call' => card_scan_call($data['call'] ?? null), 'grid' => $grid, 'qsos' => $qsos];
    return $card['call'] === '' && !$qsos ? null : $card;
}

/**
 * Which side each photo shows and roughly where the card lies in it, one entry per photo sent: ['side' => 'picture' |
 * 'data' | 'both' | '', 'box' => [left, top, right, bottom] from 0 to 1, or null, 'turn' => quarter turns to the right that
 * make its text upright, 0 when not told]. $sizes: [width, height] of the photos.
 * The page looks for the exact edges itself.
 */
function card_scan_photos(string $content, array $sizes): array
{
    $data = card_scan_json($content)['photos'] ?? null;
    $data = is_array($data) ? array_values($data) : [];
    return array_map(static function (array $size, int $i) use ($data): array {
        $photo = is_array($data[$i] ?? null) ? $data[$i] : [];
        $side = in_array($photo['side'] ?? null, ['picture', 'data', 'both'], true) ? $photo['side'] : '';
        $turn = (int) array_search($photo['top'] ?? null, ['up', 'left', 'down', 'right'], true);
        $box = is_array($photo['box'] ?? null) ? array_values($photo['box']) : [];
        if (count($box) !== 4 || count(array_filter($box, static fn($v): bool => is_int($v) || is_float($v))) !== 4) return ['side' => $side, 'box' => null, 'turn' => $turn];
        // 0 to 1000 is expected; larger numbers can only be pixels
        $of = max($box) > 1000 ? $size : [1000, 1000];
        $box = array_map(static fn($v, int $k): float => round(min(1, max(0, $v / $of[$k % 2])), 4), $box, array_keys($box));
        return ['side' => $side, 'box' => $box[2] - $box[0] >= 0.15 && $box[3] - $box[1] >= 0.15 ? $box : null, 'turn' => $turn];
    }, $sizes, array_keys($sizes));
}

// ---------- finding the QSO ----------

/** The call sign without portable parts: JA1ABC/P, VK9/JA1ABC => JA1ABC. */
function card_scan_base_call(string $call): string
{
    $best = '';
    foreach (explode('/', strtoupper($call)) as $part) if (strlen($part) > strlen($best) && preg_match('/[0-9]/', $part) && preg_match('/[A-Z]/', $part)) $best = $part;
    return $best !== '' ? $best : strtoupper($call);
}

/** Whether two call signs differ only by one character or by letters and digits that look alike. */
function card_scan_similar(string $a, string $b): bool
{
    $like = static fn(string $c): string => strtr($c, ['0' => 'O', 'Q' => 'O', 'D' => 'O', '1' => 'I', 'L' => 'I', '5' => 'S', '8' => 'B', '2' => 'Z', '6' => 'G', 'V' => 'U']);
    return strlen($a) >= 4 && strlen($b) >= 4 && ($like($a) === $like($b) || levenshtein($a, $b) <= 1);
}

/** same | differ | unknown for a card's mode against a logged QSO (SSB covers USB/LSB, "DATA" any digital mode). */
function card_scan_mode_check(string $mode, array $row): string
{
    if ($mode === '') return 'unknown';
    $family = static fn(string $m): string => in_array($m, ['SSB', 'USB', 'LSB', 'PHONE', 'J3E', '2XSSB', '2WAY SSB'], true) ? 'SSB' : $m;
    $logged = array_filter([strtoupper((string) $row['mode']), strtoupper((string) $row['submode'])]);
    foreach ($logged as $m) if ($family($m) === $family($mode)) return 'same';
    if (in_array($mode, ['DATA', 'DIGI', 'DIGITAL', 'DIG'], true)) return array_intersect(array_map($family, $logged), ['SSB', 'CW', 'FM', 'AM']) ? 'differ' : 'same';
    return 'differ';
}

/** How one contact on the card agrees with one logged QSO: [checks per field, score]. */
function card_scan_compare(array $qso, array $row): array
{
    $day = substr($row['time_on'], 0, 10); $checks = ['date' => 'unknown', 'time' => 'unknown'];
    $minutes = static fn(string $a, string $b): float => (strtotime($a . ' UTC') - strtotime($b . ' UTC')) / 60;
    if ($qso['date'] !== '') {
        $away = abs($minutes($qso['date'] . ' 00:00', $day . ' 00:00')) / 1440;
        $checks['date'] = $away < .5 ? 'same' : ($qso['swapped'] === $day ? 'swapped' : ($away < 1.5 ? 'near' : 'differ'));
    }
    if ($qso['time'] !== '') {
        // the card's own day when it is this one or a neighbour, otherwise only the clock is compared
        $base = $checks['date'] === 'near' ? $qso['date'] : $day;
        $diff = $minutes($base . ' ' . $qso['time'], $row['time_on']);
        if ($checks['date'] !== 'near') $diff = $diff > 720 ? $diff - 1440 : ($diff < -720 ? $diff + 1440 : $diff);
        $away = abs($diff);
        $checks['time'] = $away <= 15 ? 'same' : ($away <= 60 ? 'near'
            : ($away <= 850 && min(fmod($away, 60), 60 - fmod($away, 60)) <= 10 ? 'offset' : 'differ'));   // local time on the card
    }
    $checks['band'] = $qso['band'] === '' || $row['band'] === '' ? 'unknown' : ($qso['band'] === strtolower($row['band']) ? 'same' : 'differ');
    $checks['mode'] = card_scan_mode_check($qso['mode'], $row);
    $points = ['date' => ['same' => 30, 'near' => 15, 'swapped' => 15, 'differ' => -20], 'time' => ['same' => 20, 'near' => 12, 'offset' => 10, 'differ' => -10],
        'band' => ['same' => 10, 'differ' => -10], 'mode' => ['same' => 10, 'differ' => -8]];
    $score = 0;
    foreach ($checks as $field => $result) $score += $points[$field][$result] ?? 0;
    return [$checks, $score];
}

/** Whether the agreement is good enough to tick the QSO for the owner: right day, nothing that contradicts it. */
function card_scan_convincing(string $call, array $checks): bool
{
    if ($call === 'similar' || $checks['band'] === 'differ' || $checks['mode'] === 'differ') return false;
    $clock = in_array($checks['time'], ['same', 'near', 'offset'], true);
    if ($checks['date'] === 'same') return $checks['time'] !== 'differ';
    return $clock && in_array($checks['date'], ['near', 'swapped'], true);
}

/**
 * QSOs in this account's log that the card may confirm, best first. With no QSO under the call sign as read, QSOs of
 * the same days whose call sign looks alike are offered instead (never ticked).
 */
function card_scan_match(PDO $pdo, string $call, array $qsos): array
{
    if ($call === '') return [];
    $source = qso_log_key($pdo); $base = card_scan_base_call($call);
    $columns = 'SELECT qso_id,station_id,call_sign,time_on,band,mode,submode,freq_hz,freq_rx_hz,rst_sent,rst_rcvd,gridsquare,qsl_sent,qsl_rcvd,qsl_rcvd_date,eqsl_rcvd FROM qsl_log_qsos WHERE source=?';
    $s = $pdo->prepare($columns . ' AND (call_sign=? OR call_sign=? OR call_sign LIKE ? OR call_sign LIKE ?) ORDER BY time_on DESC,qso_id DESC LIMIT 500');
    $s->execute([$source, $call, $base, $base . '/%', '%/' . $base]);
    $rows = $s->fetchAll(PDO::FETCH_ASSOC); $similar = false;
    if (!$rows) {
        $where = []; $params = [$source];
        foreach ($qsos as $q) foreach (array_unique(array_filter([$q['date'], $q['swapped']])) as $date) {
            $where[] = '(time_on>=? AND time_on<?)';
            array_push($params, gmdate('Y-m-d', strtotime($date . ' UTC') - 86400), gmdate('Y-m-d', strtotime($date . ' UTC') + 2 * 86400));
        }
        if (!$where) return [];
        $s = $pdo->prepare($columns . ' AND (' . implode(' OR ', $where) . ') ORDER BY time_on DESC,qso_id DESC LIMIT 5000'); $s->execute($params);
        $rows = array_values(array_filter($s->fetchAll(PDO::FETCH_ASSOC), static fn(array $r): bool => card_scan_similar($base, card_scan_base_call($r['call_sign']))));
        $similar = true;
    }
    $matches = [];
    foreach ($rows as $row) {
        $kind = $similar ? 'similar' : (strcasecmp($row['call_sign'], $call) === 0 ? 'exact' : 'variant');
        $best = null;
        foreach ($qsos ?: [card_scan_qso([])] as $index => $qso) {
            [$checks, $score] = card_scan_compare($qso, $row);
            if ($best === null || $score > $best['score']) $best = ['entry' => $qsos ? $index : null, 'checks' => ['call' => $kind] + $checks, 'score' => $score];
        }
        $best['score'] += ['exact' => 40, 'variant' => 35, 'similar' => 10][$kind];
        $matches[] = ['row' => logbook_row($row), 'suggested' => card_scan_convincing($kind, $best['checks'])] + $best;
    }
    usort($matches, static fn(array $a, array $b): int => $b['score'] <=> $a['score'] ?: strcmp($b['row']['time_on'], $a['row']['time_on']) ?: $b['row']['qso_id'] <=> $a['row']['qso_id']);
    // one QSO per contact on the card, and none when two fit equally well
    $top = [];
    foreach ($matches as $m) if ($m['suggested']) $top[$m['entry']][] = $m['score'];
    $taken = [];
    foreach ($matches as &$m) {
        $scores = $top[$m['entry']] ?? [];
        $m['suggested'] = $m['suggested'] && !isset($taken[$m['entry']]) && (count($scores) < 2 || $scores[0] > $scores[1]);
        if ($m['suggested']) $taken[$m['entry']] = true;
    }
    unset($m);
    $matches = array_slice($matches, 0, CARD_SCAN_MATCHES);
    $marks = logbook_indicators($pdo, array_map(static fn(array $m): int => $m['row']['qso_id'], $matches)); $names = station_names($pdo);
    return array_map(static function (array $m) use ($marks, $names): array {
        $r = $m['row'];
        return ['qso_id' => $r['qso_id'], 'call_sign' => $r['call_sign'], 'time_on' => $r['time_on'], 'band' => $r['band'], 'mode' => logbook_mode($r), 'freq_hz' => $r['freq_hz'], 'freq_rx_hz' => $r['freq_rx_hz'],
            'gridsquare' => $r['gridsquare'], 'station_callsign' => $names[$r['station_id']] ?? '', 'received' => in_array($r['qsl_rcvd'], ['Y', 'V'], true),
            'received_date' => $r['qsl_rcvd_date'] ? substr((string) $r['qsl_rcvd_date'], 0, 10) : null, 'has_image' => (bool) ($marks[$r['qso_id']]['paper_image'] ?? false),
            'entry' => $m['entry'], 'checks' => $m['checks'], 'suggested' => $m['suggested']];
    }, $matches);
}

// ---------- one scan ----------

/** Reads the photos and looks the card up. The caller has checked that the feature is ready and holds the scan lock. */
function card_scan_run(PDO $pdo, array $jpegs, ?callable $http = null): array
{
    $settings = card_scan_settings($pdo);
    if (!card_scan_reserve($pdo, $settings['monthly_limit'])) throw new CardScanException('本月识别次数已达上限，可在用户设置 → 第三方接口中调整。', 429);
    try { [$card, $usage, $photos] = card_scan_read($settings, $jpegs, station_callsigns($pdo), $http); }
    catch (Throwable $error) { card_scan_refund($pdo); throw $error; }
    $pdo->prepare('UPDATE qsl_card_scan_usage SET prompt_tokens=prompt_tokens+?,completion_tokens=completion_tokens+? WHERE month=?')->execute([$usage['prompt_tokens'], $usage['completion_tokens'], gmdate('Y-m')]);
    // that photos left this site is recorded; what was on them is not
    business_audit($pdo, 'card_scan', 'qso', '', ['count' => count($jpegs), 'status' => $card === null ? 'empty' : 'read']);
    if ($card === null) throw new CardScanException('未识别到有效内容，请更换清晰、端正的照片重试。', 422);
    return ['card' => $card, 'photos' => $photos, 'matches' => card_scan_match($pdo, $card['call'], $card['qsos']), 'usage' => ['scans' => card_scan_usage($pdo)['scans'], 'limit' => $settings['monthly_limit']]];
}

/** One scan at a time on this server: each holds a PHP worker for as long as the model takes. Null when one is running. */
function card_scan_lock(?string $root = null)
{
    $dir = ($root ?? dirname(__DIR__, 2)) . '/backend/cache';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('Cache folder unavailable');
    $handle = fopen($dir . '/card-scan.lock', 'c');
    if (!$handle) throw new RuntimeException('Scan lock unavailable');
    if (!flock($handle, LOCK_EX | LOCK_NB)) { fclose($handle); return null; }
    return $handle;
}
