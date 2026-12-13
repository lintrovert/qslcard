<?php
declare(strict_types=1);
// Public, unauthenticated gallery of received QSL cards (main site only; off until enabled).
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/public-gallery.php';
require __DIR__ . '/../../backend/lib/map-settings.php';
require __DIR__ . '/../../backend/lib/rate-limit.php';
handle_cors();
header('Referrer-Policy: no-referrer');
if ($_SERVER['REQUEST_METHOD'] !== 'GET') json_response(['error' => '仅支持 GET。'], 405);
// Member accounts have no public gallery; a tenant parameter must not select another schema.
if (!empty($GLOBALS['platform_tenant']) || isset($_GET['tenant'])) { header('Cache-Control: no-store'); json_response(['error' => '公开图库不存在。'], 404); }
// per network; a page shows many thumbnails, so images have a far larger allowance than the list
qsl_limit_client(isset($_GET['image']) ? 'gallery_image_ip' : 'gallery_ip');
try {
    $pdo = db();
    if (!public_gallery_enabled($pdo)) { header('Cache-Control: no-store'); json_response(['error' => '公开图库尚未开放。'], 404); }
    if (isset($_GET['image'])) {
        $id = $_GET['image'];
        $bytes = is_string($id) ? public_gallery_image($pdo, $id, ($_GET['size'] ?? '') === 'thumb') : null;
        if ($bytes === null) { header('Cache-Control: no-store'); json_response(['error' => '图片不存在。'], 404); }
        // Short shared cache so a newly hidden image disappears within minutes.
        header('Cache-Control: public, max-age=600');
        header('Content-Type: image/jpeg');
        header('X-Content-Type-Options: nosniff');
        echo $bytes; exit;
    }
    $map = qsl_map_settings_for('cards');
    header('Cache-Control: public, max-age=60');
    json_response(['data' => [
        'site_name' => app_config()['app']['site_name'] ?? 'QSL',
        'items' => public_gallery_items($pdo),
        'origin_grid' => $map['origin_grid'],
        'map' => ['map_type' => $map['map_type'], 'tile_url' => $map['tile_url'], 'attribution' => $map['attribution'], 'show_labels' => $map['show_labels']],
    ]]);
} catch (Throwable $error) {
    error_log('Public gallery failed: ' . get_class($error));
    header('Cache-Control: no-store');
    json_response(['error' => '公开图库暂时不可用。'], 503);
}
