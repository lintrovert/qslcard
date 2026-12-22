<?php
declare(strict_types=1);
// Stations and QSOs for tests, written the way the site stores them (stations.php, logbook.php) but with fixed numbers.
// The database must already have the tables (ensure_qsl_schema, or at least stations.sql and qso-log.sql).
require_once __DIR__ . '/../backend/lib/logbook.php';

/** Adds station $id; the first one becomes the default. */
function fixture_station(PDO $pdo, int $id, string $call, string $grid = '', bool $requests = true, bool $active = true): void
{
    $s = station_input(['callsign' => $call, 'gridsquare' => $grid]);
    $default = $active && !(int) $pdo->query('SELECT COUNT(*) FROM qsl_stations WHERE is_default=1')->fetchColumn();
    $pdo->prepare('INSERT INTO qsl_stations (id,callsign,name,gridsquare,dxcc,cq_zone,itu_zone,requests,active,is_default,sort) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$id, $s['callsign'], '', $s['gridsquare'], $s['dxcc'], $s['cq_zone'], $s['itu_zone'], (int) $requests, (int) $active, (int) $default, $id]);
}

/** Adds QSO number $id of station $station; $time is UTC 'YYYY-MM-DD HH:MM[:SS]', $adif further ADIF fields (SUBMODE, QSL_RCVD …). */
function fixture_qso(PDO $pdo, int $id, int $station, string $call, string $time, string $band, string $mode, array $adif = []): void
{
    $digits = str_pad(preg_replace('/\D/', '', $time), 14, '0');
    logbook_insert($pdo, logbook_from_adif($adif + ['CALL' => $call, 'QSO_DATE' => substr($digits, 0, 8), 'TIME_ON' => substr($digits, 8), 'BAND' => $band, 'MODE' => $mode], $station), $id);
}
