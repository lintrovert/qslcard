<?php
declare(strict_types=1);
// DXCC map: every current DXCC entity (the bundled country file, lib/dxcc-lookup.php: name, prefix, continent,
// CQ / ITU zones, position) with what this station has worked there, from the log (each QSO's ADIF DXCC field).
require_once __DIR__ . '/dxcc-lookup.php';
require_once __DIR__ . '/stations.php';

const DXCC_RECENT_QSOS = 30;   // QSOs listed per entity (newest first); the count covers all of them
const DXCC_CONTINENTS = ['AF', 'AN', 'AS', 'EU', 'NA', 'OC', 'SA'];

/** Current entities: [{adif, name, prefix, cont, cqz, ituz, lat, lon}], sorted by name. */
function dxcc_entities(): array
{
    $entities = array_values(array_filter(dxcc_entity_list(), static fn($e) => isset($e['lat'], $e['lon']) && abs((float) $e['lat']) <= 90 && abs((float) $e['lon']) <= 180));
    $entities = array_map(static fn($e) => ['adif' => (int) $e['adif'], 'name' => (string) $e['name'], 'prefix' => strtoupper((string) $e['prefix']),
        'cont' => in_array($e['cont'], DXCC_CONTINENTS, true) ? $e['cont'] : '', 'cqz' => (int) $e['cqz'], 'ituz' => (int) $e['ituz'], 'lat' => round((float) $e['lat'], 3), 'lon' => round((float) $e['lon'], 3)], $entities);
    usort($entities, static fn($x, $y) => strcmp($x['name'], $y['name']));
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

/** Worked entities: adif => {count, confirmed, bands, qsos (newest DXCC_RECENT_QSOS)}. */
function dxcc_worked(PDO $local): array
{
    $s = $local->prepare("SELECT call_sign AS `call`,time_on AS time,band,mode,submode,qsl_rcvd AS qsl,eqsl_rcvd AS eqsl,
        JSON_UNQUOTE(JSON_EXTRACT(raw,'$.adif.DXCC')) AS dxcc,JSON_UNQUOTE(JSON_EXTRACT(raw,'$.adif.LOTW_QSL_RCVD')) AS lotw
        FROM qsl_log_qsos WHERE source=? ORDER BY time_on DESC,id DESC");
    $s->execute([qso_log_key($local)]);
    $worked = [];
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $q) {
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
    return $worked;
}

/** Entities with what was worked there, plus totals. */
function dxcc_map_data(PDO $local): array
{
    $entities = dxcc_entities();
    $result = dxcc_worked($local);
    $worked = 0; $confirmed = 0;
    foreach ($entities as &$entity) {
        $w = $result[$entity['adif']] ?? null;
        $entity['worked'] = $w ? ['count' => $w['count'], 'confirmed' => $w['confirmed'], 'bands' => $w['bands'], 'qsos' => $w['qsos']] : null;
        if ($w) { $worked++; if ($w['confirmed'] > 0) $confirmed++; }
    }
    unset($entity);
    return ['entities' => $entities, 'totals' => ['entities' => count($entities), 'worked' => $worked, 'confirmed' => $confirmed]];
}
