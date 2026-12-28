<?php
declare(strict_types=1);
// Admin controls for the public gallery: site switch and per-image hide/show (main-site administrator only).
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/public-gallery.php';
handle_cors(); header('Cache-Control: no-store');
platform_root_only();
try {
    $pdo = db(); $method = $_SERVER['REQUEST_METHOD'];
    if ($method === 'GET') json_response(['data' => ['enabled' => public_gallery_enabled($pdo)]]);
    if ($method !== 'POST') json_response(['error' => '不支持的请求方法。'], 405);
    $input = read_json(); $action = $input['action'] ?? '';
    if ($action === 'switch') {
        if (!is_bool($input['enabled'] ?? null)) throw new InvalidArgumentException('请选择是否开放公开图库。');
        $before = public_gallery_enabled($pdo);
        public_gallery_set_enabled($pdo, $input['enabled']);
        if ($before !== $input['enabled']) business_audit($pdo, 'settings_gallery', 'settings', 'gallery', ['fields' => ['public_enabled'], 'status' => $input['enabled'] ? 'on' : 'off']);
        json_response(['data' => ['enabled' => public_gallery_enabled($pdo)]]);
    }
    if (in_array($action, ['hide', 'show'], true)) {
        $image = $input['image'] ?? null;
        if (!is_string($image)) throw new InvalidArgumentException('图片编号无效。');
        [$kind, $id] = public_gallery_parse_admin_id($image);
        if (public_gallery_set_hidden($pdo, $kind, $id, $action === 'hide')) {
            business_audit($pdo, $action === 'hide' ? 'gallery_hide' : 'gallery_show', $kind === 'eqsl' ? 'qso' : $kind, (string) $id, ['ids' => [$id]]);
        }
        json_response(['data' => ['image' => $image, 'hidden' => $action === 'hide']]);
    }
    throw new InvalidArgumentException('不支持的操作。');
} catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (Throwable $error) { error_log('Gallery settings failed: ' . get_class($error)); json_response(['error' => '公开图库设置暂时不可用。'], 503); }
