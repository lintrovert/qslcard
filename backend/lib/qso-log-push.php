<?php
declare(strict_types=1);
// ADIF import into the local log and pushing locally created QSOs to Wavelog (API v2, POST /qso).
// Duplicate rule (owner's choice): same station + call + band + mode/submode within ±50 minutes -> link, never re-add.
require_once __DIR__ . '/qso-log.php';
require_once __DIR__ . '/adif.php';
require_once __DIR__ . '/qso-log-queue.php';

const QSO_LOG_DUP_SECONDS = 3000;

/** Nearest matching QSO id in a table that uses Wavelog's column names, or null. */
function qso_log_remote_match(PDO $remote, string $table, array $q, int $window = QSO_LOG_DUP_SECONDS): ?int {
    $s = $remote->prepare("SELECT COL_PRIMARY_KEY FROM `$table` WHERE station_id=? AND COL_CALL=? AND COL_BAND=? AND (COL_MODE=? OR COL_SUBMODE=?) AND COL_TIME_ON BETWEEN DATE_SUB(?, INTERVAL $window SECOND) AND DATE_ADD(?, INTERVAL $window SECOND) ORDER BY ABS(TIMESTAMPDIFF(SECOND, COL_TIME_ON, ?)) LIMIT 1");
    $s->execute([$q['station_id'], $q['call_sign'], $q['band'], $q['mode'], $q['mode'], $q['time_on'], $q['time_on'], $q['time_on']]);
    $id = $s->fetchColumn(); return $id === false ? null : (int) $id;
}

/** Same rule against the local mirror (any origin, not remotely deleted). */
function qso_log_local_match(PDO $local, string $source, array $q, int $window = QSO_LOG_DUP_SECONDS): ?int {
    $s = $local->prepare("SELECT id FROM qsl_log_qsos WHERE source=? AND sync_state<>'remote_deleted' AND station_id=? AND call_sign=? AND band=? AND (mode=? OR submode=?) AND time_on BETWEEN DATE_SUB(?, INTERVAL $window SECOND) AND DATE_ADD(?, INTERVAL $window SECOND) LIMIT 1");
    $s->execute([$source, $q['station_id'], $q['call_sign'], $q['band'], $q['mode'], $q['mode'], $q['time_on'], $q['time_on']]);
    $id = $s->fetchColumn(); return $id === false ? null : (int) $id;
}

/**
 * Parses and checks an ADIF file for one authorised station. With $commit=false nothing is written.
 * Returns counts plus up to 50 problem lines; new QSOs are stored as origin=local / pending_push.
 */
function qso_log_import_adif(PDO $local, array $bridge, string $adif, int $stationId, bool $commit): array {
    if (!in_array($stationId, qso_log_stations($bridge), true)) throw new InvalidArgumentException('请选择已授权的台站。');
    $parsed = adif_parse($adif);
    $source = receipt_source($bridge);
    $report = ['parsed' => count($parsed['records']), 'new' => 0, 'duplicates' => 0, 'invalid' => 0, 'problems' => []];
    $seen = []; $rows = [];
    foreach ($parsed['records'] as $index => $record) {
        try { $row = adif_record_to_local($record, $stationId); }
        catch (InvalidArgumentException $e) {
            $report['invalid']++;
            if (count($report['problems']) < 50) $report['problems'][] = ['record' => $index + 1, 'call' => mb_substr((string) ($record['CALL'] ?? ''), 0, 32), 'reason' => $e->getMessage()];
            continue;
        }
        $minute = intdiv(strtotime($row['time_on'] . ' UTC'), 60);
        $dupInFile = false;
        foreach ([$row['call_sign'] . '|' . $row['band'] . '|' . $row['mode']] as $key) {
            foreach ($seen[$key] ?? [] as $m) if (abs($m - $minute) * 60 <= QSO_LOG_DUP_SECONDS) { $dupInFile = true; break; }
            $seen[$key][] = $minute;
        }
        if ($dupInFile || qso_log_local_match($local, $source, $row)) { $report['duplicates']++; continue; }
        $report['new']++; $rows[] = $row;
    }
    if ($commit && $rows) {
        $local->beginTransaction();
        try {
            $columns = 'source,remote_id,origin,sync_state,' . implode(',', QSO_LOG_COLUMNS) . ',raw,row_hash,sync_error';
            $insert = $local->prepare("INSERT INTO qsl_log_qsos ($columns) VALUES (" . implode(',', array_fill(0, 4 + count(QSO_LOG_COLUMNS) + 3, '?')) . ')');
            foreach ($rows as $row) {
                $params = [$source, null, 'local', 'pending_push'];
                foreach (QSO_LOG_COLUMNS as $column) $params[] = $row[$column];
                array_push($params, $row['raw'], $row['row_hash'], '');
                $insert->execute($params);
            }
            $local->commit();
        } catch (Throwable $e) { $local->rollBack(); throw $e; }
    }
    $report['committed'] = $commit;
    return $report;
}

