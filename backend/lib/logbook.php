<?php
declare(strict_types=1);
// LogBook: this site's QSO log (qsl_log_qsos), the account's only copy. Each QSO belongs to one of the account's
// stations (stations.php) and has a QSO number (qso_id) unique within the account's log; cards, requests, receipts and
// eQSL proofs refer to a QSO by (log key, qso_id). Every detail is kept as ADIF fields in `raw` ({"adif": {...}}); the
// columns hold what lists, filters and maps need and always agree with `raw`.
require_once __DIR__ . '/stations.php';
require_once __DIR__ . '/adif.php';
require_once __DIR__ . '/business-audit.php';

const LOGBOOK_COLUMNS = ['station_id', 'call_sign', 'time_on', 'band', 'mode', 'submode', 'freq_hz', 'freq_rx_hz', 'rst_sent', 'rst_rcvd', 'gridsquare',
    'qsl_sent', 'qsl_sent_date', 'qsl_rcvd', 'qsl_rcvd_date', 'eqsl_rcvd', 'eqsl_rcvd_date'];
const LOGBOOK_DUP_SECONDS = 3000;   // same station, call, band and mode within 50 minutes: the same QSO
const LOGBOOK_TEXT = ['name' => ['NAME', 64], 'qth' => ['QTH', 64], 'comment' => ['COMMENT', 255], 'notes' => ['NOTES', 1000]];
// further ADIF fields of the editor: [longest, what a value must look like]
const LOGBOOK_EXTRA = [
    'PROP_MODE' => [10, '/^[A-Z0-9]+$/'], 'SAT_NAME' => [30, '/^[A-Z0-9 .\/()_-]+$/'], 'SAT_MODE' => [10, '/^[A-Z0-9\/]+$/'],
    'STATE' => [20, '/^[A-Z0-9 -]+$/'], 'CNTY' => [60, '/^[^<>]+$/u'], 'CQZ' => [2, '/^([1-9]|[1-3]\d|40)$/'], 'ITUZ' => [2, '/^([1-9]|[1-8]\d|90)$/'],
    'IOTA' => [6, '/^(AF|AN|AS|EU|NA|OC|SA)-\d{3}$/'], 'SOTA_REF' => [12, '/^[A-Z0-9]{1,8}\/[A-Z0-9]{2}-\d{3}$/'], 'POTA_REF' => [120, '/^[A-Z0-9]{1,4}-\d{4,5}(@[A-Z0-9-]+)?(,[A-Z0-9]{1,4}-\d{4,5}(@[A-Z0-9-]+)?)*$/'], 'WWFF_REF' => [12, '/^[A-Z0-9]{1,4}FF-\d{4}$/'],
    'SIG' => [30, '/^[^<>]+$/u'], 'SIG_INFO' => [60, '/^[^<>]+$/u'], 'DARC_DOK' => [20, '/^[A-Z0-9,-]+$/'], 'OPERATOR' => [32, '/^[A-Z0-9\/]+$/'],
    'CONTEST_ID' => [40, '/^[A-Z0-9 _.\/-]+$/'], 'STX' => [6, '/^\d+$/'], 'SRX' => [6, '/^\d+$/'], 'STX_STRING' => [40, '/^[^<>]+$/u'], 'SRX_STRING' => [40, '/^[^<>]+$/u'],
    'MY_IOTA' => [6, '/^(AF|AN|AS|EU|NA|OC|SA)-\d{3}$/'], 'MY_SOTA_REF' => [12, '/^[A-Z0-9]{1,8}\/[A-Z0-9]{2}-\d{3}$/'], 'MY_POTA_REF' => [120, '/^[A-Z0-9]{1,4}-\d{4,5}(@[A-Z0-9-]+)?(,[A-Z0-9]{1,4}-\d{4,5}(@[A-Z0-9-]+)?)*$/'], 'MY_WWFF_REF' => [12, '/^[A-Z0-9]{1,4}FF-\d{4}$/'],
];
const LOGBOOK_EDIT_KEYS = ['station_id', 'call', 'time_on', 'band', 'freq_hz', 'freq_rx_hz', 'mode', 'submode', 'rst_sent', 'rst_rcvd', 'gridsquare', 'tx_pwr', 'dxcc', 'name', 'qth', 'comment', 'notes'];

/** Whether the signed-in account may use the log (members: the system administrator's 通联日志 permission). */
function logbook_allowed(): bool
{
    return empty($GLOBALS['platform_tenant']) || !empty(platform_permissions($GLOBALS['platform_tenant'])['log']);
}

