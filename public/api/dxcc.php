<?php
declare(strict_types=1);
// DXCC map data: every current DXCC entity with what this station worked there (backend/lib/dxcc.php), and the map
// settings (tiles, home grid). Read-only, for signed-in accounts with Wavelog access.
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/dxcc.php';
require __DIR__ . '/../../backend/lib/map-settings.php';
handle_cors(); header('Cache-Control: no-store'); require_admin();
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') json_response(['error' => '仅支持 GET。'], 405);
    if (!empty($GLOBALS['platform_tenant']) && !platform_permissions($GLOBALS['platform_tenant'])['wavelog']) json_response(['error' => '当前账号没有 Wavelog 权限。'], 403);
    $bridge = oqrs_config();
    if (empty($bridge['enabled']) || !($bridge['station_ids'] ?? [])) json_response(['data' => ['configured' => false]]);
    $map = qsl_map_settings_for('dxcc');
    json_response(['data' => ['configured' => true, 'map' => $map, 'origin_grid' => $map['origin_grid']] + dxcc_map_data(db(), static fn(): PDO => oqrs_db($bridge), $bridge)]);
} catch (InvalidArgumentException $error) {
    json_response(['error' => $error->getMessage()], 422);
} catch (Throwable $error) {
    error_log('DXCC map unavailable: ' . get_class($error));
    json_response(['error' => 'DXCC 数据暂时无法读取，请检查 Wavelog 连接。'], 503);
}
