<?php
declare(strict_types=1);
require_once __DIR__ . '/notification-language.php';
require_once __DIR__ . '/request-options.php';

function oqrs_config(): array
{
    if(isset($GLOBALS['active_oqrs']))return $GLOBALS['active_oqrs'];
    if (!empty($GLOBALS['platform_tenant'])) return $GLOBALS['platform_tenant_integration']['oqrs'] ?? ['enabled'=>false,'station_ids'=>[]];
    $path = __DIR__ . '/../oqrs.config.php';
    return require is_file($path) ? $path : __DIR__ . '/../oqrs.config.example.php';
}

function oqrs_db(array $config): PDO
{
    static $connections=[];
    $db = $config['database']??(require $config['database_config']);
    $key=hash('sha256',json_encode([$db,$config['trusted']??null],JSON_THROW_ON_ERROR));
    if(isset($connections[$key]))return $connections[$key];
    if(isset($config['trusted'])&&!$config['trusted']){require_once __DIR__.'/integration-settings.php';$ips=integration_public_ips($db['host']);$db['host']=$ips[0];}
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 10, PDO::ATTR_PERSISTENT => PHP_SAPI === 'fpm-fcgi'];   // reused per PHP-FPM worker
    if (!empty($db['ssl_ca'])) {
        $options[PDO::MYSQL_ATTR_SSL_CA] = $db['ssl_ca'];
        $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
    }
    return $connections[$key]=new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'], $db['port'], $db['database']),
        $db['username'], $db['password'], $options);
}

function oqrs_stations(PDO $pdo, array $config): array
{
    $ids = array_values(array_filter(array_map('intval', $config['station_ids'] ?? []), static function ($id) { return $id > 0; }));
    if (!$ids) { return []; }
    $stmt = $pdo->prepare('SELECT station_id, station_callsign FROM station_profile WHERE oqrs = 1 AND station_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY station_id');
    $stmt->execute($ids);
    return $stmt->fetchAll();
}

// ---- Look-up flow (like Wavelog's OQRS): the visitor enters their call sign, sees their QSOs (station, band, mode —
// never the date or time), picks one or more and fills in the date and time (to the minute) of each. That is the proof:
// it must lie within 50 minutes of a QSO of that call on the same station, band and mode (read as UTC, or as UTC+8 for
// visitors who think in Beijing time); with several such QSOs any of them counts. The page asks for the exact UTC time
// and never mentions the tolerance (owner's wish).
const OQRS_MATCH_WINDOW = 3000;

function oqrs_qso_table(array $config): string
{
    $table = $config['qso_table'] ?? 'TABLE_HRD_CONTACTS_V01';
    if (!is_string($table) || !preg_match('/^[A-Za-z0-9_]+$/D', $table)) throw new RuntimeException('Invalid QSO table');
    return $table;
}

function oqrs_callsign(mixed $value): string
{
    $call = is_string($value) ? strtoupper(trim($value)) : '';
    if (!preg_match('/^[A-Z0-9][A-Z0-9\/]{1,31}$/D', $call)) throw new InvalidArgumentException('请填写有效呼号。');
    return $call;
}

