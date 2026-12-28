<?php
declare(strict_types=1);
// Public received-card gallery (main site only). Every received-card image is public once the site switch is on,
// unless individually hidden; eQSL pictures are the other way round: public only when chosen one by one.
// Exposes only call sign, receipt month and 4-character grid — never addresses, messages, exact dates, record numbers or internal ids.

require_once __DIR__ . '/eqsl-images.php';

function public_gallery_enabled(PDO $pdo): bool {
    return (bool) $pdo->query('SELECT public_enabled FROM qsl_gallery_settings WHERE id=1')->fetchColumn();
}

function public_gallery_set_enabled(PDO $pdo, bool $enabled): void {
    $pdo->prepare('INSERT INTO qsl_gallery_settings (id,public_enabled) VALUES (1,?) ON DUPLICATE KEY UPDATE public_enabled=VALUES(public_enabled)')->execute([(int) $enabled]);
}

/** Admin image id ('12', 'qso:12' or 'eqsl:12') -> [kind, numeric id]. */
function public_gallery_parse_admin_id(string $id): array {
    if (preg_match('/^(qso|eqsl):([1-9][0-9]{0,18})$/D', $id, $m)) return [$m[1], (int) $m[2]];
    if (preg_match('/^[1-9][0-9]{0,18}$/D', $id)) return ['card', (int) $id];
    throw new InvalidArgumentException('图片编号无效。');
}

/** Public image id ('c12' / 'q12' / 'e12') -> [kind, numeric id]. */
function public_gallery_parse_public_id(string $id): ?array {
    if (!preg_match('/^([cqe])([1-9][0-9]{0,18})$/D', $id, $m)) return null;
    return [['c' => 'card', 'q' => 'qso', 'e' => 'eqsl'][$m[1]], (int) $m[2]];
}

function public_gallery_set_hidden(PDO $pdo, string $kind, int $imageId, bool $hidden): bool {
    $table = ['card' => 'qsl_card_images', 'qso' => 'qsl_qso_images', 'eqsl' => 'qsl_eqsl_images'][$kind];
    $exists = $pdo->prepare("SELECT id FROM $table WHERE id=?"); $exists->execute([$imageId]);
    if (!$exists->fetchColumn()) throw new InvalidArgumentException('图片不存在。');
    if ($kind === 'eqsl') { $s = $pdo->prepare('UPDATE qsl_eqsl_images SET is_public=? WHERE id=?'); $s->execute([(int) !$hidden, $imageId]); return $s->rowCount() > 0; }
    if ($hidden) $s = $pdo->prepare('INSERT IGNORE INTO qsl_gallery_hidden (kind,image_id) VALUES (?,?)');
    else $s = $pdo->prepare('DELETE FROM qsl_gallery_hidden WHERE kind=? AND image_id=?');
    $s->execute([$kind, $imageId]);
    return $s->rowCount() > 0;
}

/** ['card' => [id => true], 'qso' => [id => true]] */
function public_gallery_hidden_map(PDO $pdo): array {
    $map = ['card' => [], 'qso' => []];
    foreach ($pdo->query('SELECT kind,image_id FROM qsl_gallery_hidden') as $row) $map[$row['kind']][(int) $row['image_id']] = true;
    return $map;
}

function public_gallery_grid4(?string $grid): string {
    $grid = strtoupper(trim((string) $grid));
    return preg_match('/^[A-R]{2}[0-9]{2}/', $grid) ? substr($grid, 0, 4) : '';
}

function public_gallery_month(?string $date): string {
    return is_string($date) && preg_match('/^([0-9]{4}-[0-9]{2})/', $date, $m) ? $m[1] : '';
}

