<?php
declare(strict_types=1);
// Bulk creation of shipping records (qsl_cards): from QSOs selected on the log page, or from a CSV file.
// Always preview first; commit writes every valid row in one transaction with batched statements
// (a few queries per import, not per row). Duplicates are skipped, never overwritten.
require_once __DIR__ . '/csv.php';
require_once __DIR__ . '/qso-gallery.php';
require_once __DIR__ . '/oqrs.php';
require_once __DIR__ . '/wavelog-receipt.php';
require_once __DIR__ . '/tracking.php';

const CARD_BULK_CSV_ALIASES = [
    'call_sign' => ['呼号', 'call', 'callsign'],
    'sent_date' => ['寄出日期', 'date', 'sent'],
    'address' => ['寄送地址', '地址', 'via', 'route'],
    'return_address' => ['回邮地址', 'return'],
    'visitor_message' => ['留言', '备注', 'note', 'notes', 'message', 'comment'],
    'qso_id' => ['QSO编号', 'wavelog_qso_id', 'qsoid'],
    'carrier' => ['承运商', '快递公司', '物流公司'],
    'tracking_no' => ['运单号', '快递单号', '条码', '平信条码', 'tracking', 'trackingnumber'],
];

/** Rows from an uploaded CSV, in the item shape card_bulk_create() takes. */
function card_bulk_csv_items(string $bytes): array {
    $csv = csv_read($bytes, CARD_BULK_CSV_ALIASES, ['call_sign', 'sent_date', 'address']);
    return array_map(static fn($r) => ['line' => $r['line']] + $r['values'], $csv['rows']);
}

/** QSO id => [call_sign, payload] from the page cache, filling gaps from the local full log mirror. */
function card_bulk_qsos(PDO $pdo, array $ids, ?array $bridge): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($id) => $id > 0)));
    if (!$ids) return [];
    $source = wavelog_source(); $found = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $s = $pdo->prepare('SELECT qso_id,call_sign FROM wavelog_qsos WHERE source=? AND qso_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $s->execute(array_merge([$source], $chunk));
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $row) $found[(int) $row['qso_id']] = ['call_sign' => strtoupper($row['call_sign']), 'payload' => null];
    }
    $missing = array_values(array_diff($ids, array_keys($found)));
    if ($missing && $bridge && !empty($bridge['enabled'])) {
        require_once __DIR__ . '/qso-log.php';
        try { $stations = qso_log_stations($bridge); $remoteSource = receipt_source($bridge); } catch (Throwable $e) { return $found; }
        foreach (array_chunk($missing, 500) as $chunk) {
            $s = $pdo->prepare("SELECT remote_id,call_sign,time_on,band,mode,submode,gridsquare,freq_hz,freq_rx_hz,station_id FROM qsl_log_qsos WHERE source=? AND sync_state<>'remote_deleted' AND remote_id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ') AND station_id IN (' . implode(',', array_fill(0, count($stations), '?')) . ')');
            $s->execute(array_merge([$remoteSource], $chunk, $stations));
            foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $m) {
                $payload = ['id' => (int) $m['remote_id'], 'call' => $m['call_sign'], 'qso_date' => $m['time_on'], 'band' => $m['band'], 'mode' => $m['mode'], 'submode' => $m['submode'], 'gridsquare' => $m['gridsquare'], 'frequency_hz' => $m['freq_hz'] === null ? null : (int) $m['freq_hz'], 'frequency_rx_hz' => $m['freq_rx_hz'] === null ? null : (int) $m['freq_rx_hz'], 'station_id' => (int) $m['station_id']];
                $found[(int) $m['remote_id']] = ['call_sign' => strtoupper($m['call_sign']), 'payload' => $payload];
            }
        }
    }
    return $found;
}

/**
 * @param array<int,array> $items each: line, call_sign, sent_date, address, [return_address], [visitor_message], [qso_id]
 * Duplicate rules: a QSO already linked to a record; otherwise the same call sign + sent date + address
 * as an existing record or an earlier row of the same import.
 */
