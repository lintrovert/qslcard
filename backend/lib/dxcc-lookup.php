<?php
declare(strict_types=1);
// DXCC entities and call sign → entity lookup from the bundled country file backend/data/cty.csv (AD1C's "Big CTY",
// https://www.country-files.com — free to redistribute; replace the file with a newer download to update it).
//
// cty.csv: one entity per line — primary prefix, name, ADIF (DXCC) number, continent, CQ zone, ITU zone, latitude,
// longitude (west positive), UTC offset, then the prefixes separated by spaces and ended by ';'. A prefix may carry
// overrides: (CQ) [ITU] <lat/lon> {continent} ~offset~; '=' marks an exact call sign. Lines whose primary prefix starts
// with '*' are WAE-only areas (Sicily, Shetland …): their calls count for the parent entity's ADIF number, and they are
// not listed as entities.
require_once __DIR__ . '/local-cache.php';

const DXCC_CTY_FILE = __DIR__ . '/../data/cty.csv';
const DXCC_IGNORED_SUFFIXES = ['P', 'M', 'QRP', 'QRPP', 'A', 'B', 'LH', 'J', 'R', 'T', 'X', 'Y', 'Z', 'PM', 'FF', 'EXP', 'SAT', 'N'];

/**
 * The parsed country file: ['entities' => [adif => {adif, name, prefix, cont, cqz, ituz, lat, lon}], 'prefixes' =>
 * [prefix => info], 'exact' => [call => info]] where info = [adif, cqz, ituz, cont]. Cached by file size and time.
 */
function dxcc_cty(?string $file = null): array
{
    static $memo = [];
    $file ??= DXCC_CTY_FILE;
    clearstatcache(true, $file);
    $stamp = $file . '|' . (string) @filesize($file) . '|' . (string) @filemtime($file);
    if (isset($memo[$stamp])) return $memo[$stamp];
    $cached = qsl_cache_read('dxcc-cty', $stamp);
    if (is_array($cached['data']['entities'] ?? null)) return $memo[$stamp] = $cached['data'];
    $raw = @file_get_contents($file);
    if (!is_string($raw) || $raw === '') throw new RuntimeException('DXCC country file missing: backend/data/cty.csv');
    $data = dxcc_cty_parse($raw);
    qsl_cache_write('dxcc-cty', $stamp, $data, 86400 * 30);
    return $memo[$stamp] = $data;
}

function dxcc_cty_parse(string $raw): array
{
    $entities = []; $prefixes = []; $exact = [];
    foreach (preg_split('/\r\n|\r|\n/', trim($raw)) as $line) {
        $f = str_getcsv($line, ',', '"', '');
        if (count($f) < 10) continue;
        [$primary, $name, $adif, $cont, $cq, $itu, $lat, $lon] = array_map('trim', array_slice($f, 0, 8));
        $adif = (int) $adif; $cq = (int) $cq; $itu = (int) $itu; $cont = strtoupper($cont);
        if ($adif <= 0) continue;
        $wae = str_starts_with($primary, '*');
        if (!$wae) $entities[$adif] = ['adif' => $adif, 'name' => $name, 'prefix' => strtoupper($primary), 'cont' => $cont, 'cqz' => $cq, 'ituz' => $itu,
            'lat' => round((float) $lat, 3), 'lon' => round(-(float) $lon, 3)];
        foreach (preg_split('/\s+/', trim(rtrim(implode(',', array_slice($f, 9)), "; \t"))) as $token) {
            if ($token === '') continue;
            $info = [$adif, $cq, $itu, $cont];
            if (preg_match('/\((\d+)\)/', $token, $m)) $info[1] = (int) $m[1];
            if (preg_match('/\[(\d+)\]/', $token, $m)) $info[2] = (int) $m[1];
            if (preg_match('/\{([A-Z]{2})\}/', $token, $m)) $info[3] = $m[1];
            $call = strtoupper((string) preg_replace('/[(\[<{~].*$/', '', $token));
            if ($call === '') continue;
            if ($call[0] === '=') $exact[substr($call, 1)] = $info;
            elseif (!isset($prefixes[$call]) || !$wae) $prefixes[$call] = $info;   // a full entity's own prefix wins over a WAE area's
        }
    }
    uasort($entities, static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));
    return ['entities' => $entities, 'prefixes' => $prefixes, 'exact' => $exact];
}

