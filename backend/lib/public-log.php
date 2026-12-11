<?php
declare(strict_types=1);
// Public Log: what visitors may see of an account's log (like Wavelog's public logbook), read from this site's copy of
// the log (qsl_log_qsos, the account's authorised stations only). Open only while the system administrator allows
// public logs (qsl_platform_settings.public_log_allowed) and the account has switched its own on.
// Shown: call signs, UTC date (the time only when the owner allows it), band, mode, RST and QSL state; totals and
// breakdowns; 4-character grid squares for the map. Never names, QTH, comments, notes, e-mail, addresses or the other
// station's full grid.
require_once __DIR__ . '/qso-log-report.php';
require_once __DIR__ . '/qso-map.php';

const PUBLIC_LOG_DEFAULTS = ['enabled' => 0, 'show_time' => 0, 'search_enabled' => 1, 'map_enabled' => 1, 'recent_count' => 25];
const PUBLIC_LOG_PAGE_SIZES = [10, 25, 50];
const PUBLIC_LOG_EQSL_SENT_SQL = "UPPER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(raw,'$.COL_EQSL_QSL_SENT')),JSON_UNQUOTE(JSON_EXTRACT(raw,'$.adif.EQSL_QSL_SENT')),''))";
const PUBLIC_LOG_LOTW_SENT_SQL = "UPPER(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(raw,'$.COL_LOTW_QSL_SENT')),JSON_UNQUOTE(JSON_EXTRACT(raw,'$.adif.LOTW_QSL_SENT')),''))";

/** The system administrator's global switch (off by default). */
function public_log_allowed(): bool
{
    if (function_exists('platform_policy')) return (int) (platform_policy()['public_log_allowed'] ?? 0) === 1;
    // without the platform code (a bare test site) the switch is read from this site's own database
    try { return (int) db()->query('SELECT public_log_allowed FROM qsl_platform_settings WHERE id=1')->fetchColumn() === 1; }
    catch (PDOException $error) { if (in_array($error->getCode(), ['42S02', '42S22'], true)) return false; throw $error; }
}

