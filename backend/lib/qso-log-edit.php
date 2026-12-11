<?php
declare(strict_types=1);
// LogBook editing: add, edit and delete QSOs. Wavelog stays the primary log, so every change is written to it:
// edits and deletions of Wavelog QSOs go through Wavelog API v2 (PATCH / DELETE /qso/{id}); a new QSO is stored in
// the local log and pushed at once (POST /qso, the same path as ADIF imports, with the ±50 minute duplicate rule).
// While Wavelog cannot be reached the change is applied to the local log and queued in qsl_log_edit_queue; before
// every pull (automatic or manual) the queue is replayed under the sync lock. Conflict rule as for receipts:
// Wavelog wins — a queued edit or deletion is written only while Wavelog still holds the values it was based on.
require_once __DIR__ . '/qso-log-push.php';
require_once __DIR__ . '/business-audit.php';

const QSO_EDIT_TEXT = ['name' => ['COL_NAME', 'NAME', 64], 'qth' => ['COL_QTH', 'QTH', 64], 'comment' => ['COL_COMMENT', 'COMMENT', 255], 'notes' => ['COL_NOTES', 'NOTES', 1000]];
const QSO_EDIT_KEYS = ['station_id', 'call', 'time_on', 'band', 'freq_hz', 'freq_rx_hz', 'mode', 'submode', 'rst_sent', 'rst_rcvd', 'gridsquare', 'tx_pwr', 'name', 'qth', 'comment', 'notes'];

/** Editable values of a Wavelog row (COL_* columns). */
function qso_edit_from_wavelog(array $w): array {
    $hz = static fn($v) => is_numeric($v) && (float) $v > 0 ? (int) $v : null;
    $f = ['station_id' => (int) ($w['station_id'] ?? 0), 'call' => strtoupper(trim((string) ($w['COL_CALL'] ?? ''))), 'time_on' => substr((string) ($w['COL_TIME_ON'] ?? ''), 0, 19),
        'band' => strtolower(trim((string) ($w['COL_BAND'] ?? ''))), 'freq_hz' => $hz($w['COL_FREQ'] ?? null), 'freq_rx_hz' => $hz($w['COL_FREQ_RX'] ?? null),
        'mode' => strtoupper(trim((string) ($w['COL_MODE'] ?? ''))), 'submode' => strtoupper(trim((string) ($w['COL_SUBMODE'] ?? ''))),
        'rst_sent' => trim((string) ($w['COL_RST_SENT'] ?? '')), 'rst_rcvd' => trim((string) ($w['COL_RST_RCVD'] ?? '')), 'gridsquare' => strtoupper(trim((string) ($w['COL_GRIDSQUARE'] ?? ''))),
        'tx_pwr' => is_numeric($w['COL_TX_PWR'] ?? null) ? (string) (0 + $w['COL_TX_PWR']) : ''];
    foreach (QSO_EDIT_TEXT as $key => [$column]) $f[$key] = trim((string) ($w[$column] ?? ''));
    return $f;
}

/** Editable values of a local log row (the normalised columns hold the latest state; details come from `raw`). */
function qso_edit_from_local(array $row): array {
    $raw = json_decode((string) $row['raw'], true) ?: [];
    if (isset($raw['adif']) && is_array($raw['adif'])) {
        $a = $raw['adif'];
        $f = ['tx_pwr' => is_numeric($a['TX_PWR'] ?? null) ? (string) (0 + $a['TX_PWR']) : ''];
        foreach (QSO_EDIT_TEXT as $key => [, $name]) $f[$key] = trim((string) ($a[$name] ?? ''));
    } else $f = qso_edit_from_wavelog($raw);
    return array_merge($f, ['station_id' => (int) $row['station_id'], 'call' => (string) $row['call_sign'], 'time_on' => substr((string) $row['time_on'], 0, 19),
        'band' => (string) $row['band'], 'freq_hz' => $row['freq_hz'] !== null ? (int) $row['freq_hz'] : null, 'freq_rx_hz' => $row['freq_rx_hz'] !== null ? (int) $row['freq_rx_hz'] : null,
        'mode' => (string) $row['mode'], 'submode' => (string) $row['submode'], 'rst_sent' => (string) $row['rst_sent'], 'rst_rcvd' => (string) $row['rst_rcvd'], 'gridsquare' => (string) $row['gridsquare']]);
}

