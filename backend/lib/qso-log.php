<?php
declare(strict_types=1);
// Local full QSO log: a complete mirror of the authorised Wavelog stations (every column kept in `raw`),
// pulled in batches and compared by row fingerprint. This site's copy is the primary one (pages read it; changes made
// here are written to Wavelog), and the pull keeps it in step with what is logged or changed in Wavelog itself.
require_once __DIR__ . '/wavelog-receipt.php';
require_once __DIR__ . '/oqrs.php';

const QSO_LOG_COLUMNS = [
    'station_id' => 'station_id', 'COL_CALL' => 'call_sign', 'COL_TIME_ON' => 'time_on', 'COL_BAND' => 'band', 'COL_MODE' => 'mode',
    'COL_SUBMODE' => 'submode', 'COL_FREQ' => 'freq_hz', 'COL_FREQ_RX' => 'freq_rx_hz', 'COL_RST_SENT' => 'rst_sent', 'COL_RST_RCVD' => 'rst_rcvd',
    'COL_GRIDSQUARE' => 'gridsquare', 'COL_QSL_SENT' => 'qsl_sent', 'COL_QSLSDATE' => 'qsl_sent_date', 'COL_QSL_RCVD' => 'qsl_rcvd',
    'COL_QSLRDATE' => 'qsl_rcvd_date', 'COL_EQSL_QSL_RCVD' => 'eqsl_rcvd', 'COL_EQSL_QSLRDATE' => 'eqsl_rcvd_date',
];

function qso_log_table(array $bridge): string {
    $table = $bridge['qso_table'] ?? 'TABLE_HRD_CONTACTS_V01';
    if (!is_string($table) || !preg_match('/^[A-Za-z0-9_]+$/D', $table)) throw new InvalidArgumentException('QSO 表名无效。');
    return $table;
}

function qso_log_stations(array $bridge): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $bridge['station_ids'] ?? []), static fn($id) => $id > 0)));
    if (!$ids) throw new InvalidArgumentException('尚未配置可读取的台站。');
    sort($ids); return $ids;
}

function qso_log_scope(array $bridge): string {
    return hash('sha256', json_encode([receipt_source($bridge), qso_log_table($bridge), qso_log_stations($bridge)], JSON_THROW_ON_ERROR));
}

/** Normalised local columns + full raw row + fingerprint for one Wavelog row. */
function qso_log_normalise(array $row): array {
    $raw = array_filter($row, static fn($v) => $v !== null && $v !== '');
    ksort($raw);
    $json = json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    $out = ['raw' => $json, 'row_hash' => hash('sha256', $json)];
    foreach (QSO_LOG_COLUMNS as $remote => $local) {
        $value = $row[$remote] ?? null;
        if (in_array($local, ['freq_hz', 'freq_rx_hz'], true)) $out[$local] = is_numeric($value) ? (int) $value : null;
        elseif (in_array($local, ['qsl_sent_date', 'qsl_rcvd_date', 'eqsl_rcvd_date'], true)) $out[$local] = is_string($value) && preg_match('/^[1-9][0-9]{3}-/', $value) ? $value : null;
        elseif ($local === 'station_id') $out[$local] = (int) $value;
        else $out[$local] = mb_substr(trim((string) $value), 0, $local === 'call_sign' ? 32 : ($local === 'time_on' ? 19 : 20));
    }
    $out['call_sign'] = strtoupper($out['call_sign']);
    if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D', $out['time_on'])) $out['time_on'] = '1900-01-01 00:00:00';
    return $out;
}

function qso_log_record_run(PDO $local, string $scope, string $source, array $values): void {
    $columns = array_keys($values);
    $local->prepare('INSERT INTO qsl_log_sync_runs (scope,source,' . implode(',', $columns) . ') VALUES (?,?' . str_repeat(',?', count($columns)) . ') ON DUPLICATE KEY UPDATE '
        . implode(',', array_map(static fn($c) => "$c=VALUES($c)", $columns)))->execute(array_merge([$scope, $source], array_values($values)));
}

/**
 * Pulls the QSOs of the authorised stations into the local mirror (all of them, or with $from only rows with a
 * higher Wavelog id: the quick pull when the change check saw only new rows). Returns counts.
 * Throws InvalidArgumentException('QSO_LOG_BUSY') when another sync for the same scope is running.
 */
