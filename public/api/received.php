<?php
declare(strict_types=1);
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/map-settings.php';
require __DIR__ . '/../../backend/lib/shipment-records.php';
handle_cors();
header('Cache-Control: no-store');
require_admin();
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'DELETE'], true)) { json_response(['error' => '仅支持 GET 或 DELETE。'], 405); }
try {
    $pdo = db();
    if ($_SERVER['REQUEST_METHOD'] === 'DELETE') { received_delete($pdo, is_string($_GET['id'] ?? null) ? $_GET['id'] : ''); json_response(['data' => ['deleted' => true]]); }
    // Eyeball cards (no QSO, so no grid to ask for) are flagged, with their request for editing; items are not cards
    $rows = $pdo->query('SELECT c.id,c.call_sign,c.record_no,d.incoming_received_at,d.incoming_grid,c.card_kind,p.plan_kind,p.origin,p.id AS plan_id,p.revision,(SELECT MIN(l.qso_id) FROM qsl_card_qsos l WHERE l.card_id=c.id) AS qso_id
        FROM qsl_cards c LEFT JOIN qsl_incoming_details d ON d.card_id=c.id LEFT JOIN qsl_reply_cards rc ON rc.card_id=c.id LEFT JOIN qsl_reply_plans p ON p.id=rc.plan_id WHERE c.incoming_card_received=1 AND c.card_kind<>\'item\' AND COALESCE(p.plan_kind,\'\')<>\'item\'
        ORDER BY d.incoming_received_at IS NULL, d.incoming_received_at DESC, c.id DESC')->fetchAll();
    $images = $pdo->query('SELECT i.id,i.card_id,i.width,i.height FROM qsl_card_images i JOIN qsl_cards c ON c.id=i.card_id WHERE c.incoming_card_received=1 ORDER BY i.id')->fetchAll();
    $byCard = [];
    foreach ($images as $image) { $byCard[$image['card_id']][] = $image; }
    foreach ($rows as &$row) {
        $row['images'] = $byCard[$row['id']] ?? []; $row['eyeball'] = shipment_kind($row, $row) === 'eyeball';
        foreach (['plan_id', 'revision', 'qso_id'] as $key) $row[$key] = $row[$key] === null ? null : (int) $row[$key];
        // whether the other station's card is confirmed with its request (an Eyeball request) or in the record itself
        $row['eyeball_request'] = $row['origin'] === 'eyeball'; unset($row['card_kind'], $row['plan_kind'], $row['origin']);
    }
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
    // eQSLs with pictures only when asked for (显示 eQSL)
    if (($_GET['eqsl'] ?? '') === '1') {
        require_once __DIR__ . '/../../backend/lib/eqsl-images.php';
        foreach (eqsl_image_rows($pdo) as $row) {
            $rows[] = ['id' => 'eqsl:' . $row['qso_id'], 'kind' => 'eqsl', 'qso_id' => $row['qso_id'], 'call_sign' => $row['call_sign'], 'record_no' => 'QSO ' . $row['qso_id'],
                'incoming_received_at' => $row['received'], 'incoming_grid' => $row['grid'], 'images' => array_map(static fn(array $i): array => ['id' => 'eqsl:' . $i['id']] + $i, $row['images'])];
        }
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
            if ($kind === 'eqsl') continue;   // carries its own mark
            $image['hidden'] = isset($hidden[$kind][$imageId]);
        }
        unset($row, $image);
        $publicGallery = ['enabled' => public_gallery_enabled($pdo)];
    }
    $mapSettings = qsl_map_settings_for('cards');
    json_response(['data' => ['cards' => $rows, 'origin_grid' => $mapSettings['origin_grid'], 'map' => $mapSettings, 'timezone' => date_default_timezone_get(), 'public_gallery' => $publicGallery]]);
} catch (Throwable $error) {
    if ($error instanceof InvalidArgumentException) json_response(['error' => $error->getMessage()], 422);
    error_log('Received QSL error: ' . get_class($error));
    json_response(['error' => '收卡记录读取失败，请检查数据库连接及读写权限。'], 500);
}