/** Checks the editor's form. Times are UTC "YYYY-MM-DD HH:mm[:ss]", frequencies in MHz. */
function qso_edit_input(array $in, array $stations): array {
    $text = static fn(string $key, int $max) => mb_substr(trim((string) (is_scalar($in[$key] ?? null) ? $in[$key] : '')), 0, $max);
    $call = strtoupper($text('call', 40));
    if (!preg_match('/^[A-Z0-9][A-Z0-9\/]{1,31}$/D', $call)) throw new InvalidArgumentException('呼号无效。');
    $time = str_replace('T', ' ', $text('time_on', 19));
    if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}$/D', $time)) $time .= ':00';
    $stamp = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $time, new DateTimeZone('UTC'));
    if (!$stamp || $stamp->format('Y-m-d H:i:s') !== $time || (int) $stamp->format('Y') < 1900 || $stamp->getTimestamp() > time() + 86400) throw new InvalidArgumentException('通联时间无效或晚于今天（UTC）。');
    $mhz = static function ($value, string $message): ?int {
        $value = trim((string) (is_scalar($value) ? $value : ''));
        if ($value === '') return null;
        if (!is_numeric($value) || (float) $value <= 0 || (float) $value > 300000) throw new InvalidArgumentException($message);
        return (int) round((float) $value * 1000000);
    };
    $freq = $mhz($in['freq_mhz'] ?? '', '频率应为以 MHz 为单位的数值。'); $freqRx = $mhz($in['freq_rx_mhz'] ?? '', '接收频率应为以 MHz 为单位的数值。');
    $band = strtolower($text('band', 10)) ?: ($freq ? adif_band_for_mhz($freq / 1000000) : '');
    if (!in_array($band, array_column(ADIF_BANDS, 0), true)) throw new InvalidArgumentException('请选择波段，或填写频率由系统判断。');
    $mode = strtoupper($text('mode', 20)); $submode = strtoupper($text('submode', 20));
    if (!preg_match('/^[A-Z0-9-]{1,20}$/D', $mode)) throw new InvalidArgumentException('请填写模式（如 SSB、CW、FT8）。');
    if ($submode !== '' && !preg_match('/^[A-Z0-9-]{1,20}$/D', $submode)) throw new InvalidArgumentException('子模式无效。');
    $grid = strtoupper($text('gridsquare', 12));
    if ($grid !== '' && !preg_match('/^[A-R]{2}[0-9]{2}([A-X]{2}([0-9]{2})?)?$/D', $grid)) throw new InvalidArgumentException('网格应为 4、6 或 8 位梅登黑德网格，如 OM89 或 OM89XP。');
    $power = $text('tx_pwr', 12);
    if ($power !== '' && (!is_numeric($power) || (float) $power < 0 || (float) $power > 100000)) throw new InvalidArgumentException('发射功率应为瓦数。');
    $station = (int) (is_scalar($in['station_id'] ?? null) ? $in['station_id'] : 0);
    if (!in_array($station, $stations, true)) throw new InvalidArgumentException('请选择已授权的台站。');
    $out = ['station_id' => $station, 'call' => $call, 'time_on' => $time, 'band' => $band, 'freq_hz' => $freq, 'freq_rx_hz' => $freqRx, 'mode' => $mode, 'submode' => $submode,
        'rst_sent' => $text('rst_sent', 10), 'rst_rcvd' => $text('rst_rcvd', 10), 'gridsquare' => $grid, 'tx_pwr' => $power === '' ? '' : (string) (0 + $power)];
    foreach (QSO_EDIT_TEXT as $key => [, , $max]) $out[$key] = $text($key, $max);
    return $out;
}

/** Form values -> ADIF field map (for a new local QSO). */
function qso_edit_adif(array $q): array {
    $mhz = static fn(?int $hz) => $hz ? rtrim(rtrim(sprintf('%.6f', $hz / 1000000), '0'), '.') : '';
    $fields = ['CALL' => $q['call'], 'QSO_DATE' => str_replace('-', '', substr($q['time_on'], 0, 10)), 'TIME_ON' => str_replace(':', '', substr($q['time_on'], 11, 8)),
        'BAND' => $q['band'], 'MODE' => $q['mode'], 'SUBMODE' => $q['submode'], 'FREQ' => $mhz($q['freq_hz']), 'FREQ_RX' => $mhz($q['freq_rx_hz']),
        'RST_SENT' => $q['rst_sent'], 'RST_RCVD' => $q['rst_rcvd'], 'GRIDSQUARE' => $q['gridsquare'], 'TX_PWR' => $q['tx_pwr']];
    foreach (QSO_EDIT_TEXT as $key => [, $name]) $fields[$name] = $q[$key];
    return array_filter($fields, static fn($v) => $v !== '' && $v !== null);
}

/** Changed fields as a Wavelog API v2 PATCH body (date and time always together; frequencies in Hz). */
function qso_edit_patch(array $old, array $new): array {
    $body = [];
    if ($new['call'] !== $old['call']) $body['call'] = $new['call'];
    if ($new['time_on'] !== $old['time_on']) { $body['qso_date'] = substr($new['time_on'], 0, 10); $body['time_on'] = str_replace(':', '', substr($new['time_on'], 11, 8)); }
    if ($new['band'] !== $old['band']) $body['band'] = $new['band'];
    if ($new['mode'] !== $old['mode'] || $new['submode'] !== $old['submode']) $body['mode'] = $new['submode'] !== '' ? $new['submode'] : $new['mode'];   // Wavelog splits mode / submode
    foreach (['freq_hz' => 'freq', 'freq_rx_hz' => 'freq_rx'] as $key => $api) if ($new[$key] !== null && $new[$key] !== $old[$key]) $body[$api] = $new[$key];
    foreach (['rst_sent', 'rst_rcvd', 'gridsquare', 'name', 'qth', 'comment', 'notes'] as $key) if ($new[$key] !== $old[$key]) $body[$key] = $new[$key];
    if ($new['tx_pwr'] !== $old['tx_pwr']) $body['tx_pwr'] = $new['tx_pwr'] === '' ? null : (float) $new['tx_pwr'];
    if ($new['station_id'] !== $old['station_id']) $body['station_profile_id'] = $new['station_id'];
    return $body;
}

