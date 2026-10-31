<?php
declare(strict_types=1);
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/received.php';
require __DIR__ . '/../../backend/lib/map-settings.php';
handle_cors();
header('Cache-Control: no-store');
require_admin();
try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') { json_response(['data' => qsl_map_settings()]); }
    if ($_SERVER['REQUEST_METHOD'] !== 'PUT') { json_response(['error' => '不支持的请求方法。'], 405); }
    $input = read_json();
    $input['origin_grid'] = qsl_map_settings()['origin_grid'];
    $settings = validate_map_settings($input);
    $changed = business_audit_changed(qsl_map_settings(), $settings);
    $stmt = db()->prepare('INSERT INTO qsl_map_settings (id,map_type,tile_url,origin_grid,attribution,show_labels) VALUES (1,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE map_type=VALUES(map_type),tile_url=VALUES(tile_url),attribution=VALUES(attribution),show_labels=VALUES(show_labels)');
    $stmt->execute(array_values($settings));
    if ($changed) business_audit(db(), 'settings_map', 'settings', 'map', ['fields' => $changed]);
    json_response(['data' => qsl_map_settings()]);
} catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (Throwable $error) { error_log('Map settings error: ' . get_class($error)); json_response(['error' => '地图设置读写失败，请检查数据库连接及读写权限。'], 500); }
