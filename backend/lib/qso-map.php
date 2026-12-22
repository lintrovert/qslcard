<?php
declare(strict_types=1);
// QSO map: the site's copy of the log grouped by 4-character grid square (a full grid of the other station is never
// sent), with the log page's filters plus band / mode, the bands and modes to choose from, and the station's grid.
require_once __DIR__ . '/qso-log-report.php';

const QSO_MAP_MAX_GRIDS = 5000;   // distinct 4-character squares in one answer (the whole world has 32400)
const QSO_MAP_CALLS = 12;         // call signs listed per square

/** Squares with their QSO count, distinct call signs, confirmed QSOs, bands, last QSO and some call signs. */
function qso_map_data(PDO $local, array $query, string $keyword = ''): array {
    [$where, $params] = logbook_filter($local, $query, $keyword);
    $from = ' FROM qsl_log_qsos WHERE ' . implode(' AND ', $where);
    $grid = "UPPER(LEFT(gridsquare,4))";
    $valid = " AND gridsquare REGEXP '^[A-Ra-r]{2}[0-9]{2}'";
    $s = $local->prepare("SELECT $grid AS grid,COUNT(*) qsos,COUNT(DISTINCT call_sign) calls,SUM(qsl_rcvd IN ('Y','V') OR eqsl_rcvd='Y' OR " . QSO_REPORT_LOTW_SQL . "='Y') confirmed,"
        . "MAX(time_on) last,GROUP_CONCAT(DISTINCT band ORDER BY band SEPARATOR ',') bands,GROUP_CONCAT(DISTINCT call_sign ORDER BY call_sign SEPARATOR ',') call_list"
        . $from . $valid . " GROUP BY $grid ORDER BY qsos DESC,grid LIMIT " . (QSO_MAP_MAX_GRIDS + 1));
    $s->execute($params);
    $squares = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $squares[] = ['grid' => $row['grid'], 'qsos' => (int) $row['qsos'], 'calls' => (int) $row['calls'], 'confirmed' => (int) $row['confirmed'], 'last' => $row['last'],
            'bands' => array_values(array_filter(explode(',', (string) $row['bands']))), 'call_list' => array_slice(array_filter(explode(',', (string) $row['call_list'])), 0, QSO_MAP_CALLS)];
    }
    $truncated = count($squares) > QSO_MAP_MAX_GRIDS;
    $squares = array_slice($squares, 0, QSO_MAP_MAX_GRIDS);
    $s = $local->prepare("SELECT COUNT(*) total,SUM(gridsquare IS NOT NULL AND gridsquare REGEXP '^[A-Ra-r]{2}[0-9]{2}') located" . $from); $s->execute($params);
    $totals = $s->fetch(PDO::FETCH_ASSOC) ?: [];
    // what the filters can choose from: every band and mode in the log (of the chosen station)
    [$allWhere, $allParams] = logbook_filter($local, array_intersect_key($query, ['station_id' => true]));
    $choices = static function (string $column) use ($local, $allWhere, $allParams): array {
        $s = $local->prepare("SELECT DISTINCT $column FROM qsl_log_qsos WHERE " . implode(' AND ', $allWhere) . " AND $column IS NOT NULL AND $column<>'' ORDER BY $column LIMIT 200");
        $s->execute($allParams);
        return $s->fetchAll(PDO::FETCH_COLUMN);
    };
    return ['squares' => $squares, 'truncated' => $truncated, 'total' => (int) ($totals['total'] ?? 0), 'located' => (int) ($totals['located'] ?? 0),
        'bands' => $choices('band'), 'modes' => $choices('mode'), 'stations' => array_map(static fn($s) => ['id' => $s['id'], 'callsign' => $s['callsign'], 'name' => $s['name']], stations_list($local))];
}