/** POST to Wavelog API v2. Returns [status, decoded body]. Never echoes the token. */
function qso_log_api_post(string $path, array $body): array { return qso_log_api_request('POST', $path, $body); }

/** One Wavelog API v2 request (POST / PATCH / DELETE). Returns [status, decoded body]; throws RuntimeException('WAVELOG_UNREACHABLE') when no answer. */
function qso_log_api_request(string $method, string $path, ?array $body = null): array {
    $config = app_config()['wavelog'] ?? [];
    require_once __DIR__ . '/wavelog.php';
    $base = wavelog_urls()['base_url'];
    if (parse_url($base, PHP_URL_SCHEME) !== 'https' || empty($config['token'])) throw new InvalidArgumentException($method === 'POST' ? '推送需要配置 Wavelog HTTPS 地址和具有 qso:write 权限的 API v2 密钥。' : '修改或删除 Wavelog 中的 QSO 需要配置 Wavelog HTTPS 地址和 API v2 密钥（修改需 qso:write，删除需 qso:delete 权限）。');
    $curl = curl_init($base . $path);
    if (!empty($config['managed']) && empty($config['trusted'])) {
        require_once __DIR__ . '/integration-settings.php'; $host = parse_url($base, PHP_URL_HOST); $ip = integration_public_ips($host)[0];
        curl_setopt($curl, CURLOPT_RESOLVE, [$host . ':' . (parse_url($base, PHP_URL_PORT) ?: 443) . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)]);
    }
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 60, CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'Authorization: Bearer ' . $config['token']]]);
    if ($body !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    $raw = curl_exec($curl); $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE); curl_close($curl);
    if ($raw === false) throw new RuntimeException('WAVELOG_UNREACHABLE');
    return [$status, json_decode((string) $raw, true)];
}

/** Local row -> Wavelog API v2 JSON QSO (freq in Hz, every stored ADIF field passed through in lowercase). */
function qso_log_api_qso(array $row): array {
    $fields = adif_from_local_row($row);
    $out = [];
    foreach ($fields as $name => $value) {
        $key = strtolower((string) $name);
        if (in_array($key, ['qso_date', 'time_on', 'freq', 'freq_rx', 'station_callsign', 'my_gridsquare', 'operator', 'owner_callsign'], true)) continue;
        $out[$key] = (string) $value;
    }
    $out['call'] = $row['call_sign']; $out['band'] = $row['band']; $out['mode'] = $row['mode'];
    $out['qso_date'] = substr($row['time_on'], 0, 10); $out['time_on'] = substr($row['time_on'], 11, 8);
    if (!empty($row['freq_hz'])) $out['freq'] = (string) $row['freq_hz'];
    if (!empty($row['freq_rx_hz'])) $out['freq_rx'] = (string) $row['freq_rx_hz'];
    return $out;
}

/** Link a local-origin row to an existing Wavelog QSO; a mirror row already holding that id absorbs it. */
function qso_log_link(PDO $local, string $source, array $row, int $remoteId, string $how): void {
    $s = $local->prepare('SELECT id FROM qsl_log_qsos WHERE source=? AND remote_id=?'); $s->execute([$source, $remoteId]);
    $holder = $s->fetchColumn();
    if ($holder !== false && (int) $holder !== (int) $row['id']) {
        $local->prepare('DELETE FROM qsl_log_qsos WHERE id=? AND origin=\'local\'')->execute([$row['id']]);
        business_audit($local, 'qso_push', 'qso', (string) $remoteId, ['call_sign' => $row['call_sign'], 'status' => 'merged_' . $how]);
        return;
    }
    $local->prepare("UPDATE qsl_log_qsos SET remote_id=?,sync_state='synced',sync_error='' WHERE id=?")->execute([$remoteId, $row['id']]);
    business_audit($local, 'qso_push', 'qso', (string) $remoteId, ['call_sign' => $row['call_sign'], 'status' => $how]);
}

/**
 * Pushes pending local QSOs: link existing (±50 min) first, then create the rest in bulk and link by exact minute.
 * $post defaults to the real API; tests inject a fake. $only limits the push to these local row ids. Returns counts.
 */
