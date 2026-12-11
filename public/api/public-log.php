<?php
declare(strict_types=1);
// Public Log for visitors (no sign-in): /log?station=CALL. GET only.
//   (no part)   station, the owner's display choices, totals and breakdowns, the first page of QSOs, the activity calendar
//   ?page=N     one page of QSOs          ?year=YYYY  the activity calendar of that year
//   ?call=CALL  exact call-sign search (when the owner allows it; rate limited, never cached)
//   ?map=1      4-character squares with QSO counts and the QSO map's tiles (when the owner allows it)
// Closed (404) unless the system administrator allows public logs, the account has switched its own on, it may use
// Wavelog and its log is connected. ?station= must be the account's own call sign.
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/public-log.php';
require __DIR__ . '/../../backend/lib/map-settings.php';
require __DIR__ . '/../../backend/lib/dxcc.php';
handle_cors();
header('Referrer-Policy: no-referrer');
$closed = static function (): void { header('Cache-Control: no-store'); json_response(['error' => '公开日志未开放。'], 404); };
if ($_SERVER['REQUEST_METHOD'] !== 'GET') json_response(['error' => '仅支持 GET。'], 405);
try {
    $station = public_log_station();
    if (isset($_GET['station']) && (!is_string($_GET['station']) || strtoupper(trim($_GET['station'])) !== $station)) $closed();
    if (!empty($GLOBALS['platform_tenant']) && !platform_permissions($GLOBALS['platform_tenant'])['wavelog']) $closed();
    $pdo = db();
    $settings = public_log_settings($pdo);
    $bridge = oqrs_config();
    if (!$settings['enabled'] || !public_log_allowed() || empty($bridge['enabled']) || !($bridge['station_ids'] ?? [])) $closed();
    $showTime = $settings['show_time'] === 1;

    if (isset($_GET['call'])) {
        if (!$settings['search_enabled']) $closed();
        header('Cache-Control: no-store');
        oqrs_rate_limit($pdo, 'public-log:' . ($_SERVER['REMOTE_ADDR'] ?? ''), 'GET');
        $call = public_log_call($_GET['call']);
        if ($call === null) json_response(['error' => '请输入有效的呼号。'], 422);
        json_response(['data' => public_log_search($pdo, $bridge, $call, $showTime)]);
    }
    header('Cache-Control: public, max-age=60');
    if (isset($_GET['map'])) {
        if (!$settings['map_enabled']) $closed();
        $map = qsl_map_settings_for('qso');
        json_response(['data' => public_log_squares($pdo, $bridge) + ['origin_grid' => $map['origin_grid'],
            'map' => ['map_type' => $map['map_type'], 'tile_url' => $map['tile_url'], 'attribution' => $map['attribution'], 'show_labels' => $map['show_labels']]]]);
    }
    $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
    $year = filter_var($_GET['year'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1900, 'max_range' => 2999]]);
    if ($page === false || (isset($_GET['year']) && $year === false)) json_response(['error' => '页码或年份无效。'], 422);
    if (isset($_GET['page'])) json_response(['data' => ['recent' => public_log_recent($pdo, $bridge, $page, $settings['recent_count'], $showTime)]]);
    if (isset($_GET['year'])) json_response(['data' => ['calendar' => public_log_calendar($pdo, $bridge, $year)]]);
    $entities = static fn() => dxcc_entities(static fn() => oqrs_db($bridge), $bridge);
    json_response(['data' => [
        'station' => $station,
        'settings' => ['show_time' => $showTime, 'search' => $settings['search_enabled'] === 1, 'map' => $settings['map_enabled'] === 1],
        'summary' => public_log_summary($pdo, $bridge, $entities),
        'recent' => public_log_recent($pdo, $bridge, 1, $settings['recent_count'], $showTime),
        'calendar' => public_log_calendar($pdo, $bridge),
    ]]);
} catch (Throwable $error) {
    error_log('Public log failed: ' . get_class($error));
    header('Cache-Control: no-store');
    json_response(['error' => '公开日志暂时不可用。'], 503);
}
