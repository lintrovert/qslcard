<?php
declare(strict_types=1);
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/received.php';
require __DIR__ . '/../../backend/lib/map-settings.php';
require_once __DIR__ . '/../../backend/lib/email-verification.php';
handle_cors();
header('Cache-Control: no-store');
require_admin();
try {
    if ($_SERVER['REQUEST_METHOD'] === 'PUT') {
        $input = read_json();
        $details = incoming_details(['incoming_grid' => $input['station_grid'] ?? '']);
        if ($details['incoming_grid'] === '') { throw new InvalidArgumentException('请填写台站网格坐标。'); }
        // Preserve concurrent map-source changes; this endpoint owns only station location. A first row keeps the account
        // on the map it shows now (a member on the site map stays on it; the site map's address is never copied here).
        $row = qsl_map_row(); $settings = qsl_map_stored($row);
        $stmt = db()->prepare('INSERT INTO qsl_map_settings (id,map_type,tile_url,origin_grid,attribution,show_labels,use_site_map) VALUES (1,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE origin_grid=VALUES(origin_grid)');
        $stmt->execute([$settings['map_type'], $settings['tile_url'], $details['incoming_grid'], $settings['attribution'], $settings['show_labels'], qsl_map_member() ? (qsl_map_uses_site($row) ? 1 : 0) : null]);
    } elseif ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        json_response(['error' => '不支持的请求方法。'], 405);
    }
    $app = app_config()['app'];
    $editable = !empty($app['admin_password_hash']);
    $account = $editable ? admin_account(db(), $app) : null;
    $email = $editable ? $account['email'] : ($app['admin_email'] ?? '');
    json_response(['data' => ['username' => $app['admin_username'] ?? '管理员', 'email' => $email, 'credentials_editable' => $editable, 'station_grid' => qsl_map_stored()['origin_grid'],
        'email_verification' => $editable ? email_verification_state(db(), $account, !empty(app_config()['mail']['enabled'])) : null,
        'storage' => (static function () { require_once __DIR__ . '/../../backend/lib/storage-quota.php'; return storage_status(db()); })()]]);
} catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (Throwable $error) { error_log('Account settings error: ' . get_class($error)); json_response(['error' => '账号设置暂时无法读写。'], 500); }
