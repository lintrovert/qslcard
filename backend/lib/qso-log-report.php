<?php
declare(strict_types=1);
// LogBook statistics and the rows behind the spreadsheet / image exports, both read from the local log
// (authorised stations only, same filters as the log page). DXCC and LoTW come from the stored details: Wavelog's
// COL_DXCC / COL_LOTW_QSL_RCVD, or DXCC / LOTW_QSL_RCVD of an imported ADIF record.
require_once __DIR__ . '/qso-log.php';

const QSO_REPORT_MAX_ROWS = 50000;
const QSO_REPORT_DXCC_SQL = "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(raw,'$.COL_DXCC')),JSON_UNQUOTE(JSON_EXTRACT(raw,'$.adif.DXCC')))";
const QSO_REPORT_LOTW_SQL = "UPPER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(raw,'$.COL_LOTW_QSL_RCVD')),JSON_UNQUOTE(JSON_EXTRACT(raw,'$.adif.LOTW_QSL_RCVD')),''))";

/** Filters from the request (station_id, qso_since, qso_until, keyword) in qso_log_filter() form. */
function qso_report_query(array $get): array {
    $query = [];
    foreach (['station_id', 'qso_since', 'qso_until', 'band', 'mode'] as $key) if (isset($get[$key]) && is_string($get[$key]) && trim($get[$key]) !== '') $query[$key] = trim($get[$key]);
    $keyword = isset($get['keyword']) && is_string($get['keyword']) ? trim($get['keyword']) : '';
    if (strlen($keyword) > 32) throw new InvalidArgumentException('呼号关键词不能超过 32 个字符。');
    return [$query, $keyword];
}

/** Totals, by band / mode / year / month / UTC hour / continent, top DXCC entities and QSL completion. */
function qso_log_stats(PDO $local, array $bridge, array $query, string $keyword = '', ?callable $entities = null): array {
    [$where, $params] = qso_log_filter($bridge, $query, $keyword);
    $from = ' FROM qsl_log_qsos WHERE ' . implode(' AND ', $where);
    $one = static function (string $sql) use ($local, $params) { $s = $local->prepare($sql); $s->execute($params); return $s; };
    $totals = $one('SELECT COUNT(*) qsos,COUNT(DISTINCT call_sign) calls,MIN(time_on) first,MAX(time_on) last,'
        . "SUM(qsl_sent='Y') paper_sent,SUM(qsl_rcvd IN ('Y','V')) paper_rcvd,SUM(eqsl_rcvd='Y') eqsl_rcvd,"
        . 'SUM(' . QSO_REPORT_LOTW_SQL . "='Y') lotw_rcvd,SUM(qsl_rcvd IN ('Y','V') OR eqsl_rcvd='Y' OR " . QSO_REPORT_LOTW_SQL . "='Y') confirmed,"
        . "SUM(origin='local' AND remote_id IS NULL) local_only" . $from)->fetch(PDO::FETCH_ASSOC);
    foreach ($totals as $key => $value) if (!in_array($key, ['first', 'last'], true)) $totals[$key] = (int) $value;
    $group = static function (string $expr, string $order = 'n DESC', int $limit = 0) use ($one, $from): array {
        $rows = $one("SELECT $expr k,COUNT(*) n$from GROUP BY k ORDER BY $order" . ($limit ? " LIMIT $limit" : ''))->fetchAll(PDO::FETCH_NUM);
        return array_map(static fn($r) => ['key' => (string) $r[0], 'count' => (int) $r[1]], $rows);
    };
    $bands = $group('band');
    $modes = $group("COALESCE(NULLIF(submode,''),mode)", 'n DESC', 30);
    $years = $group('YEAR(time_on)', 'k');
    $months = array_slice($group("DATE_FORMAT(time_on,'%Y-%m')", 'k DESC', 24), 0, 24);
    $hours = $group('HOUR(time_on)', 'k');
    $dxcc = $one('SELECT ' . QSO_REPORT_DXCC_SQL . " k,COUNT(*) n,SUM(qsl_rcvd IN ('Y','V') OR eqsl_rcvd='Y' OR " . QSO_REPORT_LOTW_SQL . "='Y') c$from GROUP BY k ORDER BY n DESC")->fetchAll(PDO::FETCH_NUM);
    $names = [];
    if ($entities) { try { foreach ($entities() as $e) $names[$e['adif']] = $e; } catch (Throwable $ignored) { /* entity names are optional */ } }
    $entityRows = []; $continents = []; $worked = 0; $confirmedEntities = 0;
    foreach ($dxcc as [$adif, $count, $confirmed]) {
        $adif = filter_var($adif, FILTER_VALIDATE_INT);
        if ($adif === false || $adif <= 0) continue;
        $worked++; if ((int) $confirmed > 0) $confirmedEntities++;
        $entity = $names[$adif] ?? null;
        if ($entity && $entity['cont'] !== '') $continents[$entity['cont']] = ($continents[$entity['cont']] ?? 0) + (int) $count;
        if (count($entityRows) < 20) $entityRows[] = ['adif' => $adif, 'name' => $entity['name'] ?? '', 'prefix' => $entity['prefix'] ?? '', 'count' => (int) $count, 'confirmed' => (int) $confirmed];
    }
    arsort($continents);
    return ['totals' => $totals + ['dxcc_worked' => $worked, 'dxcc_confirmed' => $confirmedEntities], 'bands' => $bands, 'modes' => $modes, 'years' => $years, 'months' => array_reverse($months),
        'hours' => $hours, 'dxcc' => $entityRows, 'continents' => array_map(static fn($k, $n) => ['key' => $k, 'count' => $n], array_keys($continents), array_values($continents))];
}