/** A stored row with numbers as numbers and the ADIF details decoded. */
function logbook_row(array $r): array
{
    $raw = json_decode((string) ($r['raw'] ?? ''), true);
    $out = ['qso_id' => (int) $r['qso_id'], 'station_id' => (int) $r['station_id']];
    foreach (LOGBOOK_COLUMNS as $c) if ($c !== 'station_id') $out[$c] = $r[$c] ?? null;
    foreach (['freq_hz', 'freq_rx_hz'] as $c) $out[$c] = $out[$c] !== null ? (int) $out[$c] : null;
    foreach (['call_sign', 'band', 'mode', 'submode', 'rst_sent', 'rst_rcvd', 'gridsquare', 'qsl_sent', 'qsl_rcvd', 'eqsl_rcvd'] as $c) $out[$c] = (string) $out[$c];
    $out['adif'] = is_array($raw['adif'] ?? null) ? $raw['adif'] : [];
    return $out;
}

/** The mode as shown and matched: the submode when there is one (FT4 rather than MFSK). */
function logbook_mode(array $q): string { return strtoupper(($q['submode'] ?? '') !== '' ? $q['submode'] : (string) $q['mode']); }

/** One QSO by number (null when there is none). */
function logbook_qso(PDO $pdo, int $qsoId, bool $lock = false): ?array
{
    $s = $pdo->prepare('SELECT * FROM qsl_log_qsos WHERE source=? AND qso_id=?' . ($lock ? ' FOR UPDATE' : '')); $s->execute([qso_log_key($pdo), $qsoId]);
    $row = $s->fetch(PDO::FETCH_ASSOC);
    return $row ? logbook_row($row) : null;
}

/** QSOs of a call sign and/or with the given numbers, newest first: qso_id => row. */
function logbook_rows(PDO $pdo, ?string $call, array $ids = [], int $limit = 300): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($id) => $id > 0)));
    if ($call === null && !$ids) return [];
    $or = [];
    $params = [qso_log_key($pdo)];
    if ($call !== null) { $or[] = 'call_sign=?'; $params[] = strtoupper($call); }
    if ($ids) { $or[] = 'qso_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'; $params = array_merge($params, $ids); }
    $s = $pdo->prepare('SELECT * FROM qsl_log_qsos WHERE source=? AND (' . implode(' OR ', $or) . ') ORDER BY time_on DESC,qso_id DESC LIMIT ' . max(1, min(5000, $limit)));
    $s->execute($params); $rows = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $row) $rows[(int) $row['qso_id']] = logbook_row($row);
    return $rows;
}

/**
 * WHERE parts and parameters for the log views: the account's log, optionally some stations (station_id: id or list),
 * UTC time range (qso_since / qso_until: YYYY-MM-DD or YYYY-MM-DD HH:mm, until inclusive), band, mode and a call-sign
 * keyword. Column names may be prefixed ($alias).
 */