/** QSOs of a call sign in the stations open for requests: [{id, station_id, station_callsign, band, mode}], newest first. */
function oqrs_lookup(PDO $remote, array $config, string $callsign): array
{
    $stations = oqrs_stations($remote, $config);
    if (!$stations) return [];
    $names = array_column($stations, 'station_callsign', 'station_id');
    $ids = array_map('intval', array_keys($names));
    $s = $remote->prepare('SELECT COL_PRIMARY_KEY id,station_id,COL_BAND band,COALESCE(NULLIF(COL_SUBMODE,\'\'),COL_MODE) mode FROM `' . oqrs_qso_table($config)
        . '` WHERE COL_CALL=? AND station_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY COL_TIME_ON DESC LIMIT 300');
    $s->execute(array_merge([$callsign], $ids));
    return array_map(static fn($r) => ['id' => (int) $r['id'], 'station_id' => (int) $r['station_id'], 'station_callsign' => (string) ($names[$r['station_id']] ?? ''),
        'band' => (string) $r['band'], 'mode' => strtoupper((string) $r['mode'])], $s->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Checks the visitor's times. $items: [['qso_id' => int, 'date' => 'YYYY-MM-DD', 'time' => 'HH:MM'], …]. Returns one
 * entry per item: ['ok' => bool, 'qso' => the logged QSO that matched (id, station_id, band, mode, time) or null].
 */
function oqrs_verify_dates(PDO $remote, array $config, string $callsign, array $items): array
{
    if (!$items || count($items) > 50) throw new InvalidArgumentException('请选择 1～50 条 QSO。');
    $allowed = array_map('intval', array_column(oqrs_stations($remote, $config), 'station_id'));
    if (!$allowed) throw new InvalidArgumentException('该电台未开放来卡申请。');
    $table = oqrs_qso_table($config);
    $in = implode(',', array_fill(0, count($allowed), '?'));
    $one = $remote->prepare('SELECT COL_PRIMARY_KEY id,station_id,COL_BAND band,COL_MODE m,COL_SUBMODE sm FROM `' . $table . "` WHERE COL_PRIMARY_KEY=? AND COL_CALL=? AND station_id IN ($in)");
    $same = $remote->prepare('SELECT COL_PRIMARY_KEY id,station_id,COL_BAND band,COL_MODE m,COL_SUBMODE sm,COL_TIME_ON t FROM `' . $table . '` WHERE COL_CALL=? AND station_id=? AND COL_BAND=? AND (COL_MODE=? OR COL_SUBMODE=?) ORDER BY COL_TIME_ON');
    $out = [];
    foreach (array_values($items) as $item) {
        $id = filter_var($item['qso_id'] ?? null, FILTER_VALIDATE_INT); $date = $item['date'] ?? ''; $time = $item['time'] ?? '';
        if ($id === false || $id < 1) throw new InvalidArgumentException('所选 QSO 无效，请重新查询。');
        $d = is_string($date) && is_string($time) ? DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date . ' ' . $time, new DateTimeZone('UTC')) : false;
        if (!$d || $d->format('Y-m-d H:i') !== $date . ' ' . $time) throw new InvalidArgumentException('请为每条 QSO 填写有效的通联日期和时间（精确到分钟）。');
        $entered = $d->getTimestamp();
        $one->execute(array_merge([$id, $callsign], $allowed)); $picked = $one->fetch(PDO::FETCH_ASSOC);
        if (!$picked) throw new InvalidArgumentException('所选 QSO 无效，请重新查询。');
        $mode = ($picked['sm'] ?? '') !== '' ? $picked['sm'] : $picked['m'];
        $same->execute([$callsign, $picked['station_id'], $picked['band'], $mode, $mode]);
        $hit = null; $best = PHP_INT_MAX;
        foreach ($same->fetchAll(PDO::FETCH_ASSOC) as $q) {
            $at = (new DateTimeImmutable($q['t'], new DateTimeZone('UTC')))->getTimestamp();
            $diff = min(abs($at - $entered), abs($at - ($entered - 8 * 3600)));   // as UTC, or as Beijing time
            if ($diff > OQRS_MATCH_WINDOW) continue;
            // the QSO the visitor picked wins when it fits; otherwise the closest one
            $rank = (int) $q['id'] === (int) $id ? -1 : $diff;
            if ($rank < $best) { $best = $rank; $hit = $q; }
        }
        $out[] = ['ok' => $hit !== null, 'qso' => $hit === null ? null : ['id' => (int) $hit['id'], 'station_id' => (int) $hit['station_id'], 'band' => strtolower((string) $hit['band']),
            'mode' => strtoupper((string) (($hit['sm'] ?? '') !== '' ? $hit['sm'] : $hit['m'])), 'time' => (string) $hit['t']]];
    }
    return $out;
}

/** Counts this attempt; over the limit it answers 429 (JSON) — or, with $answer false, returns false for the caller to say so. */
function oqrs_rate_limit(PDO $pdo, string $client, string $method, bool $answer = true): bool
{
    $now = time();
    $key = hash('sha256', $method . ':' . $client);
    // One round trip (the database may be far away): the new count comes back as LAST_INSERT_ID() in the reply to the
    // insert itself (a first attempt inserts and reports 0, i.e. 1). Old rows are swept now and then, not every time.
    $stmt = $pdo->prepare('INSERT INTO qsl_oqrs_rate_limits (client_hash, window_start, attempts) VALUES (?, ?, 1)
        ON DUPLICATE KEY UPDATE attempts = LAST_INSERT_ID(IF(window_start < ?, 1, attempts + 1)), window_start = IF(window_start < ?, VALUES(window_start), window_start)');
    $stmt->execute([$key, $now, $now - 900, $now - 900]);
    $attempts = max(1, (int) $pdo->lastInsertId());
    $over = $attempts > ($method === 'POST' ? 5 : 60);
    if ($over && !$answer) return false;
    if ($over) {
        header('Retry-After: 900');
        json_response(['error' => '请求过于频繁，请 15 分钟后再试。'], 429);
    }
    if (random_int(1, 50) === 1) $pdo->prepare('DELETE FROM qsl_oqrs_rate_limits WHERE window_start < ?')->execute([$now - 86400]);
    return true;
}

function oqrs_input(array $data): array
{
    $limits = ['callsign' => 32, 'date' => 10, 'time' => 5, 'band' => 10, 'mode' => 12,
        'email' => 254, 'address' => 2000, 'message' => 2000, 'qslroute' => 1];
    $out = [];
    foreach ($limits as $key => $limit) {
        $value = $data[$key] ?? '';
        if (!is_string($value) || strlen($value) > $limit) { throw new InvalidArgumentException('字段格式不正确或过长：' . $key); }
        $out[$key] = trim($value);
    }
    $out['callsign'] = strtoupper($out['callsign']);
    if(isset($data['frequency'])){
        if(!is_string($data['frequency']))throw new InvalidArgumentException('频率格式不正确。');
        $out['frequency']=trim($data['frequency']);$out['band']=oqrs_frequency_band($out['frequency']);
    }
    $language = $data['language'] ?? null;
    if ($language !== null && !in_array($language, ['zh','en','ja','fr','ru'], true)) throw new InvalidArgumentException('不支持的语言。');
    $out['notification_language'] = $language ?? notification_language($out['callsign']);
    $out['mode'] = strtoupper($out['mode']);
    $out['band'] = strtolower($out['band']);
    if ($out['band'] === 'sat') { $out['band'] = 'SAT'; }
    if (!preg_match('/^[A-Z0-9][A-Z0-9\/]{1,31}$/D', $out['callsign'])) { throw new InvalidArgumentException('请填写有效呼号。'); }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $out['date'], new DateTimeZone('UTC'));
    if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',$out['date']) || !$date || $date->format('Y-m-d') !== $out['date'] || $out['date'] < '1900-01-01' || $out['date'] > gmdate('Y-m-d',time()+86400)) {
        throw new InvalidArgumentException('请填写有效的 UTC 通联日期。');
    }
    if (!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $out['time'])) { throw new InvalidArgumentException('请填写有效的 UTC 时间。'); }
    if (!in_array($out['band'],oqrs_band_options(),true) || !preg_match('/^[A-Z0-9][A-Z0-9+_-]{0,11}$/D', $out['mode'])) {
        throw new InvalidArgumentException('请填写有效波段和模式。');
    }
    if ($out['email'] !== '' && !filter_var($out['email'], FILTER_VALIDATE_EMAIL)) { throw new InvalidArgumentException('邮箱格式不正确。'); }
    if (!in_array($out['qslroute'], ['D', 'B','E'], true)) { throw new InvalidArgumentException('请选择有效寄送方式。'); }
    if ($out['qslroute'] === 'D' && $out['address'] === '') { throw new InvalidArgumentException('直邮申请需填写收件地址。'); }
    // eQSL requests: how the paper card comes back once the eQSL is approved (same address rules as paper requests).
    if ($out['qslroute'] === 'E') {
        $reply = $data['reply_route'] ?? 'B';
        if (!in_array($reply, ['D', 'B'], true)) { throw new InvalidArgumentException('请选择有效的纸卡回寄方式。'); }
        if ($reply === 'D' && $out['address'] === '') { throw new InvalidArgumentException('直邮回卡需填写收件地址。'); }
        $out['reply_route'] = $reply;
    }
    $station = $data['station_id'] ?? null;
    if (filter_var($station, FILTER_VALIDATE_INT) === false || (int) $station <= 0) { throw new InvalidArgumentException('请选择电台。'); }
    $out['station_id'] = (int) $station;
    return $out;
}