function qso_log_pull(PDO $local, PDO $remote, array $bridge, int $batch = 500, int $from = 0): array {
    $source = receipt_source($bridge); $scope = qso_log_scope($bridge); $table = qso_log_table($bridge); $stations = qso_log_stations($bridge);
    $lockName = 'qsl-log-' . substr($scope, 0, 48);
    $lock = $local->prepare('SELECT GET_LOCK(?,0)'); $lock->execute([$lockName]);
    if ((int) $lock->fetchColumn() !== 1) throw new InvalidArgumentException('QSO_LOG_BUSY');
    $stats = ['total' => 0, 'inserted' => 0, 'updated' => 0, 'remote_deleted' => 0];
    try {
        qso_log_record_run($local, $scope, $source, ['started_at' => gmdate('Y-m-d H:i:s'), 'status' => 'running', 'error' => '']);
        $known = [];
        // Includes local-origin rows already linked to a Wavelog id, so they are updated rather than re-counted.
        $s = $local->prepare('SELECT remote_id,row_hash,sync_state FROM qsl_log_qsos WHERE source=? AND remote_id IS NOT NULL');
        $s->execute([$source]);
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $row) $known[(int) $row['remote_id']] = [$row['row_hash'], $row['sync_state']];
        $seen = [];
        $placeholders = implode(',', array_fill(0, count($stations), '?'));
        $read = $remote->prepare("SELECT * FROM `$table` WHERE station_id IN ($placeholders) AND COL_PRIMARY_KEY > ? ORDER BY COL_PRIMARY_KEY LIMIT " . max(1, $batch));
        $columns = 'source,remote_id,origin,sync_state,' . implode(',', QSO_LOG_COLUMNS) . ',raw,row_hash,sync_error';
        $cursor = max(0, $from);
        do {
            $read->execute(array_merge($stations, [$cursor])); $rows = $read->fetchAll(PDO::FETCH_ASSOC);
            $values = []; $params = [];
            foreach ($rows as $row) {
                $id = (int) $row['COL_PRIMARY_KEY']; $cursor = $id; $seen[$id] = true; $stats['total']++;
                $n = qso_log_normalise($row);
                $old = $known[$id] ?? null;
                if ($old && $old[0] === $n['row_hash'] && $old[1] === 'synced') continue;
                $old ? $stats['updated']++ : $stats['inserted']++;
                $values[] = '(' . implode(',', array_fill(0, 4 + count(QSO_LOG_COLUMNS) + 3, '?')) . ')';
                array_push($params, $source, $id, 'wavelog', 'synced');
                foreach (QSO_LOG_COLUMNS as $localColumn) $params[] = $n[$localColumn];
                array_push($params, $n['raw'], $n['row_hash'], '');
            }
            if ($values) {
                $update = implode(',', array_map(static fn($c) => "$c=VALUES($c)", array_merge(['sync_state'], array_values(QSO_LOG_COLUMNS), ['raw', 'row_hash', 'sync_error'])));
                $local->prepare("INSERT INTO qsl_log_qsos ($columns) VALUES " . implode(',', $values) . " ON DUPLICATE KEY UPDATE $update")->execute($params);
            }
        } while (count($rows) === $batch);
        // QSOs that disappeared from Wavelog are kept locally but flagged (only a full pull can tell).
        $gone = $from > 0 ? [] : array_keys(array_filter($known, static fn($v, $id) => !isset($seen[$id]) && $v[1] === 'synced', ARRAY_FILTER_USE_BOTH));
        foreach (array_chunk($gone, 500) as $chunk) {
            $u = $local->prepare("UPDATE qsl_log_qsos SET sync_state='remote_deleted' WHERE source=? AND remote_id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ')');
            $u->execute(array_merge([$source], $chunk)); $stats['remote_deleted'] += $u->rowCount();
        }
        qso_log_record_run($local, $scope, $source, ['finished_at' => gmdate('Y-m-d H:i:s'), 'status' => 'ok'] + ($from > 0 ? array_diff_key($stats, ['total' => 0]) : $stats) + ['error' => '']);
        return $stats;
    } catch (Throwable $error) {
        $message = $error instanceof InvalidArgumentException ? $error->getMessage() : receipt_db_problem($error, 'QSO 日志同步')['message'];
        try { qso_log_record_run($local, $scope, $source, ['finished_at' => gmdate('Y-m-d H:i:s'), 'status' => 'failed', 'error' => mb_substr($message, 0, 500)]); } catch (Throwable $ignored) {}
        throw $error;
    } finally {
        try { $local->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]); } catch (Throwable $ignored) {}
    }
}

function qso_log_status(PDO $local, array $bridge): array {
    $source = receipt_source($bridge); $scope = qso_log_scope($bridge);
    $counts = ['synced' => 0, 'pending_push' => 0, 'push_failed' => 0, 'remote_deleted' => 0];
    $s = $local->prepare('SELECT sync_state,COUNT(*) n FROM qsl_log_qsos WHERE source=? GROUP BY sync_state'); $s->execute([$source]);
    foreach ($s->fetchAll(PDO::FETCH_KEY_PAIR) as $state => $n) $counts[$state] = (int) $n;
    $s = $local->prepare('SELECT started_at,finished_at,status,total,inserted,updated,remote_deleted,error FROM qsl_log_sync_runs WHERE scope=?'); $s->execute([$scope]);
    $run = $s->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($run) foreach (['started_at', 'finished_at'] as $k) $run[$k] = $run[$k] ? str_replace(' ', 'T', $run[$k]) . 'Z' : null;
    return ['counts' => $counts, 'total' => array_sum($counts), 'last_run' => $run, 'stale' => !$run || !$run['finished_at'] || strtotime($run['finished_at']) < time() - 600];
}