function logbook_filter(PDO $pdo, array $query, string $keyword = '', string $alias = ''): array
{
    $a = $alias !== '' ? $alias . '.' : '';
    $where = [$a . 'source=?']; $params = [qso_log_key($pdo)];
    if (isset($query['station_id']) && trim((string) $query['station_id']) !== '') {
        $requested = array_map('intval', preg_split('/[\s,]+/', trim((string) $query['station_id']), -1, PREG_SPLIT_NO_EMPTY));
        if (!$requested || array_diff($requested, station_ids($pdo))) throw new InvalidArgumentException('请求的台站不存在。');
        $where[] = $a . 'station_id IN (' . implode(',', array_fill(0, count($requested), '?')) . ')'; $params = array_merge($params, $requested);
    }
    foreach (['qso_since' => '>=', 'qso_until' => '<'] as $key => $op) {
        if (!isset($query[$key]) || $query[$key] === '') continue;
        $value = str_replace('T', ' ', (string) $query[$key]);
        if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}( [0-9]{2}:[0-9]{2})?$/D', $value)) throw new InvalidArgumentException('通联时间格式应为 YYYY-MM-DD 或 YYYY-MM-DD HH:mm。');
        $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        if ($key === 'qso_until') $date = $date->modify(strlen($value) === 16 ? '+1 minute' : '+1 day');
        $where[] = $a . "time_on $op ?"; $params[] = $date->format('Y-m-d H:i:s');
    }
    if (isset($query['band']) && $query['band'] !== '') { $where[] = $a . 'band=?'; $params[] = $query['band']; }
    if (isset($query['mode']) && $query['mode'] !== '') { $where[] = '(' . $a . 'mode=? OR ' . $a . 'submode=?)'; $params[] = $query['mode']; $params[] = $query['mode']; }
    $keyword = $keyword !== '' ? $keyword : trim((string) ($query['callsign'] ?? ''));
    if ($keyword !== '') { $where[] = $a . "call_sign LIKE ? ESCAPE '!'"; $params[] = '%' . strtr(strtoupper($keyword), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%'; }
    return [$where, $params];
}

/** One page of the log (newest first) for LogBook and its views; $resource 'confirmation' = paper cards received only. */
function logbook_page(PDO $pdo, string $resource, array $query, string $keyword = ''): array
{
    if (!in_array($resource, ['qso', 'confirmation'], true)) throw new InvalidArgumentException('不支持的日志类型。');
    [$where, $params] = logbook_filter($pdo, $query, $keyword);
    if ($resource === 'confirmation') $where[] = "qsl_rcvd IN ('Y','V')";
    $page = max(1, min(100000, (int) ($query['page'] ?? 1))); $perPage = max(1, min(100, (int) ($query['per_page'] ?? 25))); $offset = ($page - 1) * $perPage;
    $from = ' FROM qsl_log_qsos WHERE ' . implode(' AND ', $where);
    $s = $pdo->prepare('SELECT COUNT(*)' . $from); $s->execute($params); $total = (int) $s->fetchColumn();
    $s = $pdo->prepare('SELECT qso_id AS id,station_id,time_on AS qso_date,call_sign AS `call`,freq_hz AS frequency_hz,freq_rx_hz AS frequency_rx_hz,band,mode,submode,rst_sent,rst_rcvd,gridsquare,qsl_rcvd_date AS confirmation_date'
        . $from . ' ORDER BY time_on DESC,qso_id DESC LIMIT ' . $perPage . ' OFFSET ' . $offset);
    $s->execute($params); $rows = $s->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $row['id'] = (int) $row['id']; $row['station_id'] = (int) $row['station_id'];
        foreach (['frequency_hz', 'frequency_rx_hz'] as $c) $row[$c] = $row[$c] !== null ? (int) $row[$c] : null;
        if ($resource === 'confirmation') { $row['qso_id'] = $row['id']; $row['type'] = 'qsl'; } else unset($row['confirmation_date']);
    }
    unset($row);
    return ['data' => $rows, 'meta' => ['page' => $page, 'per_page' => $perPage, 'count' => count($rows), 'total' => $total, 'total_pages' => (int) ceil($total / $perPage), 'has_more' => $offset + $perPage < $total]];
}

/** Size of the log: QSOs, stations with QSOs, newest QSO time. */
function logbook_status(PDO $pdo): array
{
    $s = $pdo->prepare('SELECT COUNT(*),COUNT(DISTINCT station_id),MAX(time_on) FROM qsl_log_qsos WHERE source=?'); $s->execute([qso_log_key($pdo)]);
    [$total, $stations, $latest] = $s->fetch(PDO::FETCH_NUM);
    return ['total' => (int) $total, 'stations_used' => (int) $stations, 'latest' => $latest];
}

/** Receipt marks shown in the log for the given QSOs: paper / eQSL received, and whether this site holds an image of each. */
function logbook_indicators(PDO $pdo, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($id) => $id > 0)));
    if (!$ids) return [];
    $key = qso_log_key($pdo); $marks = implode(',', array_fill(0, count($ids), '?'));
    // the log key is bound in each part rather than compared table to table: tables made by different releases may carry
    // different collations (the server's default where a table names none), and MySQL / MariaDB refuse to compare those
    $s = $pdo->prepare("SELECT q.qso_id,q.qsl_rcvd,q.eqsl_rcvd,
        (EXISTS(SELECT 1 FROM qsl_card_qsos l JOIN qsl_card_images i ON i.card_id=l.card_id WHERE l.source=? AND l.qso_id=q.qso_id)
         OR EXISTS(SELECT 1 FROM qsl_qso_receipts r JOIN qsl_qso_images i ON i.receipt_id=r.id WHERE r.source=? AND r.qso_id=q.qso_id)) AS paper_image,
        EXISTS(SELECT 1 FROM qsl_eqsl_targets t JOIN qsl_eqsl_proofs p ON p.id=t.proof_id WHERE t.source=? AND t.qso_id=q.qso_id AND t.approved_at IS NOT NULL)
         OR EXISTS(SELECT 1 FROM qsl_eqsl_images e WHERE e.source=? AND e.qso_id=q.qso_id) AS eqsl_image
        FROM qsl_log_qsos q WHERE q.source=? AND q.qso_id IN ($marks)");
    $s->execute(array_merge([$key, $key, $key, $key, $key], $ids)); $out = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int) $r['qso_id']] = ['paper_image' => (bool) $r['paper_image'], 'eqsl_image' => (bool) $r['eqsl_image'],
        'paper_received' => in_array($r['qsl_rcvd'], ['Y', 'V'], true), 'eqsl_received' => in_array($r['eqsl_rcvd'], ['Y', 'V'], true), 'errors' => []];
    return $out;
}