// ---- EYEBALL cards (a physical card exchanged without any QSO): always direct mail. Not a Wavelog request (Wavelog's requests need a
// QSO), so it is kept here as a request to review on the shipments page (origin 'eyeball', no QSO, never synced to
// Wavelog). The visitor must already have mailed their own card: ordinary letter (no tracking number), registered
// letter (tracking number) or courier (tracking number and company). Kept as the first line of the request notes.
const OQRS_EYEBALL_METHODS = ['letter' => '平信', 'registered' => '挂号信', 'express' => '快递'];

/** Courier companies a visitor may pick (the site's carrier list without the ordinary letter; China Post by its plain name). */
function oqrs_eyeball_couriers(): array
{
    require_once __DIR__ . '/tracking.php';
    $out = [];
    foreach (array_keys(tracking_carriers()) as $code) {
        if ($code === 'cn_letter') continue;
        $names = [];
        foreach (['zh', 'en', 'ja', 'fr', 'ru'] as $language) $names[$language] = tracking_carrier_name($code, $language);
        if ($code === 'chinapost') $names = ['zh' => '中国邮政', 'en' => 'China Post', 'ja' => '中国郵政', 'fr' => 'China Post', 'ru' => 'Почта Китая'];
        $out[] = ['code' => $code, 'names' => $names];
    }
    return $out;
}