/**
 * WHERE parts and parameters for the log views: authorised stations (or the requested ones), UTC time range
 * (qso_since / qso_until: YYYY-MM-DD or YYYY-MM-DD HH:mm, until inclusive), band, mode and a call-sign keyword.
 */
function qso_log_filter(array $bridge, array $query, string $keyword = ''): array {
    $ids = qso_log_stations($bridge);
    if (isset($query['station_id'])) {
        $requested = array_map('intval', preg_split('/[\s,]+/', trim((string) $query['station_id']), -1, PREG_SPLIT_NO_EMPTY));
        if (!$requested || array_diff($requested, $ids)) throw new InvalidArgumentException('请求的台站不在授权范围内。');
        $ids = $requested;
    }
    $where = ['source=?', "sync_state<>'remote_deleted'", 'station_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'];
    $params = array_merge([receipt_source($bridge)], $ids);
    foreach (['qso_since' => '>=', 'qso_until' => '<'] as $key => $op) {
        if (!isset($query[$key])) continue;
        $value = str_replace('T', ' ', (string) $query[$key]);
        if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}( [0-9]{2}:[0-9]{2})?$/D', $value)) throw new InvalidArgumentException('通联时间格式应为 YYYY-MM-DD 或 YYYY-MM-DD HH:mm。');
        $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        if ($key === 'qso_until') $date = $date->modify(strlen($value) === 16 ? '+1 minute' : '+1 day');
        $where[] = "time_on $op ?"; $params[] = $date->format('Y-m-d H:i:s');
    }
    if (isset($query['band'])) { $where[] = 'band=?'; $params[] = $query['band']; }
    if (isset($query['mode'])) { $where[] = '(mode=? OR submode=?)'; $params[] = $query['mode']; $params[] = $query['mode']; }
    $keyword = $keyword !== '' ? $keyword : trim((string) ($query['callsign'] ?? ''));
    if ($keyword !== '') { $where[] = "call_sign LIKE ? ESCAPE '!'"; $params[] = '%' . strtr(strtoupper($keyword), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%'; }
    return [$where, $params];
}

/** Same filters and response shape as wavelog_database_query, served from the local mirror. */
function qso_log_query(PDO $local, array $bridge, string $resource, array $query, string $keyword): array {
    if (!in_array($resource, ['qso', 'confirmation'], true)) throw new InvalidArgumentException('不支持的日志类型。');
    [$where, $params] = qso_log_filter($bridge, $query, $keyword);
    if ($resource === 'confirmation') $where[] = "qsl_rcvd IN ('Y','V')";
    $page = max(1, min(100000, (int) ($query['page'] ?? 1))); $perPage = max(1, min(100, (int) ($query['per_page'] ?? 25))); $offset = ($page - 1) * $perPage;
    $from = ' FROM qsl_log_qsos WHERE ' . implode(' AND ', $where);
    $s = $local->prepare('SELECT COUNT(*)' . $from); $s->execute($params); $total = (int) $s->fetchColumn();
    $s = $local->prepare('SELECT remote_id AS id,station_id,time_on AS qso_date,call_sign AS `call`,freq_hz AS frequency_hz,freq_rx_hz AS frequency_rx_hz,band,mode,submode,rst_sent,rst_rcvd,gridsquare,qsl_rcvd_date AS confirmation_date,id AS local_id,sync_state,sync_error'
        . $from . ' ORDER BY time_on DESC,id DESC LIMIT ' . $perPage . ' OFFSET ' . $offset);
    $s->execute($params); $rows = $s->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $row['id'] = $row['id'] === null ? null : (int) $row['id']; $row['station_id'] = (int) $row['station_id']; $row['local_id'] = (int) $row['local_id'];
        if ($row['id'] !== null) unset($row['sync_error']);
        if ($resource === 'confirmation') { $row['qso_id'] = $row['id']; $row['type'] = 'qsl'; } else unset($row['confirmation_date']);
    }
    unset($row);
    return ['data' => $rows, 'meta' => ['page' => $page, 'per_page' => $perPage, 'count' => count($rows), 'total' => $total, 'total_pages' => (int) ceil($total / $perPage), 'has_more' => $offset + $perPage < $total, 'offline' => true]];
}