/** Shipping record, reply plan or received-card images of a QSO (a QSO with any of these cannot be deleted). */
function logbook_links(PDO $pdo, int $qsoId): array
{
    $key = qso_log_key($pdo); $links = [];
    $s = $pdo->prepare('SELECT card_id FROM qsl_card_qsos WHERE source=? AND qso_id=? LIMIT 1'); $s->execute([$key, $qsoId]);
    if (($card = $s->fetchColumn()) !== false) $links['card_id'] = (int) $card;
    $s = $pdo->prepare('SELECT id FROM qsl_reply_plans WHERE source=? AND qso_id=? LIMIT 1'); $s->execute([$key, $qsoId]);
    if (($plan = $s->fetchColumn()) !== false) $links['plan_id'] = (int) $plan;
    $s = $pdo->prepare('SELECT (SELECT COUNT(*) FROM qsl_qso_images i JOIN qsl_qso_receipts r ON r.id=i.receipt_id WHERE r.source=? AND r.qso_id=?) + (SELECT COUNT(*) FROM qsl_eqsl_images WHERE source=? AND qso_id=?)');
    $s->execute([$key, $qsoId, $key, $qsoId]);
    if (($images = (int) $s->fetchColumn()) > 0) $links['images'] = $images;
    return $links;
}

/** A QSO as a card record keeps it (qsl_qso_snapshots.payload): the LogBook row shape. */
function card_qso_payload(array $q): array
{
    return ['id' => (int) $q['qso_id'], 'station_id' => (int) $q['station_id'], 'qso_date' => $q['time_on'], 'call' => $q['call_sign'], 'frequency_hz' => $q['freq_hz'],
        'frequency_rx_hz' => $q['freq_rx_hz'], 'band' => $q['band'], 'mode' => $q['mode'], 'submode' => $q['submode'], 'rst_sent' => $q['rst_sent'], 'rst_rcvd' => $q['rst_rcvd'], 'gridsquare' => $q['gridsquare']];
}

