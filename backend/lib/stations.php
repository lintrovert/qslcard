<?php
declare(strict_types=1);
// Stations (用户设置 → 账号与安全): the call signs this account operates, each with its grid, DXCC entity and zones, whether
// visitors may request cards for it, and one default. QSOs belong to a station (qsl_log_qsos.station_id); the default
// station's call sign and grid stand for the site (mail texts, maps, the request page).
// The account's log key (qso_log_key) identifies this account's log in every table that links to QSOs.
require_once __DIR__ . '/dxcc-lookup.php';

const STATION_FIELDS = ['callsign', 'name', 'gridsquare', 'dxcc', 'cq_zone', 'itu_zone', 'requests', 'active', 'is_default'];

/** This account's log key (one per account database; made on first use). $forget: drop what this request remembered. */
function qso_log_key(?PDO $pdo = null, bool $forget = false): string
{
    static $keys = [];
    if ($forget) { $keys = []; return ''; }
    $pdo ??= db();
    $id = spl_object_id($pdo);
    if (isset($keys[$id])) return $keys[$id];
    $key = $pdo->query('SELECT log_key FROM qsl_log_settings WHERE id=1')->fetchColumn();
    if (!is_string($key) || !preg_match('/^[a-f0-9]{64}$/D', $key)) {
        $pdo->prepare('INSERT IGNORE INTO qsl_log_settings (id,log_key) VALUES (1,?)')->execute([bin2hex(random_bytes(32))]);
        $key = (string) $pdo->query('SELECT log_key FROM qsl_log_settings WHERE id=1')->fetchColumn();
    }
    return $keys[$id] = $key;
}

function station_row(array $r): array
{
    return ['id' => (int) $r['id'], 'callsign' => (string) $r['callsign'], 'name' => (string) $r['name'], 'gridsquare' => (string) $r['gridsquare'],
        'dxcc' => $r['dxcc'] !== null ? (int) $r['dxcc'] : null, 'cq_zone' => $r['cq_zone'] !== null ? (int) $r['cq_zone'] : null, 'itu_zone' => $r['itu_zone'] !== null ? (int) $r['itu_zone'] : null,
        'requests' => (bool) $r['requests'], 'active' => (bool) $r['active'], 'is_default' => (bool) $r['is_default']];
}

/** Every station (active first, then by order), or only the active ones. */
function stations_list(?PDO $pdo = null, bool $activeOnly = false): array
{
    $pdo ??= db();
    $rows = $pdo->query('SELECT * FROM qsl_stations' . ($activeOnly ? ' WHERE active=1' : '') . ' ORDER BY active DESC,is_default DESC,sort,id')->fetchAll(PDO::FETCH_ASSOC);
    return array_map('station_row', $rows);
}

/** Ids of every station (QSOs of inactive stations stay listed in the log). */
function station_ids(?PDO $pdo = null): array
{
    return array_map(static fn(array $s): int => $s['id'], stations_list($pdo));
}

/** The default station (else the first active one, else null). */
function station_default(?PDO $pdo = null): ?array
{
    foreach (stations_list($pdo) as $station) if ($station['active']) return $station;
    return null;
}

/** The site's own call sign: the default station's ('' before any station exists). */
function station_callsign(?PDO $pdo = null): string
{
    try { return strtoupper((string) (station_default($pdo)['callsign'] ?? '')); }
    catch (PDOException $error) { if ($error->getCode() === '42S02') return ''; throw $error; }
}

/** Stations visitors may request cards for: [{station_id, station_callsign}] by station order. */
function stations_for_requests(?PDO $pdo = null): array
{
    $out = [];
    foreach (stations_list($pdo, true) as $s) if ($s['requests']) $out[] = ['station_id' => $s['id'], 'station_callsign' => strtoupper($s['callsign'])];
    return $out;
}

/** station id => call sign of every station. */
function station_names(?PDO $pdo = null): array
{
    $names = [];
    foreach (stations_list($pdo) as $s) $names[$s['id']] = strtoupper($s['callsign']);
    return $names;
}

/** Call signs of the active stations (upper case, each once); none before the table exists. */
function station_callsigns(?PDO $pdo = null): array
{
    try { return array_values(array_unique(array_map(static fn(array $s): string => strtoupper($s['callsign']), stations_list($pdo, true)))); }
    catch (PDOException $error) { if ($error->getCode() === '42S02') return []; throw $error; }
}

/** The first station of a new account (installer, member set-up), open for requests; nothing when it has one. */
function station_first(PDO $pdo, string $call, string $grid = ''): void
{
    if (stations_list($pdo)) return;
    station_save($pdo, null, ['callsign' => $call, 'gridsquare' => $grid, 'requests' => true, 'is_default' => true]);
}

