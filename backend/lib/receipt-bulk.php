<?php
declare(strict_types=1);
// CSV bulk marking of received cards. Each row is matched to one QSO in the local full log (same call sign;
// band/mode when given; time within ±50 minutes, or the same UTC day when no time is given). Committed rows go
// through the offline receipt queue, so the Wavelog-wins rule applies; when Wavelog is reachable they are
// written back immediately, otherwise after reconnecting.
require_once __DIR__ . '/csv.php';
require_once __DIR__ . '/qso-log-queue.php';
require_once __DIR__ . '/qso-gallery.php';
require_once __DIR__ . '/received.php';
require_once __DIR__ . '/reply-plans.php';

const RECEIPT_BULK_CSV_ALIASES = [
    'call_sign' => ['呼号', 'call', 'callsign'],
    'qso_date' => ['通联日期', 'date'],
    'time_on' => ['通联时间', 'time', 'utc', 'timeon'],
    'band' => ['波段'],
    'mode' => ['模式'],
    'kind' => ['类型', '卡片类型', 'type'],
    'received_date' => ['收卡日期', 'rcvd', 'qslrdate', 'received'],
    'grid' => ['网格', 'gridsquare', 'locator'],
];

function receipt_bulk_kind(string $value): string {
    $v = strtolower(trim($value));
    if ($v === '' || in_array($v, ['qsl', 'paper', '纸质', '纸卡', 'qsl卡', '卡片', 'card'], true)) return 'paper';
    if (in_array($v, ['eqsl', 'eqsl卡', '电子', '电子卡', 'electronic'], true)) return 'eqsl';
    throw new InvalidArgumentException('类型应为 QSL 或 eQSL');
}