/** Saves (or refreshes) the snapshots of log QSOs that card records link to. */
function card_qso_snapshot(PDO $pdo, array $qsos): void
{
    $key = qso_log_key($pdo);
    foreach (array_chunk(array_values($qsos), 200) as $chunk) {
        $params = [];
        foreach ($chunk as $q) array_push($params, $key, (int) $q['qso_id'], $q['call_sign'], json_encode(card_qso_payload($q), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $pdo->prepare('INSERT INTO qsl_qso_snapshots (source,qso_id,call_sign,payload) VALUES ' . implode(',', array_fill(0, count($chunk), '(?,?,?,?)'))
            . ' ON DUPLICATE KEY UPDATE call_sign=VALUES(call_sign),payload=VALUES(payload),fetched_at=CURRENT_TIMESTAMP')->execute($params);
    }
}

/** Whether the log already has this QSO (same station, call, band and mode within 50 minutes); its number or null. */
function logbook_match(PDO $pdo, array $q, int $window = LOGBOOK_DUP_SECONDS, ?int $except = null): ?int
{
    $s = $pdo->prepare("SELECT qso_id FROM qsl_log_qsos WHERE source=? AND station_id=? AND call_sign=? AND band=? AND (mode=? OR submode=?) AND time_on BETWEEN DATE_SUB(?, INTERVAL $window SECOND) AND DATE_ADD(?, INTERVAL $window SECOND)"
        . ($except !== null ? ' AND qso_id<>?' : '') . ' LIMIT 1');
    $s->execute(array_merge([qso_log_key($pdo), $q['station_id'], $q['call_sign'], $q['band'], $q['mode'], $q['mode'], $q['time_on'], $q['time_on']], $except !== null ? [$except] : []));
    $id = $s->fetchColumn(); return $id === false ? null : (int) $id;
}

/** The next free QSO number (call inside a transaction; the table lock keeps two writers from taking the same one). */
function logbook_next_number(PDO $pdo): int
{
    $s = $pdo->prepare('SELECT COALESCE(MAX(qso_id),0)+1 FROM qsl_log_qsos WHERE source=? FOR UPDATE'); $s->execute([qso_log_key($pdo)]);
    return (int) $s->fetchColumn();
}

/** Columns + raw + fingerprint for ADIF fields of one station (adif_record_to_local), DXCC filled from the call sign when absent. */
function logbook_from_adif(array $fields, int $stationId): array
{
    $fields = array_change_key_case(array_filter($fields, static fn($v) => $v !== null && $v !== ''), CASE_UPPER);
    if (!isset($fields['DXCC']) && isset($fields['CALL'])) {
        $guess = dxcc_lookup((string) $fields['CALL']);
        if ($guess) { $fields['DXCC'] = (string) $guess['adif']; $fields['CQZ'] ??= (string) $guess['cqz']; $fields['ITUZ'] ??= (string) $guess['ituz']; $fields['CONT'] ??= $guess['cont']; }
    }
    unset($fields['STATION_ID']);
    return adif_record_to_local($fields, $stationId);
}

/** Stores a new QSO (numbered here unless $qsoId is given); returns its number. Runs in the caller's transaction. */
function logbook_insert(PDO $pdo, array $row, ?int $qsoId = null): int
{
    $qsoId ??= logbook_next_number($pdo);
    $columns = array_merge(['source', 'qso_id'], LOGBOOK_COLUMNS, ['raw', 'row_hash']);
    $params = [qso_log_key($pdo), $qsoId];
    foreach (LOGBOOK_COLUMNS as $c) $params[] = $row[$c] ?? (in_array($c, ['freq_hz', 'freq_rx_hz', 'qsl_sent_date', 'qsl_rcvd_date', 'eqsl_rcvd_date'], true) ? null : '');
    array_push($params, $row['raw'], $row['row_hash']);
    $pdo->prepare('INSERT INTO qsl_log_qsos (' . implode(',', $columns) . ') VALUES (' . implode(',', array_fill(0, count($params), '?')) . ')')->execute($params);
    return $qsoId;
}

/** Replaces a QSO's ADIF details (columns follow); returns whether anything changed. Runs in the caller's transaction. */
function logbook_store(PDO $pdo, int $qsoId, array $fields, int $stationId): bool
{
    $row = logbook_from_adif($fields, $stationId);
    $sets = implode(',', array_map(static fn($c) => "$c=?", array_merge(LOGBOOK_COLUMNS, ['raw', 'row_hash'])));
    $params = [];
    foreach (LOGBOOK_COLUMNS as $c) $params[] = $row[$c];
    array_push($params, $row['raw'], $row['row_hash'], qso_log_key($pdo), $qsoId);
    $s = $pdo->prepare("UPDATE qsl_log_qsos SET $sets WHERE source=? AND qso_id=?"); $s->execute($params);
    return $s->rowCount() > 0;
}

/** Sets or clears a receipt (paper | eqsl) on a QSO, with its date (YYYY-MM-DD). Runs in the caller's transaction. */
function logbook_receipt(PDO $pdo, int $qsoId, string $kind, bool $received, string $date): bool
{
    if (!in_array($kind, ['paper', 'eqsl'], true)) throw new InvalidArgumentException('收卡类型无效。');
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
    if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new InvalidArgumentException('收卡日期无效。');
    // one day of slack for stations ahead of UTC (e.g. UTC+8 just after midnight)
    if ($received && $date > gmdate('Y-m-d', time() + 86400)) throw new InvalidArgumentException('收卡日期不能晚于今天。');
    $qso = logbook_qso($pdo, $qsoId, true);
    if (!$qso) throw new InvalidArgumentException('QSO 不存在。');
    [$flag, $day] = $kind === 'paper' ? ['QSL_RCVD', 'QSLRDATE'] : ['EQSL_QSL_RCVD', 'EQSL_QSLRDATE'];
    $fields = $qso['adif'];
    $fields[$flag] = $received ? 'Y' : 'N';
    if ($received) $fields[$day] = str_replace('-', '', $date); else unset($fields[$day]);
    return logbook_store($pdo, $qsoId, $fields, $qso['station_id']);
}

/**
 * Sets ADIF fields on QSOs (number => [FIELD => value; null removes the field]), each QSO in its own transaction, for
 * flags kept for other services (upload and confirmation marks). Returns the numbers of the QSOs that changed; numbers
 * the log does not have are skipped.
 */
function logbook_patch(PDO $pdo, array $changes): array
{
    $changed = [];
    foreach ($changes as $qsoId => $fields) {
        $pdo->beginTransaction();
        try {
            $q = logbook_qso($pdo, (int) $qsoId, true);
            if ($q) {
                $adif = $q['adif'];
                foreach ($fields as $name => $value) { $name = strtoupper((string) $name); if ($value === null) unset($adif[$name]); else $adif[$name] = (string) $value; }
                if ($adif !== $q['adif'] && logbook_store($pdo, (int) $qsoId, $adif, $q['station_id'])) $changed[] = (int) $qsoId;
            }
            $pdo->commit();
        } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    }
    return $changed;
}

/** Editable values of a stored QSO. */
function logbook_edit_values(array $q): array
{
    $a = $q['adif'];
    $f = ['station_id' => $q['station_id'], 'call' => $q['call_sign'], 'time_on' => substr((string) $q['time_on'], 0, 19), 'band' => $q['band'], 'freq_hz' => $q['freq_hz'], 'freq_rx_hz' => $q['freq_rx_hz'],
        'mode' => $q['mode'], 'submode' => $q['submode'], 'rst_sent' => $q['rst_sent'], 'rst_rcvd' => $q['rst_rcvd'], 'gridsquare' => $q['gridsquare'],
        'tx_pwr' => is_numeric($a['TX_PWR'] ?? null) ? (string) (0 + $a['TX_PWR']) : '', 'dxcc' => is_numeric($a['DXCC'] ?? null) ? (int) $a['DXCC'] : null];
    foreach (LOGBOOK_TEXT as $key => [$name]) $f[$key] = trim((string) ($a[$name] ?? ''));
    $f['extra'] = []; foreach (LOGBOOK_EXTRA as $name => $rule) $f['extra'][$name] = trim((string) (is_scalar($a[$name] ?? null) ? $a[$name] : ''));
    return $f;
}

/** The further fields that differ from the stored ones ($keep), checked: [ADIF name => value, '' = removed]. A value already stored is never refused. */
function logbook_extra_changes(array $extra, array $keep): array
{
    $out = [];
    foreach (LOGBOOK_EXTRA as $name => [$max, $rule]) {
        if (!is_scalar($extra[$name] ?? null)) continue;
        $value = trim((string) $extra[$name]); if (!in_array($name, ['CNTY', 'SIG', 'SIG_INFO', 'STX_STRING', 'SRX_STRING'], true)) $value = strtoupper($value);
        if (str_ends_with($name, 'POTA_REF')) $value = preg_replace('/\s*,\s*/', ',', $value);
        $old = trim((string) (is_scalar($keep[$name] ?? null) ? $keep[$name] : '')); if ($value === $old || strcasecmp($value, $old) === 0) continue;
        if ($value !== '' && (mb_strlen($value) > $max || !preg_match($rule . 'D', $value))) throw new InvalidArgumentException('字段内容无效：' . $name);
        $out[$name] = $value;
    }
    return $out;
}

/** Checks the editor's form. Times are UTC "YYYY-MM-DD HH:mm[:ss]", frequencies in MHz; DXCC empty = from the call sign. */
function logbook_edit_input(PDO $pdo, array $in): array
{
    $text = static fn(string $key, int $max) => mb_substr(trim((string) (is_scalar($in[$key] ?? null) ? $in[$key] : '')), 0, $max);
    $call = strtoupper($text('call', 40));
    if (!preg_match('/^[A-Z0-9][A-Z0-9\/]{1,31}$/D', $call)) throw new InvalidArgumentException('呼号无效。');
    $time = str_replace('T', ' ', $text('time_on', 19));
    if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}$/D', $time)) $time .= ':00';
    $stamp = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $time, new DateTimeZone('UTC'));
    if (!$stamp || $stamp->format('Y-m-d H:i:s') !== $time || (int) $stamp->format('Y') < 1900 || $stamp->getTimestamp() > time() + 86400) throw new InvalidArgumentException('通联时间无效或晚于今天（UTC）。');
    $mhz = static function ($value, string $message): ?int {
        $value = trim((string) (is_scalar($value) ? $value : ''));
        if ($value === '') return null;
        if (!is_numeric($value) || (float) $value <= 0 || (float) $value > 300000) throw new InvalidArgumentException($message);
        return (int) round((float) $value * 1000000);
    };
    $freq = $mhz($in['freq_mhz'] ?? '', '频率应为以 MHz 为单位的数值。'); $freqRx = $mhz($in['freq_rx_mhz'] ?? '', '接收频率应为以 MHz 为单位的数值。');
    $band = strtolower($text('band', 10)) ?: ($freq ? adif_band_for_mhz($freq / 1000000) : '');
    if (!in_array($band, array_column(ADIF_BANDS, 0), true)) throw new InvalidArgumentException('请选择波段，或填写频率由系统判断。');
    $mode = strtoupper($text('mode', 20)); $submode = strtoupper($text('submode', 20));
    if (!preg_match('/^[A-Z0-9-]{1,20}$/D', $mode)) throw new InvalidArgumentException('请填写模式（如 SSB、CW、FT8）。');
    if ($submode !== '' && !preg_match('/^[A-Z0-9-]{1,20}$/D', $submode)) throw new InvalidArgumentException('子模式无效。');
    $grid = strtoupper($text('gridsquare', 12));
    if ($grid !== '' && !preg_match('/^[A-R]{2}[0-9]{2}([A-X]{2}([0-9]{2})?)?$/D', $grid)) throw new InvalidArgumentException('网格应为 4、6 或 8 位梅登黑德网格，如 OM89 或 OM89XP。');
    $power = $text('tx_pwr', 12);
    if ($power !== '' && (!is_numeric($power) || (float) $power < 0 || (float) $power > 100000)) throw new InvalidArgumentException('发射功率应为瓦数。');
    $station = (int) (is_scalar($in['station_id'] ?? null) ? $in['station_id'] : 0);
    if (!in_array($station, station_ids($pdo), true)) throw new InvalidArgumentException('请选择台站。');
    $dxcc = $text('dxcc', 4);
    if ($dxcc !== '' && (!ctype_digit($dxcc) || !dxcc_entity((int) $dxcc))) throw new InvalidArgumentException('DXCC 实体无效。');
    $out = ['station_id' => $station, 'call' => $call, 'time_on' => $time, 'band' => $band, 'freq_hz' => $freq, 'freq_rx_hz' => $freqRx, 'mode' => $mode, 'submode' => $submode,
        'rst_sent' => $text('rst_sent', 10), 'rst_rcvd' => $text('rst_rcvd', 10), 'gridsquare' => $grid, 'tx_pwr' => $power === '' ? '' : (string) (0 + $power), 'dxcc' => $dxcc === '' ? null : (int) $dxcc];
    foreach (LOGBOOK_TEXT as $key => [, $max]) $out[$key] = $text($key, $max);
    if (is_array($in['extra'] ?? null)) $out['extra'] = $in['extra'];   // absent: as stored; checked in logbook_extra_changes()
    return $out;
}