function qso_log_push(PDO $local, PDO $remote, array $bridge, ?callable $post = null, int $limit = 500, array $only = []): array {
    $post = $post ?? 'qso_log_api_post';
    $source = receipt_source($bridge); $table = qso_log_table($bridge); $stations = qso_log_stations($bridge);
    $stats = ['linked' => 0, 'created' => 0, 'failed' => 0];
    $only = array_values(array_unique(array_map('intval', $only)));
    $s = $local->prepare("SELECT * FROM qsl_log_qsos WHERE source=? AND origin='local' AND remote_id IS NULL AND sync_state IN ('pending_push','push_failed')"
        . ($only ? ' AND id IN (' . implode(',', array_fill(0, count($only), '?')) . ')' : '') . ' ORDER BY id LIMIT ' . max(1, $limit));
    $s->execute(array_merge([$source], $only)); $pending = $s->fetchAll(PDO::FETCH_ASSOC);
    $toCreate = [];
    foreach ($pending as $row) {
        if (!in_array((int) $row['station_id'], $stations, true)) { $local->prepare("UPDATE qsl_log_qsos SET sync_state='push_failed',sync_error=? WHERE id=?")->execute(['台站不在授权范围内', $row['id']]); $stats['failed']++; continue; }
        $match = qso_log_remote_match($remote, $table, $row);
        if ($match) { qso_log_link($local, $source, $row, $match, 'linked'); $stats['linked']++; }
        else $toCreate[(int) $row['station_id']][] = $row;
    }
    foreach ($toCreate as $stationId => $rows) {
        foreach (array_chunk($rows, 100) as $chunk) {
            try {
                [$status, $body] = $post('/qso', ['import_type' => 'json', 'station_profile_id' => $stationId, 'qsos' => array_map('qso_log_api_qso', $chunk)]);
                if (!in_array($status, [200, 201], true)) {
                    $message = in_array($status, [401, 403], true) ? 'Wavelog 拒绝写入（需要 qso:write 权限）' : ('Wavelog 返回 ' . $status . '：' . mb_substr((string) ($body['error']['message'] ?? ''), 0, 200));
                    throw new RuntimeException($message);
                }
                foreach ($chunk as $row) {
                    $id = qso_log_remote_match($remote, $table, $row, 59);   // Wavelog's own rule is the same minute
                    if ($id) { qso_log_link($local, $source, $row, $id, 'created'); $stats['created']++; }
                    else { $local->prepare("UPDATE qsl_log_qsos SET sync_state='push_failed',sync_error=? WHERE id=?")->execute(['Wavelog 未导入此 QSO：' . mb_substr(implode(' ', array_map('strval', (array) ($body['data']['messages'] ?? []))), 0, 400), $row['id']]); $stats['failed']++; }
                }
            } catch (Throwable $error) {
                $message = $error instanceof RuntimeException && $error->getMessage() !== 'WAVELOG_UNREACHABLE' ? $error->getMessage() : '暂时无法连接 Wavelog，可稍后重新推送';
                if ($error instanceof InvalidArgumentException) $message = $error->getMessage();
                $ids = array_column($chunk, 'id');
                $local->prepare("UPDATE qsl_log_qsos SET sync_state='push_failed',sync_error=? WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')')->execute(array_merge([mb_substr($message, 0, 500)], $ids));
                $stats['failed'] += count($chunk);
            }
        }
    }
    return $stats;
}

/**
 * Pull from Wavelog (automatic or manual). Pushing local QSOs to Wavelog only happens when $push is true,
 * which only the explicit "推送至 Wavelog" action passes; it pushes first, then pulls so linked rows refresh.
 * Both steps run under the per-scope lock (GET_LOCK is re-entrant on the same connection).
 */
function qso_log_sync(PDO $local, PDO $remote, array $bridge, ?callable $post = null, bool $push = false): array {
    $lockName = 'qsl-log-' . substr(qso_log_scope($bridge), 0, 48);
    $lock = $local->prepare('SELECT GET_LOCK(?,0)'); $lock->execute([$lockName]);
    if ((int) $lock->fetchColumn() !== 1) throw new InvalidArgumentException('QSO_LOG_BUSY');
    try {
        // Receipt changes saved while Wavelog was offline are written back first (Wavelog wins on conflict).
        $receipts = qso_log_replay_receipts($local, $remote, $bridge);
        // LogBook additions, edits and deletions saved while Wavelog was unreachable go next (same rule).
        require_once __DIR__ . '/qso-log-edit.php';
        $edits = qso_log_replay_edits($local, $remote, $bridge, null, $post);
        if (!$push) return ['receipts' => $receipts, 'edits' => $edits] + qso_log_pull($local, $remote, $bridge);
        $pushed = ['linked' => 0, 'created' => 0, 'failed' => 0];
        $s = $local->prepare("SELECT COUNT(*) FROM qsl_log_qsos WHERE source=? AND origin='local' AND remote_id IS NULL AND sync_state IN ('pending_push','push_failed')");
        $s->execute([receipt_source($bridge)]);
        if ((int) $s->fetchColumn() > 0) $pushed = qso_log_push($local, $remote, $bridge, $post);
        return ['push' => $pushed, 'receipts' => $receipts, 'edits' => $edits] + qso_log_pull($local, $remote, $bridge);
    } finally {
        try { $local->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]); } catch (Throwable $ignored) {}
    }
}
