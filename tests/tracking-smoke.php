<?php
declare(strict_types=1);
// Shipment tracking: carrier detection rules, manual save/events/audit, public shape, write-only sealed settings,
// 17TRACK and Kuaidi100 lookups through a fake HTTP client, polling selection, notice variables. Isolated DB only.
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function app_config(): array { return ['app' => ['admin_token' => 'fixture', 'site_name' => 'T'], 'wavelog' => [], 'db' => ['database' => 'x']]; }
require __DIR__ . '/runtime-key-fixture.php';
require __DIR__ . '/../backend/lib/schema.php';
require __DIR__ . '/../backend/lib/tracking.php';
require __DIR__ . '/../backend/lib/notifications.php';
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$name = 'qsl_tracking_' . bin2hex(random_bytes(5));
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
try {
    // ---- detection rules (owner's rules first, then only unambiguous formats; no match = no guess)
    $cases = ['70001234567890' => 'cn_letter', '7120 9876 5432' => 'cn_letter', 'RR123456789CN' => 'chinapost', 'rb987654321cn' => 'chinapost',
        'LX123456789CN' => 'chinapost', 'EA123456789CN' => 'ems', 'RR123456789HK' => 'hkpost', 'CP123456789HK' => 'hkpost', 'SF1234567890123' => 'sf',
        'JD0012345678901' => 'jd', 'JDX001234567890' => 'jd', 'YT1234567890123' => 'yto', '1Z999AA10123456784' => 'ups',
        '7100123456' => null, 'R123456789CN' => null, 'RR123456789US' => null, '123456789012' => null, '' => null];
    foreach ($cases as $number => $expected) check(tracking_detect((string) $number) === $expected, "detect $number => " . var_export(tracking_detect((string) $number), true));
    // ---- input
    check(tracking_input([]) === ['carrier' => 'cn_letter', 'tracking_no' => '', 'custom_url' => '', 'status' => 'in_transit', 'note' => ''], 'Default: ordinary letter, number optional');
    check(tracking_input(['tracking_no' => 'sf 1234 5678 901'])['carrier'] === 'sf', 'Carrier detected when not chosen');
    check(tracking_input(['carrier' => 'ems', 'tracking_no' => 'SF1234567890'])['carrier'] === 'ems', 'Explicit carrier kept');
    foreach ([['tracking_no' => 'AB<1>'], ['carrier' => 'pigeon'], ['carrier' => 'other', 'tracking_no' => 'X1', 'custom_url' => 'http://x.test/{no}'], ['status' => 'lost'], ['note' => str_repeat('x', 301)]] as $bad) {
        try { tracking_input($bad); throw new LogicException('accepted ' . json_encode($bad)); } catch (InvalidArgumentException $e) {}
    }
    check(tracking_url('cn_letter', '7000123') === '' && tracking_url('chinapost', 'RR123456789CN') === 'https://t.17track.net/#nums=RR123456789CN', 'Links: none for letters, 17TRACK for post');
    check(tracking_url('other', 'A B', 'https://track.example/?n={no}') === 'https://track.example/?n=A%20B' && tracking_url('ups', '') === '', 'Custom link encodes the number');
    check(tracking_carrier_lookup('平信') === 'cn_letter' && tracking_carrier_lookup('顺丰速运') === 'sf' && tracking_carrier_lookup('Hongkong Post') === 'hkpost' && tracking_carrier_lookup('pigeon') === null, 'CSV carrier names');

    $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
    $pdo = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$name;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    ensure_qsl_schema($pdo, dirname(__DIR__));
    $card = function (string $call) use ($pdo): int { $pdo->prepare("INSERT INTO qsl_cards (record_no,call_sign,sent_date,address,return_address,incoming_card_received,visitor_message,status,public_token) VALUES (?,?,'2026-11-01','x','',0,'','sent',?)")->execute(['QSL-' . bin2hex(random_bytes(4)), $call, bin2hex(random_bytes(16))]); return (int) $pdo->lastInsertId(); };
    $a = $card('JA1AAA'); $b = $card('BV2BBB'); $c = $card('K1CCC');

    // ---- manual save, events, audit
    tracking_save($pdo, $a, []);
    $t = tracking_get($pdo, $a);
    check($t['carrier'] === 'cn_letter' && $t['tracking_no'] === '' && $t['url'] === '' && count($t['events']) === 1 && str_contains($t['events'][0]['description'], '运输中'), 'Default ordinary letter saved: ' . json_encode($t, JSON_UNESCAPED_UNICODE));
    $audits = fn() => (int) $pdo->query("SELECT COUNT(*) FROM qsl_business_audit WHERE action='tracking_update'")->fetchColumn();
    $n = $audits(); tracking_save($pdo, $a, ['carrier' => 'cn_letter']); check($audits() === $n && count(tracking_get($pdo, $a)['events']) === 1, 'Unchanged save adds no event or audit');
    tracking_save($pdo, $a, ['tracking_no' => 'RR123456789CN', 'status' => 'delivered', 'note' => '对方已收到']);
    $t = tracking_get($pdo, $a);
    check($t['carrier'] === 'chinapost' && $t['status'] === 'delivered' && $t['url'] !== '' && count($t['events']) === 2 && str_contains($t['events'][0]['description'], '对方已收到') && $audits() === $n + 1, 'Number change detected carrier, status event with note, audit');
    check(!str_contains((string) $pdo->query("SELECT details FROM qsl_business_audit WHERE action='tracking_update' ORDER BY id DESC LIMIT 1")->fetchColumn(), 'RR123'), 'Audit stores field names, not the number');
    check(tracking_public($pdo, $a) === null, 'Visitor tracking off and never looked up by hand: nothing shown');
    $pdo->exec("UPDATE qsl_card_tracking SET manual_checked_at=UTC_TIMESTAMP(),last_checked_at=UTC_TIMESTAMP() WHERE card_id=$a");
    $public = tracking_public($pdo, $a);
    check(array_keys($public) === ['carrier', 'carrier_name', 'carrier_name_en', 'carrier_names', 'tracking_no', 'url', 'status', 'live', 'updated_at', 'events'] && $public['carrier_name_en'] === 'China Post (registered / small packet)' && $public['live'] === false && $public['events'] === [], 'Public shape: snapshot, no errors, no owner notes: ' . json_encode($public, JSON_UNESCAPED_UNICODE));
    check(array_keys($public['carrier_names']) === ['zh', 'en', 'ja', 'fr', 'ru'] && $public['carrier_names']['ja'] === '中国郵政（書留・小形包装物）' && $public['carrier_names']['ru'] === 'Почта Китая (заказное / мелкий пакет)', 'Carrier names for all five languages');
    check(tracking_carrier_name('dhl', 'fr') === 'DHL' && tracking_carrier_name('sf', 'ja') === 'SF Express' && tracking_carrier_name('nope', 'fr') === 'Autre', 'Brand names kept; unknown code -> other');
    check(tracking_public($pdo, $b) === null, 'No tracking row -> nothing public');

    // ---- notice variables
    $zh = notification_tracking_values(tracking_get($pdo, $a, false), 'zh'); $en = notification_tracking_values(tracking_get($pdo, $a, false), 'en');
    check(str_contains($zh['{tracking}'], '中国邮政') && str_contains($zh['{tracking}'], 'RR123456789CN') && str_contains($zh['{tracking}'], 'https://') && str_starts_with($en['{tracking}'], 'Shipped by China Post'), 'Localised {tracking} line');
    $letter = ['carrier' => 'cn_letter', 'carrier_name' => '中国邮政平信', 'carrier_name_en' => 'China Post ordinary letter', 'tracking_no' => '7000123456789', 'url' => ''];
    check(notification_tracking_values($letter, 'zh')['{tracking}'] === '物流：中国邮政平信，条码 7000123456789' && notification_tracking_values($letter, 'en')['{tracking}'] === 'Shipped by China Post ordinary letter, barcode 7000123456789' && !str_contains(notification_tracking_values($letter, 'ru')['{tracking}'], 'трек'), 'Letter barcode wording, no link');
    check(notification_tracking_values($letter, 'ja')['{tracking}'] === '配送：中国郵政 普通郵便、バーコード 7000123456789' && notification_tracking_values($letter, 'fr')['{carrier}'] === 'China Post, lettre ordinaire' && notification_tracking_values($letter, 'ru')['{tracking}'] === 'Отправлено: Почта Китая, простое письмо, штрихкод 7000123456789', 'Carrier name in ja/fr/ru mails');
    tracking_save($pdo, $b, ['carrier' => 'cn_letter']);
    check(notification_tracking_values(tracking_get($pdo, $b, false), 'ja')['{tracking}'] === '' && notification_tracking_values(null, 'zh') === ['{carrier}' => '', '{tracking_no}' => '', '{tracking_url}' => '', '{tracking}' => ''], 'Letter without barcode / no record: {tracking} empty');
    $settings = notification_validate_settings(array_merge(notification_defaults(), ['enabled' => true, 'body_zh' => "{callsign}\n{tracking}\n{tracking_no} {tracking_url} {carrier}"]));
    $rendered = notification_render($settings, 'JA1AAA', 'QSL-1', 'zh', '2026-11-01', tracking_get($pdo, $a, false));
    check(str_contains($rendered['body'], 'RR123456789CN') && !str_contains($rendered['body'], '{tracking'), 'Template renders tracking variables');
    $lineTpl = notification_validate_settings(array_merge(notification_defaults(), ['enabled' => true, 'body_zh' => "第一段\n{tracking}\n\n结尾", 'body_en' => "First\n{tracking}\n\nEnd"]));
    $none = notification_render($lineTpl, 'JA1AAA', 'QSL-1', 'zh', null, tracking_get($pdo, $b, false));
    check(str_starts_with($none['body'], "第一段\n\n结尾"), 'Empty {tracking} line removed without leaving a blank line: ' . json_encode($none['body'], JSON_UNESCAPED_UNICODE));
    $with = notification_render($lineTpl, 'JA1AAA', 'QSL-1', 'zh', null, tracking_get($pdo, $a, false));
    check(str_starts_with($with['body'], "第一段\n物流：中国邮政（挂号/小包），单号 RR123456789CN（查询："), 'Tracking line in place');
    $bi = notification_render(array_merge($lineTpl, ['bilingual' => true]), 'JA1AAA', 'QSL-1', 'zh', null, tracking_get($pdo, $a, false));
    check(str_contains($bi['body'], '物流：中国邮政') && str_contains($bi['body'], 'Shipped by China Post (registered / small packet), tracking number RR123456789CN'), 'Bilingual mail: each part in its own language');

    // ---- settings: off by default, write-only, sealed
    check(tracking_settings_public($pdo) === ['provider' => 'none', 'interval_hours' => 12, 'key_17track' => false, 'key_kuaidi100' => false, 'key_51tracking' => false, 'updated_at' => null, 'public_tracking' => false, 'auto_query' => false], 'No service, manual lookups, visitor tracking off by default');
    try { tracking_settings_save($pdo, ['provider' => '17track']); throw new LogicException('enabled without key'); } catch (InvalidArgumentException $e) {}
    $saved = tracking_settings_save($pdo, ['provider' => '17track', 'interval_hours' => 6, '17track_key' => 'SECRET-17-KEY']);
    check($saved['provider'] === '17track' && $saved['key_17track'] && !isset($saved['secret']) && !str_contains(json_encode($saved), 'SECRET'), 'Key never returned');
    check(!str_contains((string) $pdo->query('SELECT secret FROM qsl_tracking_settings')->fetchColumn(), 'SECRET-17-KEY'), 'Key sealed in the database');
    tracking_settings_save($pdo, ['provider' => '17track', 'interval_hours' => 6]);
    check(tracking_settings($pdo)['secret']['17track_key'] === 'SECRET-17-KEY', 'Omitted key is kept');
    // query mode: manual unless chosen; kept when omitted; only booleans
    check(tracking_settings($pdo)['auto_query'] === false, 'A service alone means manual lookups');
    check(tracking_settings_save($pdo, ['provider' => '17track', 'interval_hours' => 6, 'auto_query' => true])['auto_query'] === true && tracking_settings_save($pdo, ['provider' => '17track', 'interval_hours' => 6])['auto_query'] === true, 'Automatic mode saved and kept');
    try { tracking_settings_save($pdo, ['provider' => '17track', 'auto_query' => 'yes']); throw new LogicException('bad mode accepted'); } catch (InvalidArgumentException $e) {}
    tracking_settings_save($pdo, ['provider' => '17track', 'interval_hours' => 6, 'auto_query' => false]);

    // ---- 17TRACK lookup via fake HTTP
    tracking_save($pdo, $c, ['carrier' => 'sf', 'tracking_no' => 'SF1234567890123']);
    $calls = [];
    $fake17 = function (string $url, array $headers, string $body) use (&$calls) {
        $calls[] = [basename($url), $headers, json_decode($body, true)];
        if (str_ends_with($url, 'register')) return [200, ['code' => 0, 'data' => ['accepted' => [['number' => 'SF1234567890123']], 'rejected' => []]]];
        return [200, ['code' => 0, 'data' => ['accepted' => [['number' => 'SF1234567890123', 'track_info' => ['latest_status' => ['status' => 'InTransit', 'sub_status' => 'InTransit_Other'],
            'tracking' => ['providers' => [['events' => [['time_utc' => '2026-11-02T03:00:00Z', 'description' => '快件已揽收', 'location' => '深圳'], ['time_utc' => '2026-11-03T05:00:00Z', 'description' => '运输中', 'location' => '上海']]]]]]]]]]];
    };
    $t = tracking_refresh($pdo, $c, $fake17);
    check(array_column($calls, 0) === ['register', 'gettrackinfo'] && in_array('17token: SECRET-17-KEY', $calls[0][1], true) && $calls[1][2] === [['number' => 'SF1234567890123']], 'Registered once, then queried with the key header');
    check($t['status'] === 'in_transit' && $t['status_source'] === 'manual' && count($t['events']) === 3 && $t['last_event'] === '运输中 · 上海' && $t['check_error'] === '', 'Events stored, latest event kept: ' . json_encode($t, JSON_UNESCAPED_UNICODE));
    $calls = []; tracking_refresh($pdo, $c, $fake17);
    check(array_column($calls, 0) === ['gettrackinfo'] && count(tracking_get($pdo, $c)['events']) === 3, 'No second registration; events deduplicated');
    $deliveredEvents = [['time_utc' => '2026-11-04T01:00:00Z', 'description' => '已签收', 'location' => '上海']];
    $deliveredInfo = ['latest_status' => ['status' => 'Delivered'], 'tracking' => ['providers' => [['events' => $deliveredEvents]]]];
    $delivered = fn() => [200, ['data' => ['accepted' => [['track_info' => $deliveredInfo]]]]];
    $t = tracking_refresh($pdo, $c, $delivered);
    check($t['status'] === 'delivered' && $t['status_source'] === '17track', 'Delivered from 17TRACK');
    $t = tracking_refresh($pdo, $c, fn() => [401, []]);
    check($t['status'] === 'delivered' && str_contains($t['check_error'], 'API 密钥'), 'Auth failure kept as error, status unchanged');
    $t = tracking_refresh($pdo, $c, fn() => throw new RuntimeException('查询服务暂时无法连接'));
    check(str_contains($t['check_error'], '无法连接'), 'Network failure recorded');
    // ---- visitors: off = the owner's last manual lookup as a dated snapshot (never queried for them); on = live, hourly
    $g = $card('JA7GGG'); tracking_save($pdo, $g, ['carrier' => 'sf', 'tracking_no' => 'SF1234567890123', 'note' => '内部备注']);
    $calls = []; tracking_refresh($pdo, $g, $fake17);
    check(tracking_public($pdo, $g, true, $fake17) === null, 'Automatic lookups alone are not shown to visitors');
    $calls = []; tracking_refresh($pdo, $g, $fake17, true);
    $snap = tracking_public($pdo, $g, true, $fake17);
    check(count($calls) === 1 && $snap['live'] === false && $snap['updated_at'] !== null && count($snap['events']) === 2 && !str_contains(json_encode($snap, JSON_UNESCAPED_UNICODE), '内部备注'), 'Off: snapshot of the manual lookup, carrier events only, no visitor-triggered query');
    tracking_settings_save($pdo, ['provider' => '17track', 'interval_hours' => 6, 'public_tracking' => true]);
    check(tracking_settings_public($pdo)['public_tracking'] === true && tracking_settings($pdo)['secret']['17track_key'] === 'SECRET-17-KEY', 'Switch saved, key kept');
    $calls = []; check(tracking_public($pdo, $g, true, $fake17)['live'] === true && $calls === [], 'On: checked within the hour → no new lookup');
    $pdo->exec("UPDATE qsl_card_tracking SET last_checked_at=UTC_TIMESTAMP() - INTERVAL 2 HOUR WHERE card_id=$g");
    $calls = []; tracking_public($pdo, $g, false, $fake17); check($calls === [], 'Only opening the page (GET) may query');
    $live = tracking_public($pdo, $g, true, $fake17); check(array_column($calls, 0) === ['gettrackinfo'] && strtotime($live['updated_at'] . ' UTC') > time() - 60, 'On: stale data queried live once');
    $calls = []; tracking_public($pdo, $g, true, $fake17); check($calls === [], 'Then not again within the hour');
    tracking_save($pdo, $g, ['carrier' => 'sf', 'tracking_no' => 'SF9999999999999']);
    $changed = tracking_get($pdo, $g);
    check($changed['manual_checked_at'] === null && $changed['last_checked_at'] === null && !array_filter($changed['events'], fn($e) => $e['source'] !== 'manual'), 'New number: old carrier events and the manual snapshot are cleared');
    tracking_settings_save($pdo, ['provider' => '17track', 'interval_hours' => 6, 'public_tracking' => false]);
    check(tracking_public($pdo, $g) === null, 'Off again, new number not looked up: nothing shown');
    $pdo->exec("DELETE FROM qsl_cards WHERE id=$g");   // keep the polling checks below to their own records
    try { tracking_refresh($pdo, $b, $fake17); throw new LogicException('letter queried'); } catch (InvalidArgumentException $e) { check(str_contains($e->getMessage(), '平信'), 'Ordinary letters are never sent to a provider'); }

    // ---- Kuaidi100 lookup: signed form, state mapping
    tracking_settings_save($pdo, ['provider' => 'kuaidi100', 'interval_hours' => 6, 'kuaidi100_customer' => 'CUST', 'kuaidi100_key' => 'K100KEY']);
    $d = $card('JA9DDD'); tracking_save($pdo, $d, ['tracking_no' => 'RB123456789CN']);
    $form = null;
    $t = tracking_refresh($pdo, $d, function ($url, $headers, $body) use (&$form) { parse_str($body, $form); return [200, ['message' => 'ok', 'state' => '6', 'data' => [['ftime' => '2026-11-05 10:00:00', 'context' => '退回妥投', 'areaName' => '北京']]]]; });
    $param = json_decode($form['param'], true);
    check($form['customer'] === 'CUST' && $form['sign'] === strtoupper(md5($form['param'] . 'K100KEY' . 'CUST')) && $param['com'] === 'youzhengguoji' && $param['num'] === 'RB123456789CN', 'Kuaidi100 signed request, international China Post code');
    $k100 = array_values(array_filter($t['events'], fn($e) => $e['source'] === 'kuaidi100'));
    check($t['status'] === 'returned' && $t['status_source'] === 'kuaidi100' && count($k100) === 1 && $k100[0]['occurred_at'] === '2026-11-05 02:00:00' && $k100[0]['location'] === '北京', 'Returned state; Beijing time converted to UTC: ' . json_encode($t['events'], JSON_UNESCAPED_UNICODE));
    $t = tracking_refresh($pdo, $d, fn() => [200, ['message' => '查询无结果', 'returnCode' => '500']]);
    check(str_contains($t['check_error'], '查询无结果') && $t['status'] === 'returned', 'Kuaidi100 error message kept');

    // ---- 51Tracking (v4 layout): add ("already exists" is fine), read results; detection for unmapped carriers
    try { tracking_settings_save($pdo, ['provider' => '51tracking', 'interval_hours' => 6]); throw new LogicException('51 without key'); } catch (InvalidArgumentException $e) {}
    $s51 = tracking_settings_save($pdo, ['provider' => '51tracking', 'interval_hours' => 6, '51tracking_key' => 'KEY-51']);
    check($s51['key_51tracking'] && $s51['key_17track'] && $s51['key_kuaidi100'] && tracking_settings($pdo)['secret']['17track_key'] === 'SECRET-17-KEY', 'Each service keeps its own key');
    $h = $card('BA1HHH'); tracking_save($pdo, $h, ['carrier' => 'sf', 'tracking_no' => 'SF5555555555555']);
    $c51 = [];
    $fake51 = function (string $url, array $headers, string $body, string $method = 'POST') use (&$c51) {
        $c51[] = [$method, preg_replace('/^https:\/\/api\.51Tracking\.com\/v4\//', '', $url), $headers, $body];
        if (str_contains($url, 'couriers/detect')) return [200, ['meta' => ['code' => 200], 'data' => [['courier_code' => 'china-post']]]];
        if (str_contains($url, 'trackings/create')) return [200, ['meta' => ['code' => 4101, 'message' => 'Tracking No. already exists.'], 'data' => []]];
        return [200, ['meta' => ['code' => 200], 'data' => [['tracking_number' => 'SF5555555555555', 'delivery_status' => 'transit', 'origin_info' => ['trackinfo' => [
            ['checkpoint_date' => '2026-11-02 11:00:00', 'tracking_detail' => '快件已揽收', 'location' => '深圳'], ['checkpoint_date' => '2026-11-03T08:00:00+08:00', 'tracking_detail' => '运输中', 'location' => '上海']]]]]]];
    };
    $t = tracking_refresh($pdo, $h, $fake51);
    check(array_map(fn($c) => $c[0] . ' ' . strtok($c[1], '?'), $c51) === ['POST trackings/create', 'GET trackings/get'] && in_array('Tracking-Api-Key: KEY-51', $c51[0][2], true) && json_decode($c51[0][3], true) === ['tracking_number' => 'SF5555555555555', 'courier_code' => 'sf-express'] && str_contains($c51[1][1], 'tracking_numbers=SF5555555555555'), '51Tracking: add with courier code and key header, then read: ' . json_encode($c51));
    $e51 = array_values(array_filter($t['events'], fn($e) => $e['source'] === '51tracking'));
    check($t['status'] === 'in_transit' && $t['check_error'] === '' && count($e51) === 2 && $t['status_source'] === 'manual' && in_array('2026-11-02 03:00:00', array_column($e51, 'occurred_at'), true) && in_array('2026-11-03 00:00:00', array_column($e51, 'occurred_at'), true) && $t['last_event'] === '运输中 · 上海', '51Tracking events (China time → UTC, offsets kept): ' . json_encode($t, JSON_UNESCAPED_UNICODE));
    $i = $card('BA1III'); tracking_save($pdo, $i, ['carrier' => 'other', 'tracking_no' => 'XX123456']);
    $c51 = []; tracking_refresh($pdo, $i, $fake51);
    check($c51[0][1] === 'couriers/detect' && json_decode($c51[1][3], true)['courier_code'] === 'china-post', 'Unmapped carrier: courier detected first');
    $t = tracking_refresh($pdo, $h, fn() => [401, ['meta' => ['code' => 401]]]);
    check(str_contains($t['check_error'], '51Tracking 拒绝访问'), '51Tracking key refused');
    $t = tracking_refresh($pdo, $h, fn($u) => str_contains($u, 'create') ? [200, ['meta' => ['code' => 4130, 'message' => 'Courier code invalid']]] : [200, []]);
    check(str_contains($t['check_error'], 'Courier code invalid'), '51Tracking error message kept');
    $pdo->exec("DELETE FROM qsl_cards WHERE id IN ($h,$i)");
    // the service column used to be an ENUM of three: changed to text once, value kept
    $pdo->exec("UPDATE qsl_tracking_settings SET provider='17track'");
    $pdo->exec("ALTER TABLE qsl_tracking_settings MODIFY provider ENUM('none','17track','kuaidi100') NOT NULL DEFAULT 'none'");
    $pdo->exec("ALTER TABLE qsl_tracking_events MODIFY source ENUM('manual','17track','kuaidi100') NOT NULL DEFAULT 'manual'");
    ensure_qsl_schema($pdo, dirname(__DIR__));
    check($pdo->query("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='qsl_tracking_settings' AND COLUMN_NAME='provider'")->fetchColumn() === 'varchar' && tracking_settings($pdo)['provider'] === '17track' && $pdo->query("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='qsl_tracking_events' AND COLUMN_NAME='source'")->fetchColumn() === 'varchar', 'Old ENUM service columns migrated to text, values kept');

    // ---- polling selection: numbered, not letters, not finished, recent
    $e = $card('W1EEE'); tracking_save($pdo, $e, ['tracking_no' => 'YT1234567890123']);
    $f = $card('W1FFF'); tracking_save($pdo, $f, ['tracking_no' => '7000111222333']);
    $pdo->exec("UPDATE qsl_card_tracking SET last_checked_at=UTC_TIMESTAMP() - INTERVAL 1 HOUR WHERE card_id=$e");
    check(tracking_due($pdo, 6) === [], 'Recently checked not due: ' . json_encode(tracking_due($pdo, 6)));
    $pdo->exec("UPDATE qsl_card_tracking SET last_checked_at=UTC_TIMESTAMP() - INTERVAL 7 HOUR WHERE card_id=$e");
    check(tracking_due($pdo, 6) === [$e], 'Only the overdue numbered parcel is due (letters, delivered and returned skipped)');
    $pdo->exec("UPDATE qsl_cards SET created_at=UTC_TIMESTAMP() - INTERVAL 200 DAY WHERE id=$e");
    check(tracking_due($pdo, 6) === [], 'Old shipments are not polled');
    $pdo->exec("DELETE FROM qsl_cards WHERE id=$a");
    check((int) $pdo->query("SELECT COUNT(*) FROM qsl_tracking_events WHERE card_id=$a")->fetchColumn() === 0, 'Deleting a record removes its tracking');
    echo "PASS: carrier detection rules (owner rules + unambiguous formats, no guessing), default ordinary letter with optional barcode, validation, links, manual save/events/audit without numbers, public shape, localised notice variables, manual-by-default write-only sealed settings, 17TRACK register-once/query/dedupe/status mapping/errors, Kuaidi100 signature/company code/state mapping/UTC, letters never queried, polling selection, cascade delete. Fake HTTP and isolated database only.\n";
} finally { try { $admin->exec("DROP DATABASE IF EXISTS `$name`"); } catch (Throwable $ignored) {} }
