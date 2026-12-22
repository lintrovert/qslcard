<?php
declare(strict_types=1);
// One-time upgrade of databases made by earlier versions, run by ensure_qsl_schema (lib/schema.php). Every step is
// idempotent and changes names and formats; the only things dropped are log rows earlier versions had already marked
// deleted (and no longer showed) and tables only earlier versions used:
//   structure (before the table checks): old table names → qsl_qso_snapshots / qsl_card_qsos; the QSO log's external
//     id column → qso_id (QSOs that had none get the next numbers);
//   data (after the tables exist, once per account database): log rows → ADIF format; the identifiers earlier
//     versions kept per connection → this account's single log key; stations made from the log; member permission
//     names; tables and columns of earlier versions that no part of this site uses any more (a backup holds exactly
//     the tables of the schema and can only be restored when their columns are the same as in a new installation).
// This file is the only place that names what earlier versions used.

const LEGACY_TABLES = ['wavelog_qsos' => 'qsl_qso_snapshots', 'qsl_wavelog_links' => 'qsl_card_qsos'];
// tables only earlier versions made (dropped unless the schema lists them)
const LEGACY_DROP = ['qsl_integrations', 'qsl_integration_audit', 'qsl_reply_requests', 'qsl_reply_import_cursors', 'qsl_log_sync_runs',
    'qsl_log_receipt_queue', 'qsl_log_edit_queue', 'qsl_wavelog_reference', 'qsl_log_qsos_removed'];

// columns only earlier versions had (the log's marks for an external log: which QSOs still had to go there)
const LEGACY_COLUMNS = ['qsl_log_qsos' => ['origin', 'sync_state', 'sync_error']];

/** LEGACY_COLUMNS present in this database: table => columns. */
function legacy_extra_columns(array $columns): array
{
    $extra = [];
    foreach (LEGACY_COLUMNS as $table => $names) if ($found = array_values(array_filter($names, static fn($c) => isset($columns[$table][$c])))) $extra[$table] = $found;
    return $extra;
}

/** LEGACY_DROP tables present in this database that the current schema does not list. */
function legacy_leftovers(array $columns): array
{
    $listed = [];
    foreach (qsl_schema_manifest() as $group) foreach (array_keys($group) as $table) $listed[strtolower($table)] = true;
    return array_values(array_filter(LEGACY_DROP, static fn($t) => isset($columns[$t]) && !isset($listed[$t])));
}