/** $requiresCard: the station mails its card only after the visitor's arrives, so how it was mailed is required. */
function oqrs_eyeball_input(array $data, bool $requiresCard = true): array
{
    $call = oqrs_callsign($data['callsign'] ?? '');
    $out = ['callsign' => $call];
    foreach (['address' => 2000, 'email' => 254, 'message' => 2000] as $key => $limit) {
        $value = $data[$key] ?? '';
        if (!is_string($value) || mb_strlen($value) > $limit || str_contains($value, "\0")) throw new InvalidArgumentException('字段格式不正确或过长：' . $key);
        $out[$key] = trim($value);
    }
    if ($out['address'] === '') throw new InvalidArgumentException('Eyeball 卡仅限直邮，请填写收件地址。');
    if ($out['email'] !== '' && !filter_var($out['email'], FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('邮箱格式不正确。');
    $language = $data['language'] ?? null;
    if ($language !== null && !in_array($language, ['zh','en','ja','fr','ru'], true)) throw new InvalidArgumentException('不支持的语言。');
    $out['language'] = $language ?? notification_language($call);
    $station = $data['station_id'] ?? null;
    if (filter_var($station, FILTER_VALIDATE_INT) === false || (int) $station <= 0) throw new InvalidArgumentException('请选择电台。');
    $out['station_id'] = (int) $station;
    // how the visitor's own card was mailed: required when the station mails only after it arrives; otherwise optional
    $method = $data['mail_method'] ?? '';
    if (!$requiresCard && $method === '') { $out['mailed'] = 'Eyeball：对方尚未寄卡'; $out['sent'] = ['method' => '']; return $out; }
    if (!is_string($method) || !isset(OQRS_EYEBALL_METHODS[$method])) throw new InvalidArgumentException('请选择你寄出卡片的方式。');
    $tracking = $data['tracking_no'] ?? '';
    $tracking = is_string($tracking) ? strtoupper(preg_replace('/\s+/', '', $tracking)) : '';
    if ($method !== 'letter' && !preg_match('/^[A-Z0-9-]{4,40}$/D', $tracking)) throw new InvalidArgumentException('挂号信和快递需填写有效的单号。');
    $courier = '';
    if ($method === 'express') {
        $code = $data['courier'] ?? '';
        $known = array_column(oqrs_eyeball_couriers(), null, 'code');
        if (!is_string($code) || !isset($known[$code])) throw new InvalidArgumentException('请选择快递公司。');
        $courier = $known[$code]['names']['zh'];
        if ($code === 'other') {
            $name = $data['courier_name'] ?? '';
            if (!is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > 40 || preg_match('/[\x00-\x1F]/', $name)) throw new InvalidArgumentException('请填写快递公司名称。');
            $courier = trim($name);
        }
    }
    $out['mailed'] = 'Eyeball：对方已寄出卡片（' . OQRS_EYEBALL_METHODS[$method]
        . ($method === 'express' ? '：' . $courier : '') . ($method !== 'letter' ? '，单号 ' . $tracking : '，无单号') . '）';
    // the same, structured (for the owner's new-request mail in other languages)
    $out['sent'] = ['method' => $method, 'tracking' => $method === 'letter' ? '' : $tracking, 'courier' => $method === 'express' ? (string) $data['courier'] : '', 'courier_name' => $method === 'express' ? $courier : ''];
    return $out;
}

/** Stores an EYEBALL request; an open one from the same call sign for the same station is kept (no duplicate). */
function oqrs_eyeball_submit(PDO $local, PDO $remote, array $config, array $input, ?bool &$created = null): int
{
    $created = false;
    require_once __DIR__ . '/wavelog.php'; require_once __DIR__ . '/wavelog-receipt.php';
    $allowed = array_map('intval', array_column(oqrs_stations($remote, $config), 'station_id'));
    if (!in_array($input['station_id'], $allowed, true)) throw new InvalidArgumentException('该电台未开放来卡申请。');
    $source = wavelog_source(); $remoteSource = receipt_source($config);
    $local->beginTransaction();
    try {
        $s = $local->prepare("SELECT id FROM qsl_reply_plans WHERE source=? AND origin='eyeball' AND call_sign=? AND station_id=? AND (replied IS NULL OR replied=0) AND approval<>'declined' LIMIT 1 FOR UPDATE");
        $s->execute([$source, $input['callsign'], $input['station_id']]);
        $id = (int) $s->fetchColumn();
        if (!$id) {
            $notes = mb_substr($input['mailed'] . ($input['message'] !== '' ? "\n" . $input['message'] : ''), 0, 2000);
            $local->prepare("INSERT INTO qsl_reply_plans(source,remote_source,qso_id,call_sign,qso_time,station_id,origin,approval,band,mode,qsl_route,received,replied,scheduled,address,email,notes,address_source,notice_language,notice_body,sync_status) VALUES(?,?,NULL,?,UTC_TIMESTAMP(),?,'eyeball','pending','','','D',0,0,0,?,?,?,'request',?,'','none')")
                ->execute([$source, $remoteSource, $input['callsign'], $input['station_id'], $input['address'], $input['email'], $notes, $input['language']]);
            $id = (int) $local->lastInsertId(); $created = true;
        }
        $local->commit();
        return $id;
    } catch (Throwable $error) { if ($local->inTransaction()) $local->rollBack(); throw $error; }
}

/** $created: true when this call stored a new request (false for a repeat of an existing one). */
function oqrs_submit(PDO $pdo, array $config, array $data, ?bool &$created = null): int
{
    $created = false;
    if($data['qslroute']==='E')throw new InvalidArgumentException('eQSL卡申请只保存在本站，不写入 OQRS。');
    $allowed = array_map('intval', array_column(oqrs_stations($pdo, $config), 'station_id'));
    if (!in_array($data['station_id'], $allowed, true)) { throw new InvalidArgumentException('该电台未开放来卡申请。'); }
    // Match Wavelog's duplicate key; serialize this bridge's concurrent submissions.
    $key = [$data['date'], $data['band'], $data['mode'], $data['callsign'], $data['station_id']];
    $lock = 'qsl-oqrs-' . substr(hash('sha256', json_encode($key)), 0, 48);
    $stmt = $pdo->prepare('SELECT GET_LOCK(?, 5)');
    $stmt->execute([$lock]);
    if ((int) $stmt->fetchColumn() !== 1) { throw new RuntimeException('OQRS request lock unavailable'); }
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT id FROM oqrs WHERE `date`=? AND band=? AND mode=? AND requestcallsign=? AND station_id=? AND qslroute IN ('D','B') LIMIT 1");
        $stmt->execute($key);
        $existing=$stmt->fetchColumn();
        if (!$existing) {
            $note = '[QSL-NOTIFY-LANG:' . ($data['notification_language'] ?? notification_language($data['callsign'])) . "]\n"
                . ($data['address'] !== '' ? "Postal address:\n" . $data['address'] . "\n\n" : '') . $data['message'];
            if(isset($data['frequency']))$note.="\nFrequency: ".$data['frequency']." MHz; band: ".$data['band']."; input zone: ".($data['input_timezone']??'UTC')."; stored time: UTC";
            elseif(isset($data['input_timezone']))$note.="\nBand: ".$data['band']."; input zone: ".$data['input_timezone']."; stored time: UTC";
            $stmt = $pdo->prepare('INSERT INTO oqrs (`date`, `time`, band, mode, requestcallsign, station_id, note, email, qslroute, status, qsoid)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, NULL)');
            $stmt->execute([$data['date'], $data['time'], $data['band'], $data['mode'], $data['callsign'], $data['station_id'],
                htmlspecialchars($note, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $data['email'], $data['qslroute']]);
            $existing=$pdo->lastInsertId(); $created = true;
        }
        $pdo->commit();
        return (int)$existing;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    } finally { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]); }
}