/** Current DXCC entities, by name: [{adif, name, prefix, cont, cqz, ituz, lat, lon}]. */
function dxcc_entity_list(): array { return array_values(dxcc_cty()['entities']); }

/** One entity by ADIF number, or null. */
function dxcc_entity(int $adif): ?array { return dxcc_cty()['entities'][$adif] ?? null; }

/**
 * The string to match prefixes against for a call sign as operated (null: none — maritime / aeronautical mobile).
 * "DL/BA1ABC" → DL, "BA1ABC/VR2" → VR2, "BA1ABC/5" → BA5, "BA1ABC/P" → BA1ABC.
 */
function dxcc_operating(string $call): ?string
{
    $parts = explode('/', $call);
    if (count($parts) === 1) return $call;
    $full = static fn(string $p): bool => strlen($p) >= 3 && preg_match('/^[A-Z0-9]{0,3}\d[A-Z]{1,4}$/D', $p) === 1;
    $base = $parts[0]; $prefix = ''; $suffixes = array_slice($parts, 1);
    // "VR2/BA1ABC" (or "VR2/BA1ABC/P"): a shorter part before the full call is where it operates from
    if ($full($parts[1]) && (!$full($parts[0]) || strlen($parts[0]) < strlen($parts[1]))) { $prefix = $parts[0]; $base = $parts[1]; $suffixes = array_slice($parts, 2); }
    foreach ($suffixes as $s) if ($s === 'MM' || $s === 'AM') return null;
    if ($prefix !== '') return $prefix;
    foreach ($suffixes as $s) {
        if (in_array($s, DXCC_IGNORED_SUFFIXES, true)) continue;
        if (preg_match('/^\d$/D', $s)) return preg_match('/^([A-Z0-9]*?[A-Z])\d/', $base, $m) ? $m[1] . $s : $base;
        if (strlen($s) >= 2 && preg_match('/[A-Z]/', $s)) return $s;
    }
    return $base;
}

/**
 * Entity of a call sign: {adif, name, cont, cqz, ituz} or null (not recognised, or /MM /AM). Exact calls first, then
 * the longest matching prefix (with the two rules the file cannot express: KG4 and 3D2).
 */
function dxcc_lookup(string $call, ?array $cty = null): ?array
{
    $cty ??= dxcc_cty();
    $call = strtoupper(str_replace(['Ø', 'ø', ' '], ['0', '0', ''], trim($call)));
    if ($call === '' || !preg_match('~^[A-Z0-9/]{2,32}$~D', $call)) return null;
    $info = $cty['exact'][$call] ?? null;
    if ($info === null) {
        $where = dxcc_operating($call);
        if ($where === null) return null;
        // KG4 + two letters is Guantanamo Bay; every other KG4 call is an ordinary one of US district 4
        if (preg_match('/^KG4(?![A-Z]{2}$)[A-Z0-9]+$/D', $where)) $where = 'K4';
        // Rotuma and Conway Reef are told apart from Fiji by the suffix only
        if (preg_match('~^3D2[A-Z0-9]+/([RC])$~D', $call, $m) && isset($cty['entities'][$m[1] === 'R' ? 460 : 489])) { $e = $cty['entities'][$m[1] === 'R' ? 460 : 489]; $info = [$e['adif'], $e['cqz'], $e['ituz'], $e['cont']]; }
        elseif (isset($cty['exact'][$where])) $info = $cty['exact'][$where];
        else for ($i = min(strlen($where), 12); $i > 0 && $info === null; $i--) $info = $cty['prefixes'][substr($where, 0, $i)] ?? null;
    }
    if ($info === null) return null;
    $entity = $cty['entities'][$info[0]] ?? null;
    return ['adif' => $info[0], 'name' => $entity['name'] ?? '', 'cont' => $info[3], 'cqz' => $info[1], 'ituz' => $info[2]];
}
