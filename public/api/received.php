<?php
declare(strict_types=1);
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/map-settings.php';
handle_cors();
header('Cache-Control: no-store');
require_admin();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') { json_response(['error' => '仅支持 GET。'], 405); }
try {
    $pdo = db();
    // Eyeball cards (no QSO, so no grid to ask for) are flagged, with their request for editing
    $rows = $pdo->query('SELECT c.id,c.call_sign,c.record_no,d.incoming_received_at,d.incoming_grid,(p.origin=\'eyeball\') AS eyeball,IF(p.origin=\'eyeball\',p.id,NULL) AS plan_id
        FROM qsl_cards c LEFT JOIN qsl_incoming_details d ON d.card_id=c.id LEFT JOIN qsl_reply_cards rc ON rc.card_id=c.id LEFT JOIN qsl_reply_plans p ON p.id=rc.plan_id WHERE c.incoming_card_received=1
        ORDER BY d.incoming_received_at IS NULL, d.incoming_received_at DESC, c.id DESC')->fetchAll();
    $images = $pdo->query('SELECT i.id,i.card_id,i.width,i.height FROM qsl_card_images i JOIN qsl_cards c ON c.id=i.card_id WHERE c.incoming_card_received=1 ORDER BY i.id')->fetchAll();
    $byCard = [];
    foreach ($images as $image) { $byCard[$image['card_id']][] = $image; }
    foreach ($rows as &$row) { $row['images'] = $byCard[$row['id']] ?? []; $row['eyeball'] = (bool) $row['eyeball']; $row['plan_id'] = $row['plan_id'] === null ? null : (int) $row['plan_id']; }
    unset($row);
    $qsoRows = $pdo->query('SELECT id,source,qso_id,call_sign,incoming_received_at,incoming_grid FROM qsl_qso_receipts WHERE received=1')->fetchAll();
    $qsoImages = $pdo->query('SELECT i.id,i.receipt_id,i.width,i.height FROM qsl_qso_images i JOIN qsl_qso_receipts r ON r.id=i.receipt_id WHERE r.received=1 ORDER BY i.id')->fetchAll();
    $byQso = [];
    foreach ($qsoImages as $image) { $image['id'] = 'qso:' . $image['id']; $byQso[$image['receipt_id']][] = $image; }
    foreach ($qsoRows as $row) {
        $row['images'] = $byQso[$row['id']] ?? [];
        $row['id'] = 'qso:' . $row['id'];
        $row['record_no'] = 'QSO ' . $row['qso_id'];
        $row['kind'] = 'qso';
        $rows[] = $row;
    }
    usort($rows, static function(array $a, array $b): int {
        return strcmp($b['incoming_received_at'] ?? '', $a['incoming_received_at'] ?? '') ?: strnatcmp((string)$b['id'], (string)$a['id']);
    });
    // Public gallery state: only the main-site administrator manages it; members never see these flags.
    $publicGallery = null;
    if (empty($GLOBALS['platform_tenant'])) {
        require_once __DIR__ . '/../../backend/lib/public-gallery.php';
        $hidden = public_gallery_hidden_map($pdo);
        foreach ($rows as &$row) foreach ($row['images'] as &$image) {
            [$kind, $imageId] = public_gallery_parse_admin_id((string) $image['id']);
            $image['hidden'] = isset($hidden[$kind][$imageId]);
        }
        unset($row, $image);
        $publicGallery = ['enabled' => public_gallery_enabled($pdo)];
    }
    $mapSettings = qsl_map_settings_for('cards');
    json_response(['data' => ['cards' => $rows, 'origin_grid' => $mapSettings['origin_grid'], 'map' => $mapSettings, 'timezone' => date_default_timezone_get(), 'public_gallery' => $publicGallery]]);
} catch (Throwable $error) {
    error_log('Received QSL error: ' . get_class($error));
    json_response(['error' => '收卡记录读取失败，请检查数据库连接及读写权限。'], 500);
}