function card_bulk_create(PDO $pdo, array $items, bool $commit, ?array $bridge = null): array {
    $report = ['parsed' => count($items), 'new' => 0, 'duplicates' => 0, 'invalid' => 0, 'problems' => [], 'committed' => false, 'created' => []];
    if (count($items) > 2000) throw new InvalidArgumentException('一次最多导入 2000 条。');
    $source = wavelog_source();
    $valid = [];
    foreach ($items as $index => $item) {
        $line = (int) ($item['line'] ?? $index + 1);
        try {
            $call = csv_call((string) ($item['call_sign'] ?? ''));
            $sent = csv_date((string) ($item['sent_date'] ?? ''), '寄出日期');
            if ($sent === null) throw new InvalidArgumentException('缺少寄出日期');
            if ($sent > gmdate('Y-m-d', time() + 86400)) throw new InvalidArgumentException('寄出日期不能晚于今天');
            $address = trim((string) ($item['address'] ?? ''));
            if ($address === '') throw new InvalidArgumentException('缺少寄送地址');
            if (mb_strlen($address) > 2000) throw new InvalidArgumentException('寄送地址过长');
            $return = trim((string) ($item['return_address'] ?? ''));
            if (mb_strlen($return) > 2000) throw new InvalidArgumentException('回邮地址过长');
            $message = trim((string) ($item['visitor_message'] ?? ''));
            if (mb_strlen($message) > 2000) throw new InvalidArgumentException('留言过长');
            $qso = trim((string) ($item['qso_id'] ?? ''));
            if ($qso !== '' && !preg_match('/^[1-9][0-9]{0,18}$/D', $qso)) throw new InvalidArgumentException('QSO 编号无效');
            // Tracking (optional): carrier by name, or detected from the number; ordinary letter when neither is given.
            $tracking = null; $carrierText = trim((string) ($item['carrier'] ?? '')); $number = trim((string) ($item['tracking_no'] ?? ''));
            if ($carrierText !== '' || $number !== '' || array_key_exists('carrier', $item) || array_key_exists('tracking_no', $item)) {
                $code = '';
                if ($carrierText !== '' && ($code = tracking_carrier_lookup($carrierText)) === null) throw new InvalidArgumentException('不认识的承运商：' . mb_substr($carrierText, 0, 20));
                if ($code === 'other') throw new InvalidArgumentException('“其他”承运商需要查询链接，请在记录中单独填写');
                $tracking = tracking_input(['carrier' => $code ?? '', 'tracking_no' => $number]);
            }
            $valid[] = ['line' => $line, 'call_sign' => $call, 'sent_date' => $sent, 'address' => $address, 'return_address' => $return, 'visitor_message' => $message, 'qso_id' => $qso === '' ? null : (int) $qso, 'tracking' => $tracking];
        } catch (InvalidArgumentException $error) {
            $report['invalid']++; $report['problems'][] = ['record' => $line, 'call' => mb_substr((string) ($item['call_sign'] ?? ''), 0, 32), 'reason' => $error->getMessage()];
        }
    }
    $qsoIds = array_values(array_filter(array_column($valid, 'qso_id')));
    if ($qsoIds && isset($GLOBALS['integration_ready']) && !$GLOBALS['integration_ready']) throw new InvalidArgumentException('尚未配置 Wavelog，无法关联 QSO。');
    $qsos = card_bulk_qsos($pdo, $qsoIds, $bridge);
    $linked = [];
    foreach (array_chunk($qsoIds, 500) as $chunk) {
        $s = $pdo->prepare('SELECT qso_id FROM qsl_wavelog_links WHERE source=? AND qso_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $s->execute(array_merge([$source], $chunk)); foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $id) $linked[(int) $id] = true;
    }
    $existing = [];
    $plain = array_values(array_unique(array_column(array_filter($valid, static fn($v) => $v['qso_id'] === null), 'call_sign')));
    foreach (array_chunk($plain, 500) as $chunk) {
        $s = $pdo->prepare('SELECT call_sign,sent_date,address FROM qsl_cards WHERE call_sign IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $s->execute($chunk); foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $c) $existing[$c['call_sign'] . '|' . $c['sent_date'] . '|' . trim($c['address'])] = true;
    }
    $accepted = []; $seenQso = []; $seenKey = [];
    foreach ($valid as $row) {
        $reason = null; $dup = false;
        if ($row['qso_id'] !== null) {
            $q = $qsos[$row['qso_id']] ?? null;
            if (!$q) $reason = '找不到这条 QSO（请先在 Wavelog 日志页查询或拉取日志）';
            elseif ($q['call_sign'] !== $row['call_sign']) $reason = 'QSO 呼号不匹配（日志中为 ' . $q['call_sign'] . '）';
            elseif (isset($linked[$row['qso_id']]) || isset($seenQso[$row['qso_id']])) { $dup = true; $reason = '该 QSO 已有寄送记录'; }
        } else {
            $key = $row['call_sign'] . '|' . $row['sent_date'] . '|' . $row['address'];
            if (isset($existing[$key]) || isset($seenKey[$key])) { $dup = true; $reason = '已有相同呼号、寄出日期和地址的记录'; }
            $seenKey[$key] = true;
        }
        if ($reason !== null) {
            $dup ? $report['duplicates']++ : $report['invalid']++;
            $report['problems'][] = ['record' => $row['line'], 'call' => $row['call_sign'], 'reason' => $reason];
            continue;
        }
        if ($row['qso_id'] !== null) $seenQso[$row['qso_id']] = true;
        $accepted[] = $row;
    }
    usort($report['problems'], static fn($a, $b) => $a['record'] <=> $b['record']);
    $report['problems'] = array_slice($report['problems'], 0, 200);
    $report['new'] = count($accepted);
    if (!$commit || !$accepted) return $report;

    $pdo->beginTransaction();
    try {
        // Record numbers and public tokens: generated in PHP, collisions checked with one query per chunk.
        $prefix = 'QSL-' . date('Ymd') . '-';
        $numbers = [];
        while (count($numbers) < count($accepted)) {
            $batch = [];
            while (count($batch) + count($numbers) < count($accepted)) { $n = $prefix . strtoupper(bin2hex(random_bytes(4))); if (!isset($numbers[$n])) $batch[$n] = true; }
            $s = $pdo->prepare('SELECT record_no FROM qsl_cards WHERE record_no IN (' . implode(',', array_fill(0, count($batch), '?')) . ')');
            $s->execute(array_keys($batch)); foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $taken) unset($batch[$taken]);
            $numbers += $batch;
        }
        $numbers = array_keys($numbers);
        foreach ($accepted as $i => &$row) { $row['record_no'] = $numbers[$i]; $row['token'] = bin2hex(random_bytes(16)); }
        unset($row);
        foreach (array_chunk($accepted, 200) as $chunk) {
            $params = [];
            foreach ($chunk as $row) array_push($params, $row['record_no'], $row['call_sign'], $row['sent_date'], $row['address'], $row['return_address'], $row['visitor_message'], $row['token']);
            $pdo->prepare("INSERT INTO qsl_cards (record_no,call_sign,sent_date,address,received_date,return_address,incoming_card_received,visitor_message,status,public_token) VALUES "
                . implode(',', array_fill(0, count($chunk), "(?,?,?,?,NULL,?,0,?,'sent',?)")))->execute($params);
        }
        $ids = [];
        foreach (array_chunk($numbers, 500) as $chunk) {
            $s = $pdo->prepare('SELECT record_no,id FROM qsl_cards WHERE record_no IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $s->execute($chunk); $ids += array_map('intval', $s->fetchAll(PDO::FETCH_KEY_PAIR));
        }
        $links = array_values(array_filter($accepted, static fn($r) => $r['qso_id'] !== null));
        if ($links) {
            // QSOs known only from the local log are added to the page cache first (the link table references it).
            $cache = array_values(array_filter($links, static fn($r) => $qsos[$r['qso_id']]['payload'] !== null));
            foreach (array_chunk($cache, 200) as $chunk) {
                $params = []; foreach ($chunk as $r) array_push($params, $source, $r['qso_id'], $r['call_sign'], json_encode($qsos[$r['qso_id']]['payload'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                $pdo->prepare('INSERT IGNORE INTO wavelog_qsos (source,qso_id,call_sign,payload) VALUES ' . implode(',', array_fill(0, count($chunk), '(?,?,?,?)')))->execute($params);
            }
            foreach (array_chunk($links, 200) as $chunk) {
                $params = []; foreach ($chunk as $r) array_push($params, $ids[$r['record_no']], $source, $r['qso_id']);
                try { $pdo->prepare('INSERT INTO qsl_wavelog_links (card_id,source,qso_id) VALUES ' . implode(',', array_fill(0, count($chunk), '(?,?,?)')))->execute($params); }
                catch (PDOException $error) { if ($error->getCode() === '23000') throw new InvalidArgumentException('部分 QSO 刚刚被其他操作关联了寄送记录，请重新预览。'); throw $error; }
            }
            // Receipts and images saved for these QSOs before the record existed move onto the new record.
            $qids = array_column($links, 'qso_id');
            $s = $pdo->prepare('SELECT qso_id FROM qsl_qso_receipts WHERE source=? AND qso_id IN (' . implode(',', array_fill(0, count($qids), '?')) . ')');
            $s->execute(array_merge([$source], $qids)); $withReceipt = array_flip(array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN)));
            foreach ($links as $r) if (isset($withReceipt[$r['qso_id']])) qso_gallery_adopt($pdo, $source, $r['qso_id'], $ids[$r['record_no']], $r['call_sign']);
        }
        $withTracking = array_values(array_filter($accepted, static fn($r) => $r['tracking'] !== null));
        foreach (array_chunk($withTracking, 200) as $chunk) {
            $params = []; foreach ($chunk as $r) array_push($params, $ids[$r['record_no']], $r['tracking']['carrier'], $r['tracking']['tracking_no']);
            $pdo->prepare("INSERT INTO qsl_card_tracking (card_id,carrier,tracking_no,status,status_source,status_at) VALUES " . implode(',', array_fill(0, count($chunk), "(?,?,?,'in_transit','manual',UTC_TIMESTAMP())")))->execute($params);
        }
        $created = array_map(static fn($r) => ['id' => $ids[$r['record_no']], 'record_no' => $r['record_no'], 'call_sign' => $r['call_sign']], $accepted);
        business_audit($pdo, 'card_bulk_create', 'card', '', ['count' => count($created), 'ids' => array_slice(array_column($created, 'id'), 0, 2000)]);
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    $report['committed'] = true; $report['created'] = $created;
    return $report;
}