/** Form keys a PATCH body touches (to keep the matching "before" values as the conflict base). */
function qso_edit_changed_keys(array $old, array $new): array {
    return array_values(array_filter(QSO_EDIT_KEYS, static fn($k) => $new[$k] !== $old[$k] && !(in_array($k, ['freq_hz', 'freq_rx_hz'], true) && $new[$k] === null)));
}

/** Reference of a log row: "r<Wavelog id>" or "l<local id>" (a QSO that is not in Wavelog yet). */
function qso_edit_ref(string $ref): array {
    if (!preg_match('/^([rl])([1-9][0-9]{0,18})$/D', $ref, $m)) throw new InvalidArgumentException('QSO 编号无效。');
    return [$m[1] === 'r' ? 'remote' : 'local', (int) $m[2]];
}

function qso_edit_remote_row(PDO $remote, array $bridge, int $id): ?array {
    $table = qso_log_table($bridge); $stations = qso_log_stations($bridge);
    $s = $remote->prepare("SELECT * FROM `$table` WHERE COL_PRIMARY_KEY=? AND station_id IN (" . implode(',', array_fill(0, count($stations), '?')) . ')');
    $s->execute(array_merge([$id], $stations)); $row = $s->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function qso_edit_mirror_row(PDO $local, array $bridge, string $kind, int $id): ?array {
    $source = receipt_source($bridge);
    $s = $kind === 'remote'
        ? $local->prepare("SELECT * FROM qsl_log_qsos WHERE source=? AND remote_id=? AND sync_state<>'remote_deleted'")
        : $local->prepare("SELECT * FROM qsl_log_qsos WHERE source=? AND id=? AND remote_id IS NULL AND origin='local'");
    $s->execute([$source, $id]); $row = $s->fetch(PDO::FETCH_ASSOC);
    return $row && in_array((int) $row['station_id'], qso_log_stations($bridge), true) ? $row : null;
}

/** Writes a Wavelog row into the local log (insert or refresh), as a pull would. */
function qso_edit_store_mirror(PDO $local, array $bridge, array $wavelogRow): void {
    $n = qso_log_normalise($wavelogRow);
    $columns = array_values(QSO_LOG_COLUMNS);
    $params = [receipt_source($bridge), (int) $wavelogRow['COL_PRIMARY_KEY'], 'wavelog', 'synced'];
    foreach ($columns as $column) $params[] = $n[$column];
    array_push($params, $n['raw'], $n['row_hash'], '');
    $update = implode(',', array_map(static fn($c) => "$c=VALUES($c)", array_merge(['sync_state'], $columns, ['raw', 'row_hash', 'sync_error'])));
    $local->prepare('INSERT INTO qsl_log_qsos (source,remote_id,origin,sync_state,' . implode(',', $columns) . ',raw,row_hash,sync_error) VALUES ('
        . implode(',', array_fill(0, count($params), '?')) . ") ON DUPLICATE KEY UPDATE $update")->execute($params);
}

/** Applies form values to a local log row (columns and the stored details); an empty fingerprint makes the next pull refresh it. */
function qso_edit_apply_local(PDO $local, array $row, array $q, bool $keepHash = false): void {
    $raw = json_decode((string) $row['raw'], true) ?: [];
    if (isset($raw['adif']) && is_array($raw['adif'])) {
        $adif = array_diff_key($raw['adif'], array_flip(['CALL', 'QSO_DATE', 'TIME_ON', 'BAND', 'MODE', 'SUBMODE', 'FREQ', 'FREQ_RX', 'RST_SENT', 'RST_RCVD', 'GRIDSQUARE', 'TX_PWR', 'NAME', 'QTH', 'COMMENT', 'NOTES']));
        $raw['adif'] = qso_edit_adif($q) + $adif; ksort($raw['adif']);
    } else {
        $set = ['station_id' => $q['station_id'], 'COL_CALL' => $q['call'], 'COL_TIME_ON' => $q['time_on'], 'COL_BAND' => $q['band'], 'COL_MODE' => $q['mode'], 'COL_SUBMODE' => $q['submode'],
            'COL_FREQ' => $q['freq_hz'], 'COL_FREQ_RX' => $q['freq_rx_hz'], 'COL_RST_SENT' => $q['rst_sent'], 'COL_RST_RCVD' => $q['rst_rcvd'], 'COL_GRIDSQUARE' => $q['gridsquare'], 'COL_TX_PWR' => $q['tx_pwr']];
        foreach (QSO_EDIT_TEXT as $key => [$column]) $set[$column] = $q[$key];
        foreach ($set as $key => $value) { if ($value === null || $value === '') unset($raw[$key]); else $raw[$key] = $value; }
        ksort($raw);
    }
    $json = json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    $local->prepare('UPDATE qsl_log_qsos SET station_id=?,call_sign=?,time_on=?,band=?,mode=?,submode=?,freq_hz=?,freq_rx_hz=?,rst_sent=?,rst_rcvd=?,gridsquare=?,raw=?,row_hash=? WHERE id=?')
        ->execute([$q['station_id'], $q['call'], $q['time_on'], $q['band'], $q['mode'], $q['submode'], $q['freq_hz'], $q['freq_rx_hz'], $q['rst_sent'], $q['rst_rcvd'], $q['gridsquare'],
            $json, $keepHash ? hash('sha256', $json) : '', $row['id']]);
}

/** Shipping record, reply plan or received-card images of a Wavelog QSO (a QSO with any of these cannot be deleted here). */
function qso_edit_links(PDO $local, int $remoteId): array {
    require_once __DIR__ . '/wavelog.php';
    $source = wavelog_source(); $links = [];
    $s = $local->prepare('SELECT card_id FROM qsl_wavelog_links WHERE source=? AND qso_id=? LIMIT 1'); $s->execute([$source, $remoteId]);
    if (($card = $s->fetchColumn()) !== false) $links['card_id'] = (int) $card;
    $s = $local->prepare('SELECT id FROM qsl_reply_plans WHERE source=? AND qso_id=? LIMIT 1'); $s->execute([$source, $remoteId]);
    if (($plan = $s->fetchColumn()) !== false) $links['plan_id'] = (int) $plan;
    $s = $local->prepare('SELECT COUNT(*) FROM qsl_qso_images i JOIN qsl_qso_receipts r ON r.id=i.receipt_id WHERE r.source=? AND r.qso_id=?'); $s->execute([$source, $remoteId]);
    if (($images = (int) $s->fetchColumn()) > 0) $links['images'] = $images;
    return $links;
}

/** Error for a refused Wavelog API answer ($delete: a deletion); temporary problems (rate limit, server error) count as "unreachable" and queue the change. */
function qso_edit_api_error(int $status, $body, bool $delete): Throwable {
    if ($status === 429 || $status >= 500 || $status === 0) return new RuntimeException('WAVELOG_UNREACHABLE');
    if (in_array($status, [401, 403], true)) return new InvalidArgumentException($delete ? 'Wavelog 拒绝删除：API v2 密钥需要 qso:delete 权限（在 Wavelog 的 API 令牌设置中勾选）。' : 'Wavelog 拒绝修改：API v2 密钥需要 qso:write 权限（在 Wavelog 的 API 令牌设置中勾选）。');
    $detail = 'HTTP ' . $status . (is_array($body) && !empty($body['error']['message']) ? ' ' . mb_substr((string) $body['error']['message'], 0, 300) : '');
    return new InvalidArgumentException(($delete ? 'Wavelog 拒绝删除：' : 'Wavelog 拒绝修改：') . $detail);
}

function qso_edit_is_unreachable(Throwable $error): bool {
    return ($error instanceof RuntimeException && $error->getMessage() === 'WAVELOG_UNREACHABLE') || qso_log_is_unreachable($error);
}

/** Opens the editor: current values (from Wavelog itself when it can be read, else the local log) and what is linked to the QSO. */
function qso_edit_load(PDO $local, callable $remote, array $bridge, string $ref): array {
    [$kind, $id] = qso_edit_ref($ref);
    $out = ['ref' => $ref, 'origin' => $kind === 'remote' ? 'wavelog' : 'local', 'live' => false, 'links' => [], 'queued' => false, 'sync_state' => 'synced', 'sync_error' => ''];
    if ($kind === 'local') {
        $row = qso_edit_mirror_row($local, $bridge, 'local', $id);
        if (!$row) throw new InvalidArgumentException('找不到这条 QSO，可能已推送到 Wavelog 或已删除，请刷新日志。');
        return ['fields' => qso_edit_from_local($row), 'sync_state' => $row['sync_state'], 'sync_error' => $row['sync_error']] + $out;
    }
    $wavelog = null;
    try { $wavelog = qso_edit_remote_row($remote(), $bridge, $id); $out['live'] = true; }
    catch (Throwable $error) { if (!qso_log_is_unreachable($error)) throw $error; }
    if ($wavelog) $fields = qso_edit_from_wavelog($wavelog);
    else {
        if ($out['live']) throw new InvalidArgumentException('Wavelog 中已找不到这条 QSO（可能已删除或不在授权台站），请刷新日志。');
        $row = qso_edit_mirror_row($local, $bridge, 'remote', $id);
        if (!$row) throw new InvalidArgumentException('Wavelog 暂时无法连接，且本站日志中没有这条 QSO，无法离线修改。');
        $fields = qso_edit_from_local($row);
    }
    $s = $local->prepare("SELECT COUNT(*) FROM qsl_log_edit_queue WHERE source=? AND remote_id=? AND state='pending'"); $s->execute([receipt_source($bridge), $id]);
    return ['fields' => $fields, 'links' => qso_edit_links($local, $id), 'queued' => (int) $s->fetchColumn() > 0] + $out;
}

/** Saves a queued change (one pending update per QSO: later edits merge in, the first "before" values stay the base). */
function qso_edit_queue_update(PDO $local, array $bridge, int $remoteId, array $old, array $new): string {
    $source = receipt_source($bridge); $keys = qso_edit_changed_keys($old, $new);
    $s = $local->prepare("SELECT id,base,changes FROM qsl_log_edit_queue WHERE source=? AND remote_id=? AND kind='update' AND state='pending' FOR UPDATE");
    $s->execute([$source, $remoteId]); $existing = $s->fetch(PDO::FETCH_ASSOC);
    $base = $existing ? (json_decode($existing['base'], true) ?: []) : [];
    foreach ($keys as $key) if (!array_key_exists($key, $base)) $base[$key] = $old[$key];
    $changes = array_intersect_key($new, $base);
    if ($changes == $base) {   // edited back to what Wavelog had: nothing left to write
        if ($existing) $local->prepare("UPDATE qsl_log_edit_queue SET state='discarded',reason=?,resolved_at=UTC_TIMESTAMP() WHERE id=?")->execute(['离线期间已改回原值，无需写回', $existing['id']]);
        return 'unchanged';
    }
    $json = static fn(array $v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if ($existing) $local->prepare('UPDATE qsl_log_edit_queue SET base=?,changes=?,call_sign=?,qso_time=?,station_id=? WHERE id=?')->execute([$json($base), $json($changes), $new['call'], $new['time_on'], $new['station_id'], $existing['id']]);
    else $local->prepare("INSERT INTO qsl_log_edit_queue (source,kind,remote_id,station_id,call_sign,qso_time,base,changes) VALUES (?,'update',?,?,?,?,?,?)")
        ->execute([$source, $remoteId, $new['station_id'], $new['call'], $new['time_on'], $json($base), $json($changes)]);
    return 'queued';
}

/** An online change of a QSO replaces whatever was still queued for it from an outage. */
function qso_edit_supersede(PDO $local, array $bridge, int $remoteId): void {
    $local->prepare("UPDATE qsl_log_edit_queue SET state='discarded',reason=?,resolved_at=UTC_TIMESTAMP() WHERE source=? AND remote_id=? AND state='pending'")
        ->execute(['联网后已重新修改，离线修改不再写回', receipt_source($bridge), $remoteId]);
}

/**
 * Saves the editor. Returns ['state' => saved | queued | unchanged, 'ref' => …]. $call(method, path, body) defaults to
 * the real Wavelog API (tests inject a fake).
 */
function qso_edit_update(PDO $local, callable $remote, array $bridge, string $ref, array $input, ?callable $call = null): array {
    $call = $call ?? 'qso_log_api_request';
    [$kind, $id] = qso_edit_ref($ref);
    $new = qso_edit_input($input, qso_log_stations($bridge));
    if ($kind === 'local') {
        $local->beginTransaction();
        try {
            $row = qso_edit_mirror_row($local, $bridge, 'local', $id);
            if (!$row) throw new InvalidArgumentException('找不到这条 QSO，可能已推送到 Wavelog 或已删除，请刷新日志。');
            $old = qso_edit_from_local($row);
            if (!qso_edit_changed_keys($old, $new)) { $local->rollBack(); return ['state' => 'unchanged', 'ref' => $ref]; }
            qso_edit_apply_local($local, $row, $new, true);
            business_audit($local, 'qso_edit', 'qso', $ref, ['call_sign' => $new['call'], 'fields' => qso_edit_changed_keys($old, $new)]);
            $local->commit();
        } catch (Throwable $error) { if ($local->inTransaction()) $local->rollBack(); throw $error; }
        return ['state' => 'saved', 'ref' => $ref];
    }
    $wavelog = null; $reachable = true;
    try { $pdo = $remote(); $wavelog = qso_edit_remote_row($pdo, $bridge, $id); if (!$wavelog) throw new InvalidArgumentException('Wavelog 中已找不到这条 QSO（可能已删除或不在授权台站），请刷新日志。'); }
    catch (InvalidArgumentException $missing) { throw $missing; }
    catch (Throwable $error) { if (!qso_log_is_unreachable($error)) throw $error; $reachable = false; }
    $mirror = qso_edit_mirror_row($local, $bridge, 'remote', $id);
    $old = $wavelog ? qso_edit_from_wavelog($wavelog) : ($mirror ? qso_edit_from_local($mirror) : null);
    if (!$old) throw new InvalidArgumentException('Wavelog 暂时无法连接，且本站日志中没有这条 QSO，无法离线修改。');
    $body = qso_edit_patch($old, $new);
    if (!$body) return ['state' => 'unchanged', 'ref' => $ref];
    if ($reachable) {
        try {
            [$status, $answer] = $call('PATCH', '/qso/' . $id, $body);
            if ($status === 404) throw new InvalidArgumentException('Wavelog 中已找不到这条 QSO（可能已删除或不在授权台站），请刷新日志。');
            if (!in_array($status, [200, 204], true)) throw qso_edit_api_error($status, $answer, false);
            $fresh = qso_edit_remote_row($pdo, $bridge, $id);
            $local->beginTransaction();
            try {
                if ($fresh) qso_edit_store_mirror($local, $bridge, $fresh);
                elseif ($mirror) qso_edit_apply_local($local, $mirror, $new);
                qso_edit_supersede($local, $bridge, $id);
                business_audit($local, 'qso_edit', 'qso', (string) $id, ['call_sign' => $new['call'], 'fields' => qso_edit_changed_keys($old, $new)]);
                $local->commit();
            } catch (Throwable $error) { if ($local->inTransaction()) $local->rollBack(); throw $error; }
            qso_edit_invalidate($bridge);
            return ['state' => 'saved', 'ref' => $ref];
        } catch (Throwable $error) { if (!qso_edit_is_unreachable($error)) throw $error; }
    }
    // Wavelog cannot be reached: keep the change locally and write it back later (Wavelog wins on conflict).
    if (!$mirror) throw new InvalidArgumentException('Wavelog 暂时无法连接，且本站日志中没有这条 QSO，无法离线修改。');
    $local->beginTransaction();
    try {
        $state = qso_edit_queue_update($local, $bridge, $id, $old, $new);
        qso_edit_apply_local($local, $mirror, $new);
        if ($state === 'queued') business_audit($local, 'qso_edit_queued', 'qso', (string) $id, ['call_sign' => $new['call'], 'fields' => qso_edit_changed_keys($old, $new)]);
        $local->commit();
    } catch (Throwable $error) { if ($local->inTransaction()) $local->rollBack(); throw $error; }
    return ['state' => $state === 'unchanged' ? 'saved' : 'queued', 'ref' => $ref];
}

/** Deletes a QSO (refused while a shipping record, reply plan or received-card image belongs to it). */
function qso_edit_delete(PDO $local, callable $remote, array $bridge, string $ref, ?callable $call = null): array {
    $call = $call ?? 'qso_log_api_request';
    [$kind, $id] = qso_edit_ref($ref); $source = receipt_source($bridge);
    if ($kind === 'local') {
        $row = qso_edit_mirror_row($local, $bridge, 'local', $id);
        if (!$row) throw new InvalidArgumentException('找不到这条 QSO，可能已推送到 Wavelog 或已删除，请刷新日志。');
        $local->beginTransaction();
        try {
            $local->prepare("DELETE FROM qsl_log_qsos WHERE id=? AND origin='local' AND remote_id IS NULL")->execute([$id]);
            $local->prepare("UPDATE qsl_log_edit_queue SET state='discarded',reason=?,resolved_at=UTC_TIMESTAMP() WHERE source=? AND local_id=? AND state='pending'")->execute(['QSO 已在推送前删除', $source, $id]);
            business_audit($local, 'qso_delete', 'qso', $ref, ['call_sign' => $row['call_sign']]);
            $local->commit();
        } catch (Throwable $error) { if ($local->inTransaction()) $local->rollBack(); throw $error; }
        return ['state' => 'deleted', 'ref' => $ref];
    }
    $links = qso_edit_links($local, $id);
    if (isset($links['card_id'])) throw new InvalidArgumentException('这条 QSO 已有寄送记录，请先删除寄送记录再删除 QSO。');
    if (isset($links['plan_id'])) throw new InvalidArgumentException('这条 QSO 已有回卡安排，请先在卡片寄送中删除回卡安排再删除 QSO。');
    if (isset($links['images'])) throw new InvalidArgumentException('这条 QSO 在本站有收卡图片，请先在「收卡与图片」中删除图片再删除 QSO。');
    $mirror = qso_edit_mirror_row($local, $bridge, 'remote', $id);
    $wavelog = null; $reachable = true;
    try { $wavelog = qso_edit_remote_row($remote(), $bridge, $id); }
    catch (Throwable $error) { if (!qso_log_is_unreachable($error)) throw $error; $reachable = false; }
    if ($reachable && !$wavelog) {   // already gone from Wavelog: drop the local copy too
        $local->prepare('DELETE FROM qsl_log_qsos WHERE source=? AND remote_id=?')->execute([$source, $id]);
        qso_edit_supersede($local, $bridge, $id);
        return ['state' => 'deleted', 'ref' => $ref];
    }
    $snapshot = $wavelog ? qso_edit_from_wavelog($wavelog) : ($mirror ? qso_edit_from_local($mirror) : null);
    if (!$snapshot) throw new InvalidArgumentException('Wavelog 暂时无法连接，且本站日志中没有这条 QSO，无法离线删除。');
    if ($reachable) {
        try {
            [$status, $answer] = $call('DELETE', '/qso/' . $id, null);
            if (!in_array($status, [200, 204, 404], true)) throw qso_edit_api_error($status, $answer, true);
            $local->beginTransaction();
            try {
                $local->prepare('DELETE FROM qsl_log_qsos WHERE source=? AND remote_id=?')->execute([$source, $id]);
                qso_edit_supersede($local, $bridge, $id);
                business_audit($local, 'qso_delete', 'qso', (string) $id, ['call_sign' => $snapshot['call']]);
                $local->commit();
            } catch (Throwable $error) { if ($local->inTransaction()) $local->rollBack(); throw $error; }
            qso_edit_invalidate($bridge);
            return ['state' => 'deleted', 'ref' => $ref];
        } catch (Throwable $error) { if (!qso_edit_is_unreachable($error)) throw $error; }
    }
    $base = array_intersect_key($snapshot, array_flip(['station_id', 'call', 'time_on', 'band', 'mode', 'submode']));
    $local->beginTransaction();
    try {
        qso_edit_supersede($local, $bridge, $id);
        $local->prepare("INSERT INTO qsl_log_edit_queue (source,kind,remote_id,station_id,call_sign,qso_time,base,changes) VALUES (?,'delete',?,?,?,?,?,'{}')")
            ->execute([$source, $id, $snapshot['station_id'], $snapshot['call'], $snapshot['time_on'], json_encode($base, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        $local->prepare('DELETE FROM qsl_log_qsos WHERE source=? AND remote_id=?')->execute([$source, $id]);
        business_audit($local, 'qso_edit_queued', 'qso', (string) $id, ['call_sign' => $snapshot['call'], 'kind' => 'delete']);
        $local->commit();
    } catch (Throwable $error) { if ($local->inTransaction()) $local->rollBack(); throw $error; }
    return ['state' => 'queued', 'ref' => $ref];
}

/**
 * Adds a QSO: stored locally, then pushed to Wavelog at once (link if Wavelog already has it within ±50 minutes).
 * Not reachable now -> it stays queued and the next pull pushes it. Returns ['state' => saved | queued | failed, …].
 */
function qso_edit_create(PDO $local, callable $remote, array $bridge, array $input, ?callable $post = null): array {
    $q = qso_edit_input($input, qso_log_stations($bridge));
    $row = adif_record_to_local(qso_edit_adif($q), $q['station_id']);
    $source = receipt_source($bridge);
    if (qso_log_local_match($local, $source, $row)) throw new InvalidArgumentException('日志中已有这条 QSO（同台站、呼号、波段、模式，时间相差 50 分钟以内），不会重复添加。');
    $local->beginTransaction();
    try {
        $columns = 'source,remote_id,origin,sync_state,' . implode(',', QSO_LOG_COLUMNS) . ',raw,row_hash,sync_error';
        $params = [$source, null, 'local', 'pending_push'];
        foreach (QSO_LOG_COLUMNS as $column) $params[] = $row[$column];
        array_push($params, $row['raw'], $row['row_hash'], '');
        $local->prepare("INSERT INTO qsl_log_qsos ($columns) VALUES (" . implode(',', array_fill(0, count($params), '?')) . ')')->execute($params);
        $id = (int) $local->lastInsertId();
        $local->prepare("INSERT INTO qsl_log_edit_queue (source,kind,local_id,station_id,call_sign,qso_time,base,changes) VALUES (?,'create',?,?,?,?,'{}','{}')")
            ->execute([$source, $id, $q['station_id'], $q['call'], $q['time_on']]);
        business_audit($local, 'qso_create', 'qso', 'l' . $id, ['call_sign' => $q['call']]);
        $local->commit();
    } catch (Throwable $error) { if ($local->inTransaction()) $local->rollBack(); throw $error; }
    // The push runs under the log's sync lock; while a pull or push is running the new QSO simply waits in the queue.
    $lockName = 'qsl-log-' . substr(qso_log_scope($bridge), 0, 48);
    $lock = $local->prepare('SELECT GET_LOCK(?,0)'); $lock->execute([$lockName]);
    if ((int) $lock->fetchColumn() !== 1) return ['state' => 'queued', 'ref' => 'l' . $id];
    try { return qso_edit_push_created($local, $remote(), $bridge, $id, $post); }
    catch (Throwable $error) { if (!qso_edit_is_unreachable($error)) throw $error; return ['state' => 'queued', 'ref' => 'l' . $id]; }
    finally { try { $local->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]); } catch (Throwable $ignored) {} }
}

/** Pushes one queued new QSO and settles its queue entry. */
function qso_edit_push_created(PDO $local, PDO $remote, array $bridge, int $localId, ?callable $post = null): array {
    $source = receipt_source($bridge);
    qso_log_push($local, $remote, $bridge, $post, 1, [$localId]);
    $s = $local->prepare('SELECT remote_id,sync_state,sync_error FROM qsl_log_qsos WHERE source=? AND id=?'); $s->execute([$source, $localId]);
    $row = $s->fetch(PDO::FETCH_ASSOC);
    $settle = $local->prepare("UPDATE qsl_log_edit_queue SET state=?,reason=?,attempts=attempts+1,resolved_at=IF(?='pending',NULL,UTC_TIMESTAMP()) WHERE source=? AND kind='create' AND local_id=? AND state='pending'");
    if (!$row || $row['remote_id'] !== null) {   // pushed (or merged into a QSO Wavelog already had)
        $settle->execute(['applied', '', 'applied', $source, $localId]);
        if ($row) qso_edit_invalidate($bridge);
        return ['state' => 'saved', 'ref' => $row ? 'r' . $row['remote_id'] : 'l' . $localId];
    }
    $error = (string) $row['sync_error'];
    if (str_starts_with($error, '暂时无法连接')) { $settle->execute(['pending', $error, 'pending', $source, $localId]); return ['state' => 'queued', 'ref' => 'l' . $localId]; }
    $settle->execute(['discarded', $error, 'discarded', $source, $localId]);
    return ['state' => 'failed', 'ref' => 'l' . $localId, 'error' => $error];
}

function qso_edit_invalidate(array $bridge): void {
    try { require_once __DIR__ . '/wavelog-database.php'; wavelog_database_invalidate($bridge); } catch (Throwable $ignored) {}
}

/**
 * Writes queued LogBook changes back to Wavelog, oldest first (called under the sync lock, before the pull).
 * Stops at the first sign that Wavelog cannot be reached; the remaining entries stay queued.
 */
function qso_log_replay_edits(PDO $local, PDO $remote, array $bridge, ?callable $call = null, ?callable $post = null): array {
    $call = $call ?? 'qso_log_api_request';
    $stats = ['applied' => 0, 'discarded' => 0];
    $source = receipt_source($bridge);
    $s = $local->prepare("SELECT * FROM qsl_log_edit_queue WHERE source=? AND state='pending' ORDER BY id LIMIT 200"); $s->execute([$source]);
    $items = $s->fetchAll(PDO::FETCH_ASSOC);
    $resolve = $local->prepare("UPDATE qsl_log_edit_queue SET state=?,reason=?,resolved_at=UTC_TIMESTAMP() WHERE id=? AND state='pending'");
    foreach ($items as $item) {
        try {
            if ($item['kind'] === 'create') {
                $result = qso_edit_push_created($local, $remote, $bridge, (int) $item['local_id'], $post);
                if ($result['state'] === 'saved') $stats['applied']++;
                elseif ($result['state'] === 'queued') break;
                else $stats['discarded']++;
                continue;
            }
            $id = (int) $item['remote_id']; $base = json_decode((string) $item['base'], true) ?: [];
            $current = qso_edit_remote_row($remote, $bridge, $id);
            $outcome = 'discarded'; $reason = '';
            if (!$current) $reason = $item['kind'] === 'delete' ? '' : 'Wavelog 中已找不到这条 QSO（可能已删除或不在授权台站），以 Wavelog 为准';
            if (!$current && $item['kind'] === 'delete') $outcome = 'applied';
            if ($current) {
                $now = qso_edit_from_wavelog($current);
                $changes = json_decode((string) $item['changes'], true) ?: [];
                if ($item['kind'] === 'update' && array_intersect_key($now, $changes) == $changes) $outcome = 'applied';   // Wavelog already has it
                elseif (array_intersect_key($now, $base) != $base) $reason = 'Wavelog 中这条 QSO 在离线期间已被修改，以 Wavelog 为准';
                elseif ($item['kind'] === 'delete') {
                    [$status, $answer] = $call('DELETE', '/qso/' . $id, null);
                    if (!in_array($status, [200, 204, 404], true)) throw qso_edit_api_error($status, $answer, true);
                    $outcome = 'applied';
                } else {
                    [$status, $answer] = $call('PATCH', '/qso/' . $id, qso_edit_patch($now, $changes + $now));
                    if ($status === 404) $reason = 'Wavelog 中已找不到这条 QSO，以 Wavelog 为准';
                    elseif (!in_array($status, [200, 204], true)) throw qso_edit_api_error($status, $answer, false);
                    else { $outcome = 'applied'; if ($fresh = qso_edit_remote_row($remote, $bridge, $id)) qso_edit_store_mirror($local, $bridge, $fresh); }
                }
            }
        } catch (Throwable $error) {
            if (qso_edit_is_unreachable($error)) break;
            $outcome = 'discarded'; $reason = $error instanceof InvalidArgumentException ? $error->getMessage() : 'Wavelog 写回失败';
        }
        $resolve->execute([$outcome, mb_substr($reason, 0, 500), $item['id']]);
        $stats[$outcome]++;
        business_audit($local, $outcome === 'applied' ? 'qso_edit_applied' : 'qso_edit_discarded', 'qso', (string) ($item['remote_id'] ?? 'l' . $item['local_id']),
            ['call_sign' => $item['call_sign'], 'kind' => $item['kind']]);
    }
    if ($stats['applied']) qso_edit_invalidate($bridge);
    return $stats;
}

/** Queued and recently discarded LogBook changes (for the status bar). */
function qso_edit_queue_list(PDO $local, array $bridge): array {
    $s = $local->prepare("SELECT id,kind,remote_id,local_id,call_sign,qso_time,state,reason,created_at FROM qsl_log_edit_queue WHERE source=? AND (state='pending' OR (state='discarded' AND resolved_at > UTC_TIMESTAMP() - INTERVAL 7 DAY)) ORDER BY id DESC LIMIT 200");
    $s->execute([receipt_source($bridge)]);
    return array_map(static fn($r) => ['id' => (int) $r['id'], 'kind' => $r['kind'], 'ref' => $r['remote_id'] !== null ? 'r' . $r['remote_id'] : 'l' . $r['local_id'], 'call_sign' => $r['call_sign'],
        'qso_time' => $r['qso_time'], 'state' => $r['state'], 'reason' => $r['reason'], 'created_at' => str_replace(' ', 'T', $r['created_at']) . 'Z'], $s->fetchAll(PDO::FETCH_ASSOC));
}

function qso_edit_counts(PDO $local, array $bridge): array {
    $s = $local->prepare("SELECT SUM(state='pending'),SUM(state='discarded' AND resolved_at > UTC_TIMESTAMP() - INTERVAL 7 DAY) FROM qsl_log_edit_queue WHERE source=?");
    $s->execute([receipt_source($bridge)]); [$pending, $discarded] = $s->fetch(PDO::FETCH_NUM);
    return ['edit_pending' => (int) $pending, 'edit_discarded' => (int) $discarded];
}
