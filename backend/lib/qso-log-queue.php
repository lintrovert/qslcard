<?php
declare(strict_types=1);
// Offline QSL receipt changes: while the Wavelog database is unreachable, receipt status edits are saved in the
// local mirror and queued. Before every pull (automatic or manual) the queue is replayed against Wavelog.
// Conflict rule: Wavelog always wins. A queued change is written only when Wavelog still holds the value the
// change was based on; otherwise it is discarded and the outcome is recorded in the business audit.
require_once __DIR__ . '/qso-log.php';
require_once __DIR__ . '/business-audit.php';

const QSO_LOG_RECEIPT_FIELDS = ['paper' => ['COL_QSL_RCVD', 'COL_QSLRDATE', 'qsl_rcvd', 'qsl_rcvd_date'], 'eqsl' => ['COL_EQSL_QSL_RCVD', 'COL_EQSL_QSLRDATE', 'eqsl_rcvd', 'eqsl_rcvd_date']];

/** True when the error means the Wavelog database cannot be reached (as opposed to a permission or schema problem). */
function qso_log_is_unreachable(Throwable $error): bool {
    if (!$error instanceof PDOException) return false;
    $driver = (int) ($error->errorInfo[1] ?? 0); $state = (string) $error->getCode();
    if (in_array($driver, [2002, 2003, 2005, 2006, 2013, 2026], true) || str_starts_with($state, '08')) return true;
    // Connection-time failures carry the client error code in the message only.
    return (bool) preg_match('/SQLSTATE\[HY000\] \[(2002|2003|2005|2006|2013|2026)\]/', $error->getMessage());
}

function qso_log_status_value($value): string { return strtoupper(trim((string) ($value ?? ''))); }
function qso_log_date_value($value): ?string {
    $value = trim((string) ($value ?? ''));
    return preg_match('/^[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}/', $value) ? substr($value . ' 00:00:00', 0, 19) : null;
}
/** Same receipt state? An empty status and 'N' both mean "not received". */
function qso_log_receipt_same(string $statusA, ?string $dateA, string $statusB, ?string $dateB): bool {
    return ($statusA === '' ? 'N' : $statusA) === ($statusB === '' ? 'N' : $statusB) && qso_log_date_value($dateA) === qso_log_date_value($dateB);
}

/** A receipt_qso()-shaped row served from the local mirror (with any queued local changes already applied). */
function qso_log_mirror_qso(PDO $local, array $bridge, int $id, bool $lock = false): array {
    $stations = qso_log_stations($bridge);
    $s = $local->prepare("SELECT * FROM qsl_log_qsos WHERE source=? AND remote_id=? AND sync_state<>'remote_deleted' AND station_id IN (" . implode(',', array_fill(0, count($stations), '?')) . ')' . ($lock ? ' FOR UPDATE' : ''));
    $s->execute(array_merge([receipt_source($bridge), $id], $stations)); $m = $s->fetch(PDO::FETCH_ASSOC);
    if (!$m) throw new InvalidArgumentException('Wavelog 暂时无法连接，且本站日志中没有这条 QSO，无法离线修改。');
    $raw = json_decode((string) $m['raw'], true) ?: [];
    $row = [];
    foreach (['COL_PRIMARY_KEY', 'COL_CALL', 'COL_TIME_ON', 'COL_GRIDSQUARE', 'COL_FREQ', 'COL_FREQ_RX', 'COL_BAND', 'COL_MODE', 'COL_SUBMODE', 'station_id', 'COL_QSL_SENT', 'COL_QSL_RCVD', 'COL_QSLRDATE', 'COL_EQSL_QSL_RCVD', 'COL_EQSL_QSLRDATE'] as $key) $row[$key] = $raw[$key] ?? null;
    $row['COL_PRIMARY_KEY'] = (int) $m['remote_id']; $row['station_id'] = (int) $m['station_id'];
    $row['COL_CALL'] = $raw['COL_CALL'] ?? $m['call_sign']; $row['COL_TIME_ON'] = $m['time_on'];
    foreach (QSO_LOG_RECEIPT_FIELDS as [$status, $date, $localStatus, $localDate]) { $row[$status] = $m[$localStatus] !== '' ? $m[$localStatus] : null; $row[$date] = $m[$localDate]; }
    return $row;
}

