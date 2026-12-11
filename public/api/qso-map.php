<?php
declare(strict_types=1);
// QSO map data (signed-in users with the Wavelog permission): QSOs of the site's log grouped by 4-character grid
// square, filtered like the log page (station, UTC range, call sign) plus band and mode; the station's grid and the
// tile settings of the QSO map.
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/map-settings.php';
require __DIR__ . '/../../backend/lib/qso-map.php';
handle_cors(); header('Cache-Control: no-store'); require_admin();
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') json_response(['error' => '不支持的请求方法。'], 405);
    if (!empty($GLOBALS['platform_tenant']) && !platform_permissions($GLOBALS['platform_tenant'])['wavelog']) json_response(['error' => '当前账号没有 Wavelog 权限。'], 403);
    $map = qsl_map_settings_for('qso');
    $bridge = oqrs_config();
    if (empty($bridge['enabled']) || !($bridge['station_ids'] ?? [])) json_response(['data' => ['configured' => false, 'map' => $map, 'origin_grid' => $map['origin_grid']]]);
    [$query, $keyword] = qso_report_query($_GET);
    json_response(['data' => ['configured' => true, 'map' => $map, 'origin_grid' => $map['origin_grid']] + qso_map_data(db(), $bridge, $query, $keyword)]);
} catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (Throwable $error) { error_log('QSO map error: ' . get_class($error)); json_response(['error' => 'QSO 地图数据读取失败，请检查数据库连接。'], 500); }