/** Form values -> ADIF fields, on top of the details the form does not show ($keep: the QSO's stored fields). */
function logbook_edit_adif(array $q, array $keep = []): array
{
    $mhz = static fn(?int $hz) => $hz ? rtrim(rtrim(sprintf('%.6f', $hz / 1000000), '0'), '.') : '';
    $shown = ['CALL', 'QSO_DATE', 'TIME_ON', 'BAND', 'MODE', 'SUBMODE', 'FREQ', 'FREQ_RX', 'RST_SENT', 'RST_RCVD', 'GRIDSQUARE', 'TX_PWR', 'NAME', 'QTH', 'COMMENT', 'NOTES', 'DXCC'];
    $fields = ['CALL' => $q['call'], 'QSO_DATE' => str_replace('-', '', substr($q['time_on'], 0, 10)), 'TIME_ON' => str_replace(':', '', substr($q['time_on'], 11, 8)),
        'BAND' => $q['band'], 'MODE' => $q['mode'], 'SUBMODE' => $q['submode'], 'FREQ' => $mhz($q['freq_hz']), 'FREQ_RX' => $mhz($q['freq_rx_hz']),
        'RST_SENT' => $q['rst_sent'], 'RST_RCVD' => $q['rst_rcvd'], 'GRIDSQUARE' => $q['gridsquare'], 'TX_PWR' => $q['tx_pwr'], 'DXCC' => $q['dxcc'] !== null ? (string) $q['dxcc'] : ''];
    foreach (LOGBOOK_TEXT as $key => [$name]) $fields[$name] = $q[$key];
    $fields = array_filter($fields, static fn($v) => $v !== '' && $v !== null) + array_diff_key($keep, array_flip($shown));
    // another entity (or none: it follows the call sign): zones and continent follow it too
    if ((string) ($fields['DXCC'] ?? '') !== (string) ($keep['DXCC'] ?? '') || !isset($fields['DXCC'])) {
        unset($fields['CQZ'], $fields['ITUZ'], $fields['CONT']);
        if (isset($fields['DXCC']) && ($entity = dxcc_entity((int) $fields['DXCC']))) {
            $fields['CONT'] = $entity['cont']; if ($entity['cqz']) $fields['CQZ'] = (string) $entity['cqz']; if ($entity['ituz']) $fields['ITUZ'] = (string) $entity['ituz'];
        }
    }
    foreach (logbook_extra_changes($q['extra'] ?? [], $keep) as $name => $value) { if ($value === '') unset($fields[$name]); else $fields[$name] = $value; }
    ksort($fields);
    return $fields;
}

