<?php
declare(strict_types=1);
// The owner's own pictures of received eQSLs, up to six per log QSO. Kept apart from the paper cards' pictures: they are
// listed only when asked for, and each one is public only when it was chosen (is_public). Image ids carry "eqsl:".
require_once __DIR__ . '/logbook.php';

const EQSL_IMAGE_LIMIT = 6;

/** This QSO's pictures. */
function eqsl_images(PDO $pdo, int $qsoId): array
{
    $s = $pdo->prepare('SELECT id,width,height,is_public FROM qsl_eqsl_images WHERE source=? AND qso_id=? ORDER BY id');
    $s->execute([qso_log_key($pdo), $qsoId]);
    return array_map(static fn(array $i): array => ['id' => 'eqsl:' . $i['id'], 'width' => (int) $i['width'], 'height' => (int) $i['height'], 'hidden' => !$i['is_public']], $s->fetchAll(PDO::FETCH_ASSOC));
}

/** Saves a picture (normalize_qsl_image) and marks the eQSL received today unless it already is; returns [id, newly received]. */
function eqsl_image_add(PDO $pdo, int $qsoId, array $image): array
{
    $qso = logbook_qso($pdo, $qsoId, true);
    if (!$qso) throw new InvalidArgumentException('QSO 不存在。');
    $s = $pdo->prepare('SELECT COUNT(*) FROM qsl_eqsl_images WHERE source=? AND qso_id=?'); $s->execute([qso_log_key($pdo), $qsoId]);
    if ((int) $s->fetchColumn() >= EQSL_IMAGE_LIMIT) throw new InvalidArgumentException('每条记录最多保存 6 张图片。');
    $pdo->prepare('INSERT INTO qsl_eqsl_images (source,qso_id,image_data,thumbnail,width,height) VALUES (?,?,?,?,?,?)')
        ->execute([qso_log_key($pdo), $qsoId, $image['data'], $image['thumb'], $image['width'], $image['height']]);
    $id = (int) $pdo->lastInsertId();
    $received = !in_array($qso['eqsl_rcvd'], ['Y', 'V'], true) && logbook_receipt($pdo, $qsoId, 'eqsl', true, gmdate('Y-m-d'));
    return [$id, $received];
}

/** Received eQSLs with pictures, one row per QSO: [qso_id, call_sign, received, grid, images]; $public = only the pictures chosen for the public page. */
function eqsl_image_rows(PDO $pdo, bool $public = false): array
{
    // the log key is bound on both sides, never compared table to table (collations may differ, see logbook_indicators)
    $s = $pdo->prepare("SELECT q.qso_id,q.call_sign,q.eqsl_rcvd_date,q.gridsquare,i.id,i.width,i.height,i.is_public FROM qsl_eqsl_images i JOIN qsl_log_qsos q ON q.qso_id=i.qso_id AND q.source=?
        WHERE i.source=? AND q.eqsl_rcvd IN ('Y','V')" . ($public ? ' AND i.is_public=1' : '') . ' ORDER BY i.id');
    $key = qso_log_key($pdo); $s->execute([$key, $key]); $rows = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $grid = strtoupper(trim((string) $r['gridsquare']));
        $rows[$r['qso_id']] ??= ['qso_id' => (int) $r['qso_id'], 'call_sign' => $r['call_sign'], 'received' => $r['eqsl_rcvd_date'],
            'grid' => preg_match('/^[A-R]{2}[0-9]{2}(?:[A-X]{2}(?:[0-9]{2})?)?$/D', $grid) ? $grid : '', 'images' => []];
        $rows[$r['qso_id']]['images'][] = ['id' => (int) $r['id'], 'width' => (int) $r['width'], 'height' => (int) $r['height'], 'hidden' => !$r['is_public']];
    }
    return array_values($rows);
}
