<?php
declare(strict_types=1);
// DXCC map: every current DXCC entity (Wavelog's dxcc_entities: name, prefix, continent, CQ / ITU zones, position;
// 340 entities, the same as the ARRL list) with what this station has worked there. QSOs are read from the local QSO
// log mirror (each row keeps Wavelog's COL_DXCC in `raw`, an imported or added QSO its ADIF DXCC field), or straight
// from Wavelog while the mirror is still empty.
// The entity list rarely changes and Wavelog's database may be far away, so it is cached locally for a day.
require_once __DIR__ . '/qso-log.php';
require_once __DIR__ . '/local-cache.php';

const DXCC_RECENT_QSOS = 30;   // QSOs listed per entity (newest first); the count covers all of them
const DXCC_CONTINENTS = ['AF', 'AN', 'AS', 'EU', 'NA', 'OC', 'SA'];

/** Current entities: [{adif, name, prefix, cont, cqz, ituz, lat, lon}], from Wavelog (cached for a day). $remote opens Wavelog when needed. */
function dxcc_entities(callable $remote, array $bridge): array
{
    $key = receipt_source($bridge);
    $hit = qsl_cache_read('dxcc', $key);
    if (is_array($hit['data']['entities'] ?? null)) return $hit['data']['entities'];
    $rows = $remote()->query('SELECT adif,name,prefix,cqz,ituz,cont,`long` AS lon,lat FROM dxcc_entities WHERE adif>0 AND (`end` IS NULL OR `end`>NOW()) ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
    $entities = [];
    foreach ($rows as $r) {
        $lat = is_numeric($r['lat']) ? (float) $r['lat'] : null; $lon = is_numeric($r['lon']) ? (float) $r['lon'] : null;
        if ($lat === null || $lon === null || abs($lat) > 90 || abs($lon) > 180) continue;
        $cont = strtoupper(trim((string) $r['cont']));
        $entities[] = ['adif' => (int) $r['adif'], 'name' => trim((string) $r['name']), 'prefix' => strtoupper(trim((string) $r['prefix'])),
            'cont' => in_array($cont, DXCC_CONTINENTS, true) ? $cont : '', 'cqz' => (int) $r['cqz'], 'ituz' => (int) $r['ituz'], 'lat' => round($lat, 3), 'lon' => round($lon, 3)];
    }
    if ($entities) qsl_cache_write('dxcc', $key, ['entities' => $entities], 86400);
    return $entities;
}

/** One QSO for the map: call, time (to the minute), band, mode, and how it is confirmed (paper / LoTW / eQSL). */
function dxcc_qso(array $q): array
{
    $yes = static fn($v) => in_array(strtoupper((string) $v), ['Y', 'V'], true);
    $mode = trim((string) ($q['submode'] ?? '')) ?: trim((string) ($q['mode'] ?? ''));
    return ['call' => strtoupper((string) $q['call']), 'time' => substr((string) $q['time'], 0, 16), 'band' => (string) $q['band'], 'mode' => strtoupper($mode),
        'qsl' => $yes($q['qsl'] ?? ''), 'lotw' => $yes($q['lotw'] ?? ''), 'eqsl' => $yes($q['eqsl'] ?? '')];
}

/**
 * Worked entities: adif => {count, confirmed, bands, qsos (newest DXCC_RECENT_QSOS)} and where the QSOs came from
 * ('mirror' or 'wavelog').
 */
function dxcc_worked(PDO $local, ?callable $remote, array $bridge): array
{
    $source = receipt_source($bridge); $stations = qso_log_stations($bridge);
    $in = implode(',', array_fill(0, count($stations), '?'));
    $s = $local->prepare("SELECT call_sign AS `call`,time_on AS time,band,mode,submode,qsl_rcvd AS qsl,eqsl_rcvd AS eqsl,
        COALESCE(JSON_UNQUOTE(JSON_EXTRACT(raw,'$.COL_DXCC')),JSON_UNQUOTE(JSON_EXTRACT(raw,'$.adif.DXCC'))) AS dxcc,
        COALESCE(JSON_UNQUOTE(JSON_EXTRACT(raw,'$.COL_LOTW_QSL_RCVD')),JSON_UNQUOTE(JSON_EXTRACT(raw,'$.adif.LOTW_QSL_RCVD'))) AS lotw
        FROM qsl_log_qsos WHERE source=? AND sync_state<>'remote_deleted' AND station_id IN ($in) ORDER BY time_on DESC,id DESC");
    $s->execute(array_merge([$source], $stations)); $rows = $s->fetchAll(PDO::FETCH_ASSOC); $from = 'mirror';
    if (!$rows && $remote) {   // the mirror has not been filled yet: read Wavelog itself
        $table = qso_log_table($bridge);
        $s = $remote()->prepare("SELECT COL_CALL AS `call`,COL_TIME_ON AS time,COL_BAND AS band,COL_MODE AS mode,COL_SUBMODE AS submode,COL_QSL_RCVD AS qsl,COL_EQSL_QSL_RCVD AS eqsl,
            COL_DXCC AS dxcc,COL_LOTW_QSL_RCVD AS lotw FROM `$table` WHERE station_id IN ($in) ORDER BY COL_TIME_ON DESC");
        $s->execute($stations); $rows = $s->fetchAll(PDO::FETCH_ASSOC); $from = 'wavelog';
    }
    $worked = [];
    foreach ($rows as $q) {
        $adif = filter_var($q['dxcc'] ?? null, FILTER_VALIDATE_INT);
        if ($adif === false || $adif <= 0) continue;
        $one = dxcc_qso($q);
        $e = &$worked[$adif];
        $e ??= ['count' => 0, 'confirmed' => 0, 'bands' => [], 'qsos' => []];
        $e['count']++;
        if ($one['qsl'] || $one['lotw'] || $one['eqsl']) $e['confirmed']++;
        if ($one['band'] !== '' && !in_array($one['band'], $e['bands'], true)) $e['bands'][] = $one['band'];
        if (count($e['qsos']) < DXCC_RECENT_QSOS) $e['qsos'][] = $one;
        unset($e);
    }
    return ['worked' => $worked, 'from' => $from];
}

/** Entities with what was worked there, plus totals. Wavelog is only contacted when the cache or mirror cannot answer. */
function dxcc_map_data(PDO $local, callable $remote, array $bridge): array
{
    $connection = null; $remote = static function () use (&$connection, $remote): PDO { return $connection ??= $remote(); };
    $entities = dxcc_entities($remote, $bridge);
    $result = dxcc_worked($local, $remote, $bridge);
    $worked = 0; $confirmed = 0;
    foreach ($entities as &$entity) {
        $w = $result['worked'][$entity['adif']] ?? null;
        $entity['worked'] = $w ? ['count' => $w['count'], 'confirmed' => $w['confirmed'], 'bands' => $w['bands'], 'qsos' => $w['qsos']] : null;
        if ($w) { $worked++; if ($w['confirmed'] > 0) $confirmed++; }
    }
    unset($entity);
    return ['entities' => $entities, 'from' => $result['from'], 'totals' => ['entities' => count($entities), 'worked' => $worked, 'confirmed' => $confirmed]];
}