/** Adds a QSO from the editor; returns ['state' => saved, 'id' => number]. */
function logbook_create(PDO $pdo, array $input): array
{
    $q = logbook_edit_input($pdo, $input);
    $row = logbook_from_adif(logbook_edit_adif($q), $q['station_id']);
    $pdo->beginTransaction();
    try {
        if (logbook_match($pdo, $row)) throw new InvalidArgumentException('日志中已有该 QSO（台站、呼号、波段和模式相同，时间相差 50 分钟以内），未重复添加。');
        $id = logbook_insert($pdo, $row);
        business_audit($pdo, 'qso_create', 'qso', (string) $id, ['call_sign' => $q['call']]);
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    return ['state' => 'saved', 'id' => $id];
}

/** Saves the editor for one QSO; returns ['state' => saved | unchanged, 'id' => number]. */
function logbook_update(PDO $pdo, int $qsoId, array $input): array
{
    $q = logbook_edit_input($pdo, $input);
    $pdo->beginTransaction();
    try {
        $old = logbook_qso($pdo, $qsoId, true);
        if (!$old) throw new InvalidArgumentException('未找到该 QSO，可能已被删除，请刷新日志。');
        $before = logbook_edit_values($old);
        // a new call sign with the entity left as it was: the entity follows the call sign
        if ($q['call'] !== $before['call'] && $q['dxcc'] === $before['dxcc']) $q['dxcc'] = null;
        $changed = array_values(array_filter(LOGBOOK_EDIT_KEYS, static fn($k) => $q[$k] !== $before[$k] && !($k === 'dxcc' && $q[$k] === null)));
        if (logbook_extra_changes($q['extra'] ?? [], $old['adif'])) $changed[] = 'extra';
        if (!$changed) { $pdo->rollBack(); return ['state' => 'unchanged', 'id' => $qsoId]; }
        logbook_store($pdo, $qsoId, logbook_edit_adif($q, $old['adif']), $q['station_id']);
        business_audit($pdo, 'qso_edit', 'qso', (string) $qsoId, ['call_sign' => $q['call'], 'fields' => $changed]);
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    return ['state' => 'saved', 'id' => $qsoId];
}

/** Deletes a QSO (refused while a shipping record, reply plan or received-card image belongs to it). */
function logbook_delete(PDO $pdo, int $qsoId): array
{
    $links = logbook_links($pdo, $qsoId);
    if (isset($links['card_id'])) throw new InvalidArgumentException('该 QSO 已有寄送记录，请先删除寄送记录，再删除 QSO。');
    if (isset($links['plan_id'])) throw new InvalidArgumentException('该 QSO 已有回卡安排，请先在卡片寄送中删除回卡安排，再删除 QSO。');
    if (isset($links['images'])) throw new InvalidArgumentException('该 QSO 在本站有收卡图片，请先在「收卡与图片」中删除图片，再删除 QSO。');
    $pdo->beginTransaction();
    try {
        $old = logbook_qso($pdo, $qsoId, true);
        if (!$old) throw new InvalidArgumentException('未找到该 QSO，可能已被删除，请刷新日志。');
        $pdo->prepare('DELETE FROM qsl_log_qsos WHERE source=? AND qso_id=?')->execute([qso_log_key($pdo), $qsoId]);
        business_audit($pdo, 'qso_delete', 'qso', (string) $qsoId, ['call_sign' => $old['call_sign']]);
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    return ['state' => 'deleted', 'id' => $qsoId];
}

/** Checks an ADIF file for one station and, with $commit, adds its new QSOs. Returns counts plus up to 50 problem lines. */
function logbook_import_adif(PDO $pdo, string $adif, int $stationId, bool $commit): array
{
    if (!in_array($stationId, station_ids($pdo), true)) throw new InvalidArgumentException('请选择台站。');
    $parsed = adif_parse($adif);
    $report = ['parsed' => count($parsed['records']), 'new' => 0, 'duplicates' => 0, 'invalid' => 0, 'problems' => []];
    $seen = []; $rows = [];
    foreach ($parsed['records'] as $index => $record) {
        try { $row = logbook_from_adif($record, $stationId); }
        catch (InvalidArgumentException $e) {
            $report['invalid']++;
            if (count($report['problems']) < 50) $report['problems'][] = ['record' => $index + 1, 'call' => mb_substr((string) ($record['CALL'] ?? ''), 0, 32), 'reason' => $e->getMessage()];
            continue;
        }
        $minute = intdiv(strtotime($row['time_on'] . ' UTC'), 60); $key = $row['call_sign'] . '|' . $row['band'] . '|' . $row['mode']; $dup = false;
        foreach ($seen[$key] ?? [] as $m) if (abs($m - $minute) * 60 <= LOGBOOK_DUP_SECONDS) { $dup = true; break; }
        $seen[$key][] = $minute;
        if ($dup || logbook_match($pdo, $row)) { $report['duplicates']++; continue; }
        $report['new']++; $rows[] = $row;
    }
    if ($commit && $rows) {
        $pdo->beginTransaction();
        try { foreach ($rows as $row) logbook_insert($pdo, $row); $pdo->commit(); }
        catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }
    $report['committed'] = $commit;
    return $report;
}