/** One page of rows for the exports: the shown columns plus details from the stored record. */
function qso_log_rows(PDO $local, array $bridge, array $query, string $keyword, int $offset, int $limit): array {
    $offset = max(0, min(QSO_REPORT_MAX_ROWS, $offset)); $limit = max(1, min(5000, $limit, QSO_REPORT_MAX_ROWS - $offset));
    [$where, $params] = qso_log_filter($bridge, $query, $keyword);
    $from = ' FROM qsl_log_qsos WHERE ' . implode(' AND ', $where);
    $s = $local->prepare('SELECT COUNT(*)' . $from); $s->execute($params); $total = (int) $s->fetchColumn();
    $s = $local->prepare('SELECT id,remote_id,station_id,call_sign,time_on,band,mode,submode,freq_hz,freq_rx_hz,rst_sent,rst_rcvd,gridsquare,qsl_sent,qsl_rcvd,qsl_rcvd_date,eqsl_rcvd,sync_state,raw'
        . $from . " ORDER BY time_on DESC,id DESC LIMIT $limit OFFSET $offset");
    $s->execute($params);
    $rows = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $raw = json_decode((string) $r['raw'], true) ?: [];
        $adif = isset($raw['adif']) && is_array($raw['adif']) ? $raw['adif'] : null;
        $detail = static fn(string $col, string $name) => trim((string) ($adif !== null ? ($adif[$name] ?? '') : ($raw[$col] ?? '')));
        $rows[] = ['ref' => $r['remote_id'] !== null ? 'r' . $r['remote_id'] : 'l' . $r['id'], 'station_id' => (int) $r['station_id'],
            'station_call' => $detail('COL_STATION_CALLSIGN', 'STATION_CALLSIGN'), 'call' => $r['call_sign'], 'time_on' => substr($r['time_on'], 0, 16),
            'band' => $r['band'], 'mode' => $r['submode'] !== '' ? $r['submode'] : $r['mode'], 'freq_hz' => $r['freq_hz'] !== null ? (int) $r['freq_hz'] : null,
            'rst_sent' => $r['rst_sent'], 'rst_rcvd' => $r['rst_rcvd'], 'gridsquare' => $r['gridsquare'], 'name' => $detail('COL_NAME', 'NAME'), 'qth' => $detail('COL_QTH', 'QTH'),
            'country' => $detail('COL_COUNTRY', 'COUNTRY'), 'dxcc' => $detail('COL_DXCC', 'DXCC'), 'tx_pwr' => $detail('COL_TX_PWR', 'TX_PWR'), 'comment' => $detail('COL_COMMENT', 'COMMENT'),
            'qsl_sent' => $r['qsl_sent'], 'qsl_rcvd' => $r['qsl_rcvd'], 'qsl_rcvd_date' => $r['qsl_rcvd_date'] ? substr($r['qsl_rcvd_date'], 0, 10) : '',
            'eqsl_rcvd' => $r['eqsl_rcvd'], 'lotw_rcvd' => strtoupper($detail('COL_LOTW_QSL_RCVD', 'LOTW_QSL_RCVD')), 'pending' => $r['remote_id'] === null];
    }
    return ['rows' => $rows, 'total' => min($total, QSO_REPORT_MAX_ROWS), 'all' => $total, 'offset' => $offset, 'has_more' => $offset + count($rows) < min($total, QSO_REPORT_MAX_ROWS)];
}