/** This account's own settings (defaults until saved). */
function public_log_settings(PDO $pdo): array
{
    $row = $pdo->query('SELECT enabled,show_time,search_enabled,map_enabled,recent_count FROM qsl_public_log_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    return array_map('intval', $row ?: PUBLIC_LOG_DEFAULTS);
}

function validate_public_log_settings(array $input): array
{
    $settings = [];
    foreach (['enabled', 'show_time', 'search_enabled', 'map_enabled'] as $key) {
        if (!is_bool($input[$key] ?? null)) throw new InvalidArgumentException('公开日志设置格式不正确。');
        $settings[$key] = (int) $input[$key];
    }
    if (!in_array($input['recent_count'] ?? null, PUBLIC_LOG_PAGE_SIZES, true)) throw new InvalidArgumentException('每页 QSO 数只能是 10、25 或 50。');
    $settings['recent_count'] = $input['recent_count'];
    return $settings;
}

/** Saves the settings; returns the names of the fields that changed. */
function public_log_save(PDO $pdo, array $settings): array
{
    $changed = array_keys(array_diff_assoc($settings, public_log_settings($pdo)));
    if (!$changed) return [];
    $pdo->prepare('INSERT INTO qsl_public_log_settings (id,enabled,show_time,search_enabled,map_enabled,recent_count) VALUES (1,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE enabled=VALUES(enabled),show_time=VALUES(show_time),search_enabled=VALUES(search_enabled),map_enabled=VALUES(map_enabled),recent_count=VALUES(recent_count)')
        ->execute([$settings['enabled'], $settings['show_time'], $settings['search_enabled'], $settings['map_enabled'], $settings['recent_count']]);
    return $changed;
}

/** The account's station call sign: a member's own, or this site's Wavelog call sign. */
function public_log_station(): string
{
    return strtoupper(trim((string) (($GLOBALS['platform_tenant']['callsign'] ?? '') ?: ($GLOBALS['platform_root_config']['wavelog']['callsign'] ?? $GLOBALS['config']['wavelog']['callsign'] ?? ''))));
}

/** Totals and breakdowns (QSOs, call signs, DXCC worked / confirmed, bands, modes, years, months, top entities). */
function public_log_summary(PDO $pdo, array $bridge, ?callable $entities = null): array
{
    $s = qso_log_stats($pdo, $bridge, [], '', $entities);
    $t = $s['totals'];
    return [
        'totals' => ['qsos' => $t['qsos'], 'calls' => $t['calls'], 'confirmed' => $t['confirmed'], 'dxcc_worked' => $t['dxcc_worked'], 'dxcc_confirmed' => $t['dxcc_confirmed'],
            'first' => substr((string) $t['first'], 0, 10), 'last' => substr((string) $t['last'], 0, 10)],
        'bands' => $s['bands'], 'modes' => $s['modes'], 'years' => $s['years'], 'months' => $s['months'], 'continents' => $s['continents'],
        'dxcc' => array_map(static fn($e) => ['name' => $e['name'], 'prefix' => $e['prefix'], 'count' => $e['count'], 'confirmed' => $e['confirmed'] > 0], array_slice($s['dxcc'], 0, 10)),
    ];
}

/** QSL state of a row: [sent, received] for paper, eQSL and LoTW. */
function public_log_qsl(array $row): array
{
    return ['paper' => [$row['qsl_sent'] === 'Y', in_array($row['qsl_rcvd'], ['Y', 'V'], true)], 'eqsl' => [$row['eqsl_sent'] === 'Y', $row['eqsl_rcvd'] === 'Y'],
        'lotw' => [$row['lotw_sent'] === 'Y', $row['lotw_rcvd'] === 'Y']];
}

/** One page of QSOs, newest first. The time of day only when the owner shows it. */
function public_log_recent(PDO $pdo, array $bridge, int $page, int $size, bool $showTime): array
{
    [$where, $params] = qso_log_filter($bridge, []);
    $from = ' FROM qsl_log_qsos WHERE ' . implode(' AND ', $where);
    $s = $pdo->prepare('SELECT COUNT(*)' . $from); $s->execute($params);
    $total = (int) $s->fetchColumn(); $pages = max(1, (int) ceil($total / $size)); $page = max(1, min($pages, $page));
    $s = $pdo->prepare('SELECT call_sign,time_on,band,mode,submode,rst_sent,rst_rcvd,qsl_sent,qsl_rcvd,eqsl_rcvd,' . PUBLIC_LOG_EQSL_SENT_SQL . ' eqsl_sent,'
        . QSO_REPORT_LOTW_SQL . ' lotw_rcvd,' . PUBLIC_LOG_LOTW_SENT_SQL . ' lotw_sent' . $from . ' ORDER BY time_on DESC,id DESC LIMIT ' . $size . ' OFFSET ' . (($page - 1) * $size));
    $s->execute($params);
    $rows = array_map(static fn($r) => ['date' => substr($r['time_on'], 0, 10), 'time' => $showTime ? substr($r['time_on'], 11, 5) : '', 'call' => $r['call_sign'],
        'band' => $r['band'], 'mode' => $r['submode'] !== '' ? $r['submode'] : $r['mode'], 'rst_sent' => $r['rst_sent'], 'rst_rcvd' => $r['rst_rcvd'], 'qsl' => public_log_qsl($r)], $s->fetchAll(PDO::FETCH_ASSOC));
    return ['rows' => $rows, 'page' => $page, 'pages' => $pages, 'total' => $total, 'size' => $size];
}

/** QSOs per UTC day of one year (only days with QSOs), and the years the log covers. */
function public_log_calendar(PDO $pdo, array $bridge, ?int $year = null): array
{
    [$where, $params] = qso_log_filter($bridge, []);
    $from = ' FROM qsl_log_qsos WHERE ' . implode(' AND ', $where);
    $s = $pdo->prepare('SELECT DISTINCT YEAR(time_on) y' . $from . ' ORDER BY y DESC'); $s->execute($params);
    $years = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
    if (!$years) return ['year' => (int) gmdate('Y'), 'years' => [], 'days' => []];
    $year = $year !== null && in_array($year, $years, true) ? $year : $years[0];
    $s = $pdo->prepare('SELECT DATE(time_on) d,COUNT(*) n' . $from . ' AND time_on>=? AND time_on<? GROUP BY d ORDER BY d');
    $s->execute(array_merge($params, ["$year-01-01 00:00:00", ($year + 1) . '-01-01 00:00:00']));
    return ['year' => $year, 'years' => $years, 'days' => array_map(static fn($r) => ['date' => $r[0], 'count' => (int) $r[1]], $s->fetchAll(PDO::FETCH_NUM))];
}

/** A normalised call sign for the search, or null. */
function public_log_call(mixed $value): ?string
{
    $call = is_string($value) ? strtoupper(trim($value)) : '';
    return preg_match('/^[A-Z0-9]{1,8}(\/[A-Z0-9]{1,8}){0,2}$/D', $call) && preg_match('/[0-9]/', $call) && preg_match('/[A-Z]/', $call) && strlen($call) >= 3 ? $call : null;
}

/** Exact call-sign search: band × mode cells with QSO counts and confirmations (paper / eQSL / LoTW). */
function public_log_search(PDO $pdo, array $bridge, string $call, bool $showTime): array
{
    [$where, $params] = qso_log_filter($bridge, []);
    $where[] = 'call_sign=?'; $params[] = $call;
    $s = $pdo->prepare("SELECT band,COALESCE(NULLIF(submode,''),mode) m,COUNT(*) n,MAX(qsl_rcvd IN ('Y','V')) paper,MAX(eqsl_rcvd='Y') eqsl,MAX(" . QSO_REPORT_LOTW_SQL . "='Y') lotw,"
        . 'MIN(time_on) first,MAX(time_on) last FROM qsl_log_qsos WHERE ' . implode(' AND ', $where) . ' GROUP BY band,m');
    $s->execute($params);
    $cells = []; $qsos = 0; $first = null; $last = null;
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $cells[] = ['band' => $r['band'], 'mode' => $r['m'], 'qsos' => (int) $r['n'], 'paper' => (bool) $r['paper'], 'eqsl' => (bool) $r['eqsl'], 'lotw' => (bool) $r['lotw']];
        $qsos += (int) $r['n'];
        $first = $first === null || $r['first'] < $first ? $r['first'] : $first; $last = $last === null || $r['last'] > $last ? $r['last'] : $last;
    }
    $cut = static fn(?string $at) => $at === null ? '' : ($showTime ? substr($at, 0, 16) : substr($at, 0, 10));
    return ['call' => $call, 'qsos' => $qsos, 'first' => $cut($first), 'last' => $cut($last), 'cells' => $cells];
}

/** Grid squares (4 characters) with their QSO count, for the map. No call signs. */
function public_log_squares(PDO $pdo, array $bridge): array
{
    $data = qso_map_data($pdo, $bridge, []);
    return ['squares' => array_map(static fn($q) => ['grid' => $q['grid'], 'qsos' => $q['qsos']], $data['squares']), 'truncated' => $data['truncated']];
}