/** Checks a station form; DXCC and zones follow the call sign unless given. */
function station_input(array $in): array
{
    $text = static fn(string $key, int $max): string => mb_substr(trim((string) (is_scalar($in[$key] ?? null) ? $in[$key] : '')), 0, $max);
    $call = strtoupper($text('callsign', 32));
    if (!preg_match('/^[A-Z0-9][A-Z0-9\/]{1,31}$/D', $call) || !preg_match('/\d/', $call)) throw new InvalidArgumentException('请填写有效呼号。');
    $grid = strtoupper($text('gridsquare', 12));
    if ($grid !== '' && !preg_match('/^[A-R]{2}[0-9]{2}([A-X]{2}([0-9]{2})?)?$/D', $grid)) throw new InvalidArgumentException('网格应为 4、6 或 8 位梅登黑德网格，如 OM89 或 OM89AA。');
    $guess = dxcc_lookup($call);
    $int = static function ($value, int $min, int $max, string $message): ?int {
        if ($value === null || $value === '') return null;
        $n = filter_var($value, FILTER_VALIDATE_INT);
        if ($n === false || $n < $min || $n > $max) throw new InvalidArgumentException($message);
        return $n;
    };
    $dxcc = $int($in['dxcc'] ?? null, 1, 999, 'DXCC 实体无效。') ?? ($guess['adif'] ?? null);
    if ($dxcc !== null && !dxcc_entity($dxcc)) throw new InvalidArgumentException('DXCC 实体无效。');
    return ['callsign' => $call, 'name' => $text('name', 64), 'gridsquare' => $grid, 'dxcc' => $dxcc,
        'cq_zone' => $int($in['cq_zone'] ?? null, 1, 40, 'CQ 分区应为 1～40。') ?? ($guess['cqz'] ?? null),
        'itu_zone' => $int($in['itu_zone'] ?? null, 1, 90, 'ITU 分区应为 1～90。') ?? ($guess['ituz'] ?? null),
        'requests' => !empty($in['requests']), 'active' => !array_key_exists('active', $in) || !empty($in['active']), 'is_default' => !empty($in['is_default'])];
}

/** Adds ($id null) or changes a station; returns its id. The first station is the default. */
function station_save(PDO $pdo, ?int $id, array $input): int
{
    $s = station_input($input);
    $pdo->beginTransaction();
    try {
        if ($id !== null) {
            $old = $pdo->prepare('SELECT id FROM qsl_stations WHERE id=? FOR UPDATE'); $old->execute([$id]);
            if (!$old->fetchColumn()) throw new InvalidArgumentException('台站不存在。');
        }
        $count = (int) $pdo->query('SELECT COUNT(*) FROM qsl_stations')->fetchColumn();
        if ($count === 0 || ($id === null && !(int) $pdo->query('SELECT COUNT(*) FROM qsl_stations WHERE is_default=1 AND active=1')->fetchColumn())) $s['is_default'] = true;
        if (!$s['active']) $s['is_default'] = false;
        if ($s['is_default']) $pdo->exec('UPDATE qsl_stations SET is_default=0');
        $values = [$s['callsign'], $s['name'], $s['gridsquare'], $s['dxcc'], $s['cq_zone'], $s['itu_zone'], (int) $s['requests'], (int) $s['active'], (int) $s['is_default']];
        if ($id === null) {
            $sort = (int) $pdo->query('SELECT COALESCE(MAX(sort),0)+1 FROM qsl_stations')->fetchColumn();
            $pdo->prepare('INSERT INTO qsl_stations (callsign,name,gridsquare,dxcc,cq_zone,itu_zone,requests,active,is_default,sort) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([...$values, $sort]);
            $id = (int) $pdo->lastInsertId();
        } else $pdo->prepare('UPDATE qsl_stations SET callsign=?,name=?,gridsquare=?,dxcc=?,cq_zone=?,itu_zone=?,requests=?,active=?,is_default=? WHERE id=?')->execute([...$values, $id]);
        // keep one default among the active stations
        if (!(int) $pdo->query('SELECT COUNT(*) FROM qsl_stations WHERE is_default=1')->fetchColumn())
            $pdo->exec('UPDATE qsl_stations SET is_default=1 WHERE active=1 ORDER BY sort,id LIMIT 1');
        $pdo->commit();
        return $id;
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
}

/** Deletes a station without QSOs (one with QSOs can only be switched off). */
function station_delete(PDO $pdo, int $id): void
{
    $s = $pdo->prepare('SELECT COUNT(*) FROM qsl_log_qsos WHERE source=? AND station_id=?'); $s->execute([qso_log_key($pdo), $id]);
    if ((int) $s->fetchColumn() > 0) throw new InvalidArgumentException('该台站已有 QSO，无法删除；可将其停用。');
    $pdo->prepare('DELETE FROM qsl_stations WHERE id=?')->execute([$id]);
    if (!(int) $pdo->query('SELECT COUNT(*) FROM qsl_stations WHERE is_default=1')->fetchColumn())
        $pdo->exec('UPDATE qsl_stations SET is_default=1 WHERE active=1 ORDER BY sort,id LIMIT 1');
}