/** Pending queued changes for one QSO (or all, when $id is null), newest first. */
function qso_log_receipt_pending(PDO $local, array $bridge, ?int $id = null): array {
    $s = $local->prepare("SELECT id,qso_id,call_sign,qso_time,kind,received,received_date,created_at FROM qsl_log_receipt_queue WHERE source=? AND state='pending'" . ($id ? ' AND qso_id=?' : '') . ' ORDER BY id DESC LIMIT 200');
    $s->execute($id ? [receipt_source($bridge), $id] : [receipt_source($bridge)]);
    return array_map(static fn($r) => ['id' => (int) $r['id'], 'qso_id' => (int) $r['qso_id'], 'call_sign' => $r['call_sign'], 'qso_time' => $r['qso_time'], 'kind' => $r['kind'], 'received' => (bool) $r['received'], 'received_date' => $r['received_date'], 'created_at' => str_replace(' ', 'T', $r['created_at']) . 'Z'], $s->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Saves a receipt change locally while Wavelog is unreachable. Must run inside a local transaction.
 * One pending entry per QSO and kind: a later edit replaces the target but keeps the original Wavelog value as base.
 */
function qso_log_queue_receipt(PDO $local, array $bridge, array $row, string $kind, bool $received, string $date): void {
    if (!isset(QSO_LOG_RECEIPT_FIELDS[$kind])) throw new InvalidArgumentException('收卡类型无效。');
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
    if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new InvalidArgumentException('收卡日期无效。');
    if ($received && $date > gmdate('Y-m-d', time() + 86400)) throw new InvalidArgumentException('收卡日期不能晚于今天。');
    [, , $localStatus, $localDate] = QSO_LOG_RECEIPT_FIELDS[$kind];
    $source = receipt_source($bridge); $id = (int) $row['COL_PRIMARY_KEY'];
    $s = $local->prepare("SELECT id,base_status,base_date FROM qsl_log_receipt_queue WHERE source=? AND qso_id=? AND kind=? AND state='pending' FOR UPDATE");
    $s->execute([$source, $id, $kind]); $existing = $s->fetch(PDO::FETCH_ASSOC);
    $targetStatus = $received ? 'Y' : 'N'; $targetDate = $received ? $date . ' 00:00:00' : null;
    if ($existing) {
        if (qso_log_receipt_same($existing['base_status'], $existing['base_date'], $targetStatus, $targetDate)) {
            // Edited back to what Wavelog already has: nothing left to write.
            $local->prepare("UPDATE qsl_log_receipt_queue SET state='discarded',reason=?,resolved_at=UTC_TIMESTAMP() WHERE id=?")->execute(['离线期间已改回原值，无需写回', $existing['id']]);
        } else $local->prepare('UPDATE qsl_log_receipt_queue SET received=?,received_date=? WHERE id=?')->execute([(int) $received, $received ? $date : null, $existing['id']]);
    } else {
        $baseStatus = qso_log_status_value($row[QSO_LOG_RECEIPT_FIELDS[$kind][0]]); $baseDate = qso_log_date_value($row[QSO_LOG_RECEIPT_FIELDS[$kind][1]]);
        if (!qso_log_receipt_same($baseStatus, $baseDate, $targetStatus, $targetDate)) {
            $local->prepare('INSERT INTO qsl_log_receipt_queue (source,qso_id,station_id,call_sign,qso_time,kind,received,received_date,base_status,base_date) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$source, $id, (int) $row['station_id'], strtoupper((string) $row['COL_CALL']), $row['COL_TIME_ON'], $kind, (int) $received, $received ? $date : null, $baseStatus, $baseDate]);
        }
    }
    // Show the change in the offline log right away; an empty fingerprint makes the next pull refresh this row from Wavelog.
    $local->prepare("UPDATE qsl_log_qsos SET $localStatus=?,$localDate=?,row_hash='' WHERE source=? AND remote_id=?")->execute([$targetStatus, $targetDate, $source, $id]);
}

/** An online edit of the same QSO and kind replaces any change still queued from an outage. */
function qso_log_receipt_supersede(PDO $local, array $bridge, int $id, string $kind): void {
    $local->prepare("UPDATE qsl_log_receipt_queue SET state='discarded',reason=?,resolved_at=UTC_TIMESTAMP() WHERE source=? AND qso_id=? AND kind=? AND state='pending'")
        ->execute(['离线期间已改回原值，无需写回（联网后已重新修改）', receipt_source($bridge), $id, $kind]);
}

/**
 * Writes queued changes back to Wavelog (called under the sync lock, before the pull).
 * Throws on connection loss so the remaining entries stay queued for the next run.
 */
function qso_log_replay_receipts(PDO $local, PDO $remote, array $bridge): array {
    $stats = ['applied' => 0, 'discarded' => 0];
    $source = receipt_source($bridge);
    $s = $local->prepare("SELECT * FROM qsl_log_receipt_queue WHERE source=? AND state='pending' ORDER BY id LIMIT 500");
    $s->execute([$source]); $items = $s->fetchAll(PDO::FETCH_ASSOC);
    if (!$items) return $stats;
    $resolve = $local->prepare("UPDATE qsl_log_receipt_queue SET state=?,reason=?,resolved_at=UTC_TIMESTAMP() WHERE id=? AND state='pending'");
    foreach ($items as $item) {
        [$statusField, $dateField] = QSO_LOG_RECEIPT_FIELDS[$item['kind']];
        $targetStatus = $item['received'] ? 'Y' : 'N'; $targetDate = $item['received'] ? $item['received_date'] . ' 00:00:00' : null;
        $outcome = 'discarded'; $reason = ''; $current = '';
        try {
            $remote->beginTransaction();
            try { $row = receipt_qso($remote, $bridge, (int) $item['qso_id'], true); }
            catch (InvalidArgumentException $missing) { $row = null; }
            if (!$row) $reason = 'Wavelog 中已找不到这条 QSO（可能已删除或不在授权台站），以 Wavelog 为准';
            elseif (strcasecmp((string) $row['COL_CALL'], $item['call_sign']) !== 0 || $row['COL_TIME_ON'] !== $item['qso_time']) $reason = 'Wavelog 中这条 QSO 的呼号或时间已改变，以 Wavelog 为准';
            else {
                $current = qso_log_status_value($row[$statusField]); $currentDate = qso_log_date_value($row[$dateField]);
                if (qso_log_receipt_same($current, $currentDate, $targetStatus, $targetDate)) { $outcome = 'applied'; $reason = 'Wavelog 中已是相同状态'; }
                elseif (qso_log_receipt_same($current, $currentDate, $item['base_status'], $item['base_date'])) {
                    receipt_update($remote, $bridge, (int) $item['qso_id'], $item['kind'], (bool) $item['received'], $item['received'] ? (string) $item['received_date'] : gmdate('Y-m-d'));
                    $outcome = 'applied';
                } else $reason = 'Wavelog 中的收卡状态在离线期间已被修改，以 Wavelog 为准';
            }
            $remote->commit();
        } catch (Throwable $error) {
            if ($remote->inTransaction()) { try { $remote->rollBack(); } catch (Throwable $ignored) {} }
            if (!$error instanceof InvalidArgumentException) throw $error;
            $outcome = 'discarded'; $reason = mb_substr($error->getMessage(), 0, 400);
        }
        $resolve->execute([$outcome, $reason, $item['id']]);
        $stats[$outcome]++;
        business_audit($local, $outcome === 'applied' ? 'receipt_offline_applied' : 'receipt_offline_discarded', 'qso', (string) $item['qso_id'],
            ['call_sign' => $item['call_sign'], 'kind' => $item['kind'], 'received' => (bool) $item['received']] + ($outcome === 'discarded' && $current !== '' ? ['status' => $current] : []));
    }
    return $stats;
}

/** Queue counts for the status bar: waiting entries and entries discarded in the last 7 days. */
function qso_log_receipt_counts(PDO $local, array $bridge): array {
    $s = $local->prepare("SELECT SUM(state='pending'),SUM(state='discarded' AND reason NOT LIKE '离线期间已改回%' AND resolved_at>UTC_TIMESTAMP()-INTERVAL 7 DAY) FROM qsl_log_receipt_queue WHERE source=?");
    $s->execute([receipt_source($bridge)]); [$pending, $discarded] = $s->fetch(PDO::FETCH_NUM);
    return ['receipt_pending' => (int) $pending, 'receipt_discarded' => (int) $discarded];
}

/** Recently discarded entries with reasons (so the user can see what Wavelog overrode). */
function qso_log_receipt_discarded(PDO $local, array $bridge): array {
    $s = $local->prepare("SELECT id,qso_id,call_sign,qso_time,kind,received,received_date,reason,resolved_at FROM qsl_log_receipt_queue WHERE source=? AND state='discarded' AND reason NOT LIKE '离线期间已改回%' AND resolved_at>UTC_TIMESTAMP()-INTERVAL 7 DAY ORDER BY id DESC LIMIT 100");
    $s->execute([receipt_source($bridge)]);
    return array_map(static fn($r) => ['id' => (int) $r['id'], 'qso_id' => (int) $r['qso_id'], 'call_sign' => $r['call_sign'], 'qso_time' => $r['qso_time'], 'kind' => $r['kind'], 'received' => (bool) $r['received'], 'received_date' => $r['received_date'], 'reason' => $r['reason'], 'resolved_at' => str_replace(' ', 'T', (string) $r['resolved_at']) . 'Z'], $s->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * After a successful pull: retry reply-plan (QSL request) syncs that were saved while Wavelog was offline.
 * Card management keeps syncing to Wavelog automatically; this only picks up what could not be sent at the time.
 */
function qso_log_retry_reply_plans(PDO $local, array $bridge): int {
    try {
        require_once __DIR__ . '/reply-sync.php';
        $s = $local->prepare("SELECT id FROM qsl_reply_plans WHERE source=? AND remote_source=? AND sync_status='pending' ORDER BY id LIMIT 50");
        $s->execute([wavelog_source(), receipt_source($bridge)]); $ids = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
        foreach ($ids as $id) reply_sync($local, $id, $bridge);
        return count($ids);
    } catch (Throwable $error) { error_log('Reply plan retry skipped: ' . get_class($error)); return 0; }
}