/** Preview (and with $commit, apply) a received-cards CSV against the local log. */
function receipt_bulk_csv(PDO $local, array $bridge, string $bytes, bool $commit, bool $gallery): array {
    $csv = csv_read($bytes, RECEIPT_BULK_CSV_ALIASES, ['call_sign', 'qso_date']);
    $report = ['parsed' => count($csv['rows']), 'new' => 0, 'duplicates' => 0, 'invalid' => 0, 'problems' => [], 'committed' => false, 'replay' => null, 'offline' => false];
    $source = receipt_source($bridge); $stations = qso_log_stations($bridge);
    $s = $local->prepare("SELECT COUNT(*) FROM qsl_log_qsos WHERE source=? AND remote_id IS NOT NULL AND sync_state<>'remote_deleted'"); $s->execute([$source]);
    if ((int) $s->fetchColumn() === 0) throw new InvalidArgumentException('本站日志为空，请先点「从 Wavelog 拉取」后再导入。');
    $rows = []; $problem = static function (array &$report, int $line, string $call, string $reason, bool $dup = false): void { $dup ? $report['duplicates']++ : $report['invalid']++; $report['problems'][] = ['record' => $line, 'call' => mb_substr($call, 0, 32), 'reason' => $reason]; };
    foreach ($csv['rows'] as $r) {
        $v = $r['values'];
        try {
            $call = csv_call($v['call_sign'] ?? '');
            $date = csv_date($v['qso_date'] ?? '', '通联日期'); if ($date === null) throw new InvalidArgumentException('缺少通联日期');
            $time = csv_time($v['time_on'] ?? '');
            $received = csv_date($v['received_date'] ?? '', '收卡日期') ?? gmdate('Y-m-d');
            if ($received > gmdate('Y-m-d', time() + 86400)) throw new InvalidArgumentException('收卡日期不能晚于今天');
            $grid = strtoupper(trim($v['grid'] ?? ''));
            if ($grid !== '' && !preg_match('/^[A-R]{2}[0-9]{2}(?:[A-X]{2}(?:[0-9]{2})?)?$/D', $grid)) throw new InvalidArgumentException('网格须为 4、6 或 8 位 Maidenhead 定位码');
            $rows[] = ['line' => $r['line'], 'call' => $call, 'date' => $date, 'time' => $time, 'band' => strtolower(trim($v['band'] ?? '')), 'mode' => strtoupper(trim($v['mode'] ?? '')), 'kind' => receipt_bulk_kind($v['kind'] ?? ''), 'received' => $received, 'grid' => $grid];
        } catch (InvalidArgumentException $e) { $problem($report, $r['line'], (string) ($v['call_sign'] ?? ''), $e->getMessage()); }
    }
    // One query for every candidate QSO of the listed call signs (authorised stations only).
    $candidates = [];
    foreach (array_chunk(array_values(array_unique(array_column($rows, 'call'))), 500) as $chunk) {
        $q = $local->prepare("SELECT remote_id,call_sign,time_on,band,mode,submode,qsl_rcvd,eqsl_rcvd FROM qsl_log_qsos WHERE source=? AND remote_id IS NOT NULL AND sync_state<>'remote_deleted' AND call_sign IN (" . implode(',', array_fill(0, count($chunk), '?')) . ') AND station_id IN (' . implode(',', array_fill(0, count($stations), '?')) . ')');
        $q->execute(array_merge([$source], $chunk, $stations));
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $c) $candidates[$c['call_sign']][] = $c;
    }
    $accepted = []; $seen = [];
    foreach ($rows as $row) {
        $matches = array_values(array_filter($candidates[$row['call']] ?? [], static function ($c) use ($row) {
            if ($row['band'] !== '' && strtolower($c['band']) !== $row['band']) return false;
            if ($row['mode'] !== '' && strtoupper($c['mode']) !== $row['mode'] && strtoupper($c['submode']) !== $row['mode']) return false;
            if ($row['time'] === null) return substr($c['time_on'], 0, 10) === $row['date'];
            return abs(strtotime($c['time_on'] . ' UTC') - strtotime($row['date'] . ' ' . $row['time'] . ' UTC')) <= 3000;
        }));
        if (!$matches) { $problem($report, $row['line'], $row['call'], '本站日志中找不到对应的 QSO（同呼号' . ($row['band'] !== '' ? '、波段' : '') . ($row['mode'] !== '' ? '、模式' : '') . ($row['time'] ? '、时间相差 50 分钟内' : '、同一天') . '）'); continue; }
        if (count($matches) > 1) { $problem($report, $row['line'], $row['call'], '匹配到 ' . count($matches) . ' 条 QSO，请补充通联时间、波段或模式'); continue; }
        $m = $matches[0]; $key = $m['remote_id'] . '|' . $row['kind'];
        if (isset($seen[$key])) { $problem($report, $row['line'], $row['call'], '与文件中前面的行是同一条 QSO', true); continue; }
        $seen[$key] = true;
        if (in_array($m[$row['kind'] === 'paper' ? 'qsl_rcvd' : 'eqsl_rcvd'], ['Y', 'V'], true)) { $problem($report, $row['line'], $row['call'], ($row['kind'] === 'paper' ? 'QSL卡' : 'eQSL卡') . '已是收妥状态', true); continue; }
        $accepted[] = $row + ['qso_id' => (int) $m['remote_id'], 'qso_time' => $m['time_on']];
    }
    usort($report['problems'], static fn($a, $b) => $a['record'] <=> $b['record']);
    $report['problems'] = array_slice($report['problems'], 0, 200);
    $report['new'] = count($accepted);
    $report['matches'] = array_map(static fn($a) => ['record' => $a['line'], 'call' => $a['call'], 'qso_time' => $a['qso_time'], 'kind' => $a['kind']], array_slice($accepted, 0, 200));
    if (!$commit || !$accepted) return $report;

    $plans = [];
    $local->beginTransaction();
    try {
        foreach ($accepted as $a) {
            $row = qso_log_mirror_qso($local, $bridge, $a['qso_id'], true);
            if ($a['kind'] === 'paper') {
                if ($gallery) {
                    $grid = $a['grid'] !== '' ? $a['grid'] : strtoupper(trim((string) ($row['COL_GRIDSQUARE'] ?? '')));
                    try { $details = incoming_details(['incoming_received_at' => $a['received'], 'incoming_grid' => $grid]); }
                    catch (InvalidArgumentException $badGrid) { $details = incoming_details(['incoming_received_at' => $a['received'], 'incoming_grid' => '']); }
                    qso_gallery_save($local, $row, $source, true, $details);
                }
                $plan = reply_save($local, $row, wavelog_source(), $source, true, null);
                if ($plan) $plans[] = $plan;
            }
            qso_log_queue_receipt($local, $bridge, $row, $a['kind'], true, $a['received']);
        }
        business_audit($local, 'receipt_bulk', 'qso', '', ['count' => count($accepted), 'ids' => array_slice(array_column($accepted, 'qso_id'), 0, 2000)]);
        $local->commit();
    } catch (Throwable $error) { if ($local->inTransaction()) $local->rollBack(); throw $error; }
    $report['committed'] = true;
    // Write back now when Wavelog is reachable; otherwise the entries wait for the next pull after reconnecting.
    $online = true;
    try {
        $remote = oqrs_db($bridge);
        $lockName = 'qsl-log-' . substr(qso_log_scope($bridge), 0, 48);
        $lock = $local->prepare('SELECT GET_LOCK(?,10)'); $lock->execute([$lockName]);
        if ((int) $lock->fetchColumn() === 1) {
            try { $report['replay'] = qso_log_replay_receipts($local, $remote, $bridge); }
            finally { $local->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]); }
            require_once __DIR__ . '/wavelog-database.php'; wavelog_database_invalidate($bridge);
        }
    } catch (Throwable $error) {
        // Already saved locally; a write-back problem must not turn the import into an error. The queue keeps the entries.
        if (qso_log_is_unreachable($error)) $online = false;
        else { error_log('Bulk receipt write-back deferred: ' . get_class($error)); $report['replay_deferred'] = true; }
    }
    $report['offline'] = !$online;
    foreach (array_unique($plans) as $plan) reply_dispatch_after_response($local, $plan, $online);
    return $report;
}