function legacy_columns(PDO $pdo): array
{
    $columns = [];
    foreach ($pdo->query('SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_NUM) as [$t, $c]) $columns[strtolower($t)][strtolower($c)] = true;
    return $columns;
}

/** Structural steps still to do (run before the table checks). */
function legacy_structure_pending(array $columns): array
{
    $pending = [];
    foreach (LEGACY_TABLES as $old => $new) if (isset($columns[$old]) && !isset($columns[$new])) { $pending[] = 'legacy-tables'; break; }
    if (isset($columns['qsl_log_qsos']['remote_id']) && !isset($columns['qsl_log_qsos']['qso_id'])) $pending[] = 'legacy-log-number';
    return $pending;
}

/** Data steps still to do (run once the current tables exist). */
function legacy_data_pending(PDO $pdo, array $columns): array
{
    $pending = [];
    if (isset($columns['qsl_log_settings']['upgraded']) && !(int) $pdo->query('SELECT COUNT(*) FROM qsl_log_settings WHERE id=1 AND upgraded=1')->fetchColumn()) $pending[] = 'legacy-data';
    if (isset($columns['qsl_platform_users']['permissions']) && (int) $pdo->query("SELECT COUNT(*) FROM qsl_platform_users WHERE permissions LIKE '%\"wavelog\"%'")->fetchColumn()) $pending[] = 'legacy-permissions';
    if (legacy_extra_columns($columns)) $pending[] = 'legacy-columns';
    if (legacy_leftovers($columns)) $pending[] = 'legacy-cleanup';
    return $pending;
}

function legacy_run(PDO $pdo, string $step): void
{
    @set_time_limit(0);
    match ($step) {
        'legacy-tables' => legacy_rename_tables($pdo),
        'legacy-log-number' => legacy_log_number($pdo),
        'legacy-data' => legacy_data($pdo),
        'legacy-permissions' => legacy_permissions($pdo),
        'legacy-columns' => legacy_drop_columns($pdo),
        'legacy-cleanup' => legacy_cleanup($pdo),
    };
}

function legacy_rename_tables(PDO $pdo): void
{
    $columns = legacy_columns($pdo); $pairs = [];
    foreach (LEGACY_TABLES as $old => $new) if (isset($columns[$old]) && !isset($columns[$new])) $pairs[] = "`$old` TO `$new`";
    if ($pairs) $pdo->exec('RENAME TABLE ' . implode(', ', $pairs));
}

function legacy_log_number(PDO $pdo): void
{
    $columns = legacy_columns($pdo)['qsl_log_qsos'] ?? [];
    // rows earlier versions had marked deleted (and no longer showed)
    if (isset($columns['sync_state'])) $pdo->exec("DELETE FROM qsl_log_qsos WHERE sync_state='remote_deleted'");
    $pdo->exec('ALTER TABLE qsl_log_qsos CHANGE remote_id qso_id BIGINT UNSIGNED NULL');
    // QSOs that had no number yet get the next ones (per log, in time order)
    foreach ($pdo->query('SELECT DISTINCT source FROM qsl_log_qsos WHERE qso_id IS NULL')->fetchAll(PDO::FETCH_COLUMN) as $source) {
        $max = $pdo->prepare('SELECT COALESCE(MAX(qso_id),0) FROM qsl_log_qsos WHERE source=?'); $max->execute([$source]); $next = (int) $max->fetchColumn();
        $rows = $pdo->prepare('SELECT id FROM qsl_log_qsos WHERE source=? AND qso_id IS NULL ORDER BY time_on,id'); $rows->execute([$source]);
        $set = $pdo->prepare('UPDATE qsl_log_qsos SET qso_id=? WHERE id=?');
        foreach ($rows->fetchAll(PDO::FETCH_COLUMN) as $id) $set->execute([++$next, $id]);
    }
    $pdo->exec('ALTER TABLE qsl_log_qsos MODIFY qso_id BIGINT UNSIGNED NOT NULL');
}

/** ADIF fields of a log row stored in the old column form (COL_<FIELD> => value, times and frequencies apart). */
function legacy_adif_fields(array $raw): array
{
    $fields = [];
    foreach ($raw as $key => $value) {
        if (!is_string($key) || !str_starts_with($key, 'COL_') || $value === null || $value === '' || is_array($value)
            || in_array($key, ['COL_PRIMARY_KEY', 'COL_TIME_ON', 'COL_TIME_OFF', 'COL_FREQ', 'COL_FREQ_RX'], true)) continue;
        if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}( [0-9:]{8})?$/D', (string) $value)) $value = str_replace('-', '', substr((string) $value, 0, 10));
        $fields[substr($key, 4)] = (string) $value;
    }
    if (!empty($raw['COL_TIME_OFF'])) { $fields['QSO_DATE_OFF'] = str_replace('-', '', substr((string) $raw['COL_TIME_OFF'], 0, 10)); $fields['TIME_OFF'] = str_replace(':', '', substr((string) $raw['COL_TIME_OFF'], 11, 8)); }
    if (!empty($raw['COL_FREQ_RX']) && is_numeric($raw['COL_FREQ_RX'])) $fields['FREQ_RX'] = rtrim(rtrim(sprintf('%.6f', $raw['COL_FREQ_RX'] / 1000000), '0'), '.');
    return $fields;
}

/** The most frequent value of a column (or null). */
function legacy_top(PDO $pdo, array $columns, string $table, string $column): ?string
{
    if (!isset($columns[$table][$column])) return null;
    $value = $pdo->query("SELECT `$column` FROM `$table` WHERE `$column` REGEXP '^[a-f0-9]{64}$' GROUP BY `$column` ORDER BY COUNT(*) DESC LIMIT 1")->fetchColumn();
    return is_string($value) ? $value : null;
}

function legacy_data(PDO $pdo): void
{
    require_once __DIR__ . '/adif.php';
    require_once __DIR__ . '/stations.php';
    $columns = legacy_columns($pdo);
    // 1. log rows in ADIF form ({"adif": {...}}) with row_hash = SHA-256 of raw, in batches
    $last = 0;
    do {
        $s = $pdo->prepare("SELECT * FROM qsl_log_qsos WHERE id>? AND (LEFT(raw,8)<>'{\"adif\":' OR row_hash<>SHA2(raw,256)) ORDER BY id LIMIT 500"); $s->execute([$last]);
        $rows = $s->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) break;
        $cases = []; $hashes = []; $params = []; $hashParams = []; $ids = [];
        foreach ($rows as $row) {
            $last = (int) $row['id'];
            $old = json_decode((string) $row['raw'], true) ?: [];
            if (!isset($old['adif'])) $row['raw'] = json_encode(['adif' => legacy_adif_fields($old)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            $raw = json_encode(['adif' => adif_from_local_row($row)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            $cases[] = 'WHEN ? THEN ?'; array_push($params, $row['id'], $raw);
            $hashes[] = 'WHEN ? THEN ?'; array_push($hashParams, $row['id'], hash('sha256', $raw));
            $ids[] = (int) $row['id'];
        }
        $pdo->prepare('UPDATE qsl_log_qsos SET raw=CASE id ' . implode(' ', $cases) . ' END,row_hash=CASE id ' . implode(' ', $hashes) . ' END WHERE id IN (' . implode(',', $ids) . ')')
            ->execute(array_merge($params, $hashParams));
    } while (count($rows) === 500);
    // 2. one log key: the identifiers earlier versions used for this account's log become the key
    $existing = $pdo->query('SELECT log_key FROM qsl_log_settings WHERE id=1')->fetchColumn();
    $byLog = legacy_top($pdo, $columns, 'qsl_log_qsos', 'source') ?? legacy_top($pdo, $columns, 'qsl_reply_plans', 'remote_source') ?? legacy_top($pdo, $columns, 'qsl_qso_receipts', 'remote_source');
    $byLink = legacy_top($pdo, $columns, 'qsl_qso_snapshots', 'source') ?? legacy_top($pdo, $columns, 'qsl_reply_plans', 'source') ?? legacy_top($pdo, $columns, 'qsl_qso_receipts', 'source');
    $existing = is_string($existing) && preg_match('/^[a-f0-9]{64}$/D', $existing) ? $existing : null;
    // the identifier most rows already carry becomes the key (a key made before this step ran is folded in too)
    $key = $byLog ?? $byLink ?? $existing ?? bin2hex(random_bytes(32));
    $old = array_values(array_unique(array_filter([$existing, $byLog, $byLink, legacy_top($pdo, $columns, 'qsl_reply_plans', 'remote_source'), legacy_top($pdo, $columns, 'qsl_qso_receipts', 'remote_source')],
        static fn($v) => is_string($v) && $v !== $key)));
    if ($old) {
        $in = implode(',', array_fill(0, count($old), '?'));
        $targets = $pdo->query("SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND COLUMN_NAME IN ('source','remote_source') AND DATA_TYPE='char' AND CHARACTER_MAXIMUM_LENGTH=64")->fetchAll(PDO::FETCH_NUM);
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        try {
            // IGNORE: a row that would collide with one already under the key keeps its old identifier (nothing is lost)
            foreach ($targets as [$table, $column]) $pdo->prepare("UPDATE IGNORE `$table` SET `$column`=? WHERE `$column` IN ($in)")->execute(array_merge([$key], $old));
        } finally { $pdo->exec('SET FOREIGN_KEY_CHECKS=1'); }
    }
    $pdo->prepare('INSERT INTO qsl_log_settings (id,log_key,upgraded) VALUES (1,?,0) ON DUPLICATE KEY UPDATE log_key=VALUES(log_key)')->execute([$key]);
    qso_log_key($pdo, true);
    // 3. stations: one per station number found in the log or the requests, named by the call sign most used there
    if (!(int) $pdo->query('SELECT COUNT(*) FROM qsl_stations')->fetchColumn()) legacy_stations($pdo, $key, $columns);
    $pdo->exec('UPDATE qsl_log_settings SET upgraded=1 WHERE id=1');
}

function legacy_stations(PDO $pdo, string $key, array $columns): void
{
    $ids = [];
    $s = $pdo->prepare('SELECT station_id,COUNT(*) n FROM qsl_log_qsos WHERE source=? GROUP BY station_id'); $s->execute([$key]);
    foreach ($s->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $n) $ids[(int) $id] = (int) $n;
    if (isset($columns['qsl_reply_plans']['station_id'])) { $p = $pdo->prepare('SELECT DISTINCT station_id FROM qsl_reply_plans WHERE station_id>0 AND source=?'); $p->execute([$key]); foreach ($p->fetchAll(PDO::FETCH_COLUMN) as $id) $ids[(int) $id] ??= 0; }
    $fallback = strtoupper(trim((string) (($GLOBALS['platform_tenant']['callsign'] ?? '') ?: (function_exists('app_config') ? (app_config()['wavelog']['callsign'] ?? '') : ''))));
    $grid = '';
    try { $grid = strtoupper((string) ($pdo->query('SELECT origin_grid FROM qsl_map_settings WHERE id=1')->fetchColumn() ?: '')); } catch (PDOException $none) {}
    if (!$ids && $fallback === '') return;
    if (!$ids) $ids = [1 => 0];
    arsort($ids);
    $top = static function (int $id, string $field) use ($pdo, $key): string {
        $s = $pdo->prepare("SELECT UPPER(JSON_UNQUOTE(JSON_EXTRACT(raw,'$.adif.$field'))) v FROM qsl_log_qsos WHERE source=? AND station_id=? AND JSON_EXTRACT(raw,'$.adif.$field') IS NOT NULL GROUP BY v ORDER BY COUNT(*) DESC LIMIT 1");
        $s->execute([$key, $id]); return (string) ($s->fetchColumn() ?: '');
    };
    $sort = 0; $first = true; $firstCall = null;
    foreach (array_keys($ids) as $id) {
        if ($id <= 0) continue;
        // no call sign recorded for this station number: the account's call sign, else the first station's
        $call = $top($id, 'STATION_CALLSIGN') ?: ($fallback ?: ($firstCall ?? ''));
        if ($call === '' || !preg_match('/^[A-Z0-9][A-Z0-9\/]{1,31}$/D', $call)) continue;
        $myGrid = $top($id, 'MY_GRIDSQUARE');
        $g = preg_match('/^[A-R]{2}[0-9]{2}([A-X]{2}([0-9]{2})?)?$/D', $myGrid) ? $myGrid : (preg_match('/^[A-R]{2}[0-9]{2}([A-X]{2}([0-9]{2})?)?$/D', $grid) ? $grid : '');
        $dxcc = dxcc_lookup($call);
        $pdo->prepare('INSERT IGNORE INTO qsl_stations (id,callsign,name,gridsquare,dxcc,cq_zone,itu_zone,requests,active,is_default,sort) VALUES (?,?,?,?,?,?,?,1,1,?,?)')
            ->execute([$id, $call, '', $g, $dxcc['adif'] ?? null, $dxcc['cqz'] ?? null, $dxcc['ituz'] ?? null, $first ? 1 : 0, ++$sort]);
        $first = false; $firstCall ??= $call;
    }
}

function legacy_permissions(PDO $pdo): void
{
    $rows = $pdo->query("SELECT id,permissions FROM qsl_platform_users WHERE permissions LIKE '%\"wavelog\"%'")->fetchAll(PDO::FETCH_ASSOC);
    $set = $pdo->prepare('UPDATE qsl_platform_users SET permissions=? WHERE id=?');
    foreach ($rows as $row) {
        $p = json_decode((string) $row['permissions'], true);
        if (!is_array($p) || !array_key_exists('wavelog', $p)) continue;
        $p['log'] ??= $p['wavelog']; unset($p['wavelog']);
        $set->execute([json_encode($p), $row['id']]);
    }
}

function legacy_drop_columns(PDO $pdo): void
{
    $columns = legacy_columns($pdo); $extra = legacy_extra_columns($columns);
    if (isset($columns['qsl_log_qsos']['sync_state']) && $pdo->query("SHOW INDEX FROM qsl_log_qsos WHERE Key_name='idx_log_state'")->fetch()) $pdo->exec('ALTER TABLE qsl_log_qsos DROP INDEX idx_log_state');
    foreach ($extra as $table => $names) $pdo->exec("ALTER TABLE `$table` " . implode(',', array_map(static fn($c) => "DROP COLUMN `$c`", $names)));
}

function legacy_cleanup(PDO $pdo): void
{
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    try { foreach (legacy_leftovers(legacy_columns($pdo)) as $table) $pdo->exec("DROP TABLE IF EXISTS `$table`"); }
    finally { $pdo->exec('SET FOREIGN_KEY_CHECKS=1'); }
}