function public_gallery_items(PDO $pdo): array {
    $items = [];
    $cards = $pdo->query('SELECT c.id,c.call_sign,d.incoming_received_at,d.incoming_grid,i.id AS image_id,i.width,i.height,(c.card_kind=\'eyeball\' OR (c.card_kind=\'\' AND p.origin=\'eyeball\')) AS eyeball
        FROM qsl_card_images i JOIN qsl_cards c ON c.id=i.card_id LEFT JOIN qsl_incoming_details d ON d.card_id=c.id
        LEFT JOIN qsl_reply_cards rc ON rc.card_id=c.id LEFT JOIN qsl_reply_plans p ON p.id=rc.plan_id
        LEFT JOIN qsl_gallery_hidden h ON h.kind=\'card\' AND h.image_id=i.id
        WHERE c.incoming_card_received=1 AND c.card_kind<>\'item\' AND h.image_id IS NULL ORDER BY i.id')->fetchAll(PDO::FETCH_ASSOC);
    $qsos = $pdo->query('SELECT r.id,r.call_sign,r.incoming_received_at,r.incoming_grid,i.id AS image_id,i.width,i.height
        FROM qsl_qso_images i JOIN qsl_qso_receipts r ON r.id=i.receipt_id
        LEFT JOIN qsl_gallery_hidden h ON h.kind=\'qso\' AND h.image_id=i.id
        WHERE r.received=1 AND h.image_id IS NULL ORDER BY i.id')->fetchAll(PDO::FETCH_ASSOC);
    foreach ([['c', $cards], ['q', $qsos]] as [$prefix, $rows]) {
        foreach ($rows as $row) {
            $key = $prefix . $row['id'];   // grouping only; not exposed
            // Eyeball cards (exchanged without a QSO) are tagged EB and carry no grid
            $eyeball = !empty($row['eyeball']);
            $items[$key] ??= ['call_sign' => strtoupper((string) $row['call_sign']), 'month' => public_gallery_month($row['incoming_received_at']),
                'grid' => $eyeball ? '' : public_gallery_grid4($row['incoming_grid']), 'eyeball' => $eyeball, 'eqsl' => false, 'images' => []];
            $items[$key]['images'][] = ['id' => $prefix . $row['image_id'], 'width' => (int) $row['width'], 'height' => (int) $row['height']];
        }
    }
    $items = array_values($items);
    foreach (eqsl_image_rows($pdo, true) as $row) $items[] = ['call_sign' => strtoupper((string) $row['call_sign']), 'month' => public_gallery_month($row['received']), 'grid' => public_gallery_grid4($row['grid']), 'eyeball' => false, 'eqsl' => true,
        'images' => array_map(static fn(array $i): array => ['id' => 'e' . $i['id'], 'width' => $i['width'], 'height' => $i['height']], $row['images'])];
    usort($items, static fn(array $a, array $b): int => strcmp($b['month'], $a['month']) ?: strcmp($a['call_sign'], $b['call_sign']));
    return $items;
}

/** Bytes of a public image, or null when it is not (or no longer) public. */
function public_gallery_image(PDO $pdo, string $publicId, bool $thumb): ?string {
    $parsed = public_gallery_parse_public_id($publicId);
    if (!$parsed) return null;
    [$kind, $id] = $parsed; $column = $thumb ? 'thumbnail' : 'image_data';
    if ($kind === 'eqsl') {
        $s = $pdo->prepare("SELECT i.$column FROM qsl_eqsl_images i JOIN qsl_log_qsos q ON q.qso_id=i.qso_id AND q.source=? WHERE i.id=? AND i.source=? AND i.is_public=1 AND q.eqsl_rcvd IN ('Y','V')");
        $s->execute([qso_log_key($pdo), $id, qso_log_key($pdo)]); $bytes = $s->fetchColumn();
        return is_string($bytes) ? $bytes : null;
    }
    $sql = $kind === 'card'
        ? "SELECT i.$column FROM qsl_card_images i JOIN qsl_cards c ON c.id=i.card_id LEFT JOIN qsl_gallery_hidden h ON h.kind='card' AND h.image_id=i.id WHERE i.id=? AND c.incoming_card_received=1 AND c.card_kind<>'item' AND h.image_id IS NULL"
        : "SELECT i.$column FROM qsl_qso_images i JOIN qsl_qso_receipts r ON r.id=i.receipt_id LEFT JOIN qsl_gallery_hidden h ON h.kind='qso' AND h.image_id=i.id WHERE i.id=? AND r.received=1 AND h.image_id IS NULL";
    $s = $pdo->prepare($sql); $s->execute([$id]); $bytes = $s->fetchColumn();
    return is_string($bytes) ? $bytes : null;
}
