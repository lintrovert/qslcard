<?php
declare(strict_types=1);
// Operation log retention: an account's business log (用户设置 → 数据) and the platform log (系统设置 → 操作记录).
// With a retention period set, records older than it move — never deleted outright — into compressed monthly
// archives in the same database (qsl_audit_archives, database/audit-archive.sql), so they go into the encrypted
// backups like the live log. Each move is one transaction: the records are appended to their month's archive and
// removed from the live log together, or not at all. Archives can be read back by date range (same filters as the
// live list) and exported as CSV. Runs once a day after a site.php response (PHP-native, no cron), and right away
// when the retention period is saved.

const AUDIT_ARCHIVE_BATCH = 1000;              // records per transaction
const AUDIT_ARCHIVE_PART_BYTES = 8388608;      // a month's archive starts a new part once its text passes 8 MB
const AUDIT_ARCHIVE_READ_BYTES = 67108864;     // one readback or export may decompress at most 64 MB
const AUDIT_ARCHIVE_PAGE = 50;

/** The two logs: live table and the columns kept for each record. */
function audit_archive_spec(mixed $log): array {
    $specs = [
        'business' => ['table' => 'qsl_business_audit', 'columns' => ['id', 'actor', 'entity', 'entity_id', 'action', 'details', 'created_at']],
        'platform' => ['table' => 'qsl_platform_audit', 'columns' => ['id', 'actor', 'action', 'target', 'details', 'created_at']],
    ];
    if (!is_string($log) || !isset($specs[$log])) throw new InvalidArgumentException('操作记录类型无效。');
    return $specs[$log];
}

function audit_archive_labels(string $log): array {
    if ($log === 'platform') { require_once __DIR__ . '/platform-audit.php'; return platform_audit_actions(); }
    require_once __DIR__ . '/business-audit.php'; return business_audit_actions();
}

/** 0 (keep every record) or 30–3650 days. */
function audit_retention_days(mixed $value): int {
    if (!is_int($value) || ($value !== 0 && ($value < 30 || $value > 3650))) throw new InvalidArgumentException('保留期须为永久保留，或 30–3650 天。');
    return $value;
}

function audit_retention(PDO $pdo, string $log): array {
    audit_archive_spec($log);
    $s = $pdo->prepare('SELECT retention_days,last_run_at,last_moved FROM qsl_audit_retention WHERE log=?'); $s->execute([$log]);
    $row = $s->fetch(PDO::FETCH_ASSOC) ?: [];
    $days = (int) ($row['retention_days'] ?? 0);
    return ['retention_days' => ($days === 0 || ($days >= 30 && $days <= 3650)) ? $days : 0,
        'last_run_at' => !empty($row['last_run_at']) ? audit_archive_iso((string) $row['last_run_at']) : null, 'last_moved' => (int) ($row['last_moved'] ?? 0)];
}

/** Saves the period; true when it changed. */
function audit_retention_save(PDO $pdo, string $log, int $days): bool {
    audit_archive_spec($log); audit_retention_days($days);
    if (audit_retention($pdo, $log)['retention_days'] === $days) return false;
    $pdo->prepare('INSERT INTO qsl_audit_retention (log,retention_days,updated_at) VALUES (?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE retention_days=VALUES(retention_days),updated_at=UTC_TIMESTAMP()')->execute([$log, $days]);
    return true;
}

function audit_archive_iso(string $at): string { return str_replace(' ', 'T', substr($at, 0, 19)) . 'Z'; }

/**
 * Moves at most $limit records past the retention period into the archives; returns how many moved (0 when the log
 * keeps every record, or another run holds the lock). $actor: 'system' for the daily run, otherwise who saved.
 */
function audit_archive_run(PDO $pdo, string $log, int $limit = 20000, string $actor = 'system'): int {
    $spec = audit_archive_spec($log);
    $days = audit_retention($pdo, $log)['retention_days'];
    if ($days === 0) return 0;
    $lock = 'qsl-audit-' . $log . '-' . substr(hash('sha256', (string) $pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 40);
    $s = $pdo->prepare('SELECT GET_LOCK(?,0)'); $s->execute([$lock]);
    if ((int) $s->fetchColumn() !== 1) return 0;
    try {
        $moved = 0;
        while ($moved < $limit) {
            $size = min(AUDIT_ARCHIVE_BATCH, $limit - $moved);
            $count = audit_archive_batch($pdo, $log, $spec, $days, $size);
            $moved += $count;
            if ($count < $size) break;
        }
        $pdo->prepare('INSERT INTO qsl_audit_retention (log,retention_days,last_run_at,last_moved,updated_at) VALUES (?,?,UTC_TIMESTAMP(),?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE last_run_at=UTC_TIMESTAMP(),last_moved=VALUES(last_moved)')->execute([$log, $days, $moved]);
        if ($moved > 0) audit_archive_note($pdo, $log, $moved, $actor);
        return $moved;
    } finally {
        try { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]); } catch (Throwable $error) { error_log('Audit archive lock release failed'); }
    }
}

/** The move itself goes into the live log it came from. */
function audit_archive_note(PDO $pdo, string $log, int $moved, string $actor): void {
    try {
        if ($log === 'platform') {
            require_once __DIR__ . '/platform-audit.php';
            platform_audit($pdo, $actor === 'system' ? 'system' : 'root', 'audit_archive', 'platform', ['count' => $moved]);
            return;
        }
        require_once __DIR__ . '/business-audit.php';
        $previous = $GLOBALS['qsl_business_audit_actor'] ?? null;
        if ($actor === 'system') $GLOBALS['qsl_business_audit_actor'] = 'system';
        try { business_audit($pdo, 'audit_archive', 'settings', 'audit', ['count' => $moved]); }
        finally { if ($previous === null) unset($GLOBALS['qsl_business_audit_actor']); else $GLOBALS['qsl_business_audit_actor'] = $previous; }
    } catch (Throwable $error) { error_log('Audit archive note failed: ' . get_class($error)); }
}

/** One transaction: append up to $size expired records to their months' archives, then remove exactly those. */
function audit_archive_batch(PDO $pdo, string $log, array $spec, int $days, int $size): int {
    // find candidates without locking (a locking scan would also lock the gap new records are written into)
    $find = $pdo->prepare('SELECT id FROM ' . $spec['table'] . ' WHERE created_at<UTC_TIMESTAMP()-INTERVAL ' . $days . ' DAY ORDER BY id LIMIT ' . max(1, $size));
    $find->execute();
    $ids = array_map('intval', $find->fetchAll(PDO::FETCH_COLUMN));
    if (!$ids) return 0;
    $list = implode(',', $ids);
    $pdo->beginTransaction();
    try {
        $rows = $pdo->query('SELECT ' . implode(',', $spec['columns']) . ' FROM ' . $spec['table'] . ' WHERE id IN (' . $list . ') AND created_at<UTC_TIMESTAMP()-INTERVAL ' . $days . ' DAY ORDER BY id FOR UPDATE')->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) { $pdo->commit(); return 0; }
        $months = [];
        foreach ($rows as $row) $months[substr((string) $row['created_at'], 0, 7)][] = $row;
        foreach ($months as $period => $records) {
            if (!preg_match('/^\d{4}-\d{2}$/D', (string) $period)) throw new RuntimeException('AUDIT_ARCHIVE_BAD_TIME');
            audit_archive_append($pdo, $log, (string) $period, $records);
        }
        $locked = implode(',', array_map(static fn(array $row): int => (int) $row['id'], $rows));
        $delete = $pdo->exec('DELETE FROM ' . $spec['table'] . ' WHERE id IN (' . $locked . ')');
        if ($delete !== count($rows)) throw new RuntimeException('AUDIT_ARCHIVE_DELETE_MISMATCH');
        $pdo->commit();
        return count($rows);
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
}

/** A stored record as one JSON line (details decoded, so the line is plain JSON). */
function audit_archive_line(array $row): string {
    $record = [];
    foreach ($row as $column => $value) $record[$column] = $column === 'id' ? (string) $value : (string) ($value ?? '');
    $details = json_decode($record['details'] ?? '', true);
    $record['details'] = is_array($details) ? $details : ($record['details'] ?? '');
    return json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/** Uncompressed text of one archive part, refused when it does not match its checksum. */
function audit_archive_text(array $part): string {
    $bytes = (int) $part['text_bytes'];
    $text = @gzdecode((string) $part['payload'], max(1, $bytes));
    if (!is_string($text) || strlen($text) !== $bytes || !hash_equals((string) $part['payload_sha256'], hash('sha256', $text))) {
        throw new RuntimeException('AUDIT_ARCHIVE_CORRUPT ' . $part['period'] . '/' . $part['part']);
    }
    return $text;
}

function audit_archive_append(PDO $pdo, string $log, string $period, array $rows): void {
    $lines = '';
    foreach ($rows as $row) $lines .= audit_archive_line($row) . "\n";
    $ids = array_map(static fn(array $row): int => (int) $row['id'], $rows);
    $times = array_map(static fn(array $row): string => (string) $row['created_at'], $rows);
    $s = $pdo->prepare('SELECT period,part,first_id,last_id,first_at,last_at,row_count,text_bytes,payload,payload_sha256 FROM qsl_audit_archives WHERE log=? AND period=? ORDER BY part DESC LIMIT 1 FOR UPDATE');
    $s->execute([$log, $period]); $last = $s->fetch(PDO::FETCH_ASSOC);
    if ($last && (int) $last['text_bytes'] + strlen($lines) <= AUDIT_ARCHIVE_PART_BYTES) {
        $text = audit_archive_text($last) . $lines;
        $pdo->prepare('UPDATE qsl_audit_archives SET first_id=?,last_id=?,first_at=?,last_at=?,row_count=row_count+?,text_bytes=?,payload=?,payload_sha256=?,updated_at=UTC_TIMESTAMP() WHERE log=? AND period=? AND part=?')
            ->execute([min((int) $last['first_id'], ...$ids), max((int) $last['last_id'], ...$ids), min((string) $last['first_at'], ...$times), max((string) $last['last_at'], ...$times),
                count($rows), strlen($text), gzencode($text, 6), hash('sha256', $text), $log, $period, (int) $last['part']]);
        return;
    }
    $part = $last ? (int) $last['part'] + 1 : 1;
    $pdo->prepare('INSERT INTO qsl_audit_archives (log,period,part,first_id,last_id,first_at,last_at,row_count,text_bytes,payload,payload_sha256,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())')
        ->execute([$log, $period, $part, min($ids), max($ids), min($times), max($times), count($rows), strlen($lines), gzencode($lines, 6), hash('sha256', $lines)]);
}

/** The archived months, newest first: record count, first and last record time (UTC), stored size. */
function audit_archive_list(PDO $pdo, string $log): array {
    audit_archive_spec($log);
    $s = $pdo->prepare('SELECT period,SUM(row_count) AS count,MIN(first_at) AS first_at,MAX(last_at) AS last_at,SUM(LENGTH(payload)) AS bytes FROM qsl_audit_archives WHERE log=? GROUP BY period ORDER BY period DESC');
    $s->execute([$log]);
    return array_map(static fn(array $row): array => ['period' => $row['period'], 'count' => (int) $row['count'], 'first_at' => audit_archive_iso((string) $row['first_at']),
        'last_at' => audit_archive_iso((string) $row['last_at']), 'bytes' => (int) $row['bytes']], $s->fetchAll(PDO::FETCH_ASSOC));
}

/** Checked date range and filters of a readback or export. */
function audit_archive_query(string $log, array $query): array {
    $date = static function (mixed $value): ?string {
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) return null;
        return $value;
    };
    $from = $date($query['from'] ?? null); $to = $date($query['to'] ?? null);
    if ($from === null || $to === null) throw new InvalidArgumentException('请选择有效的开始和结束日期。');
    if ($from > $to) throw new InvalidArgumentException('开始日期不能晚于结束日期。');
    $before = $query['before'] ?? '';
    if (!is_string($before) || ($before !== '' && !preg_match('/^[1-9][0-9]{0,18}$/D', $before))) throw new InvalidArgumentException('操作记录筛选条件无效。');
    $filters = ['from' => $from . ' 00:00:00', 'to' => $to . ' 23:59:59', 'before' => $before === '' ? null : (int) $before];
    if ($log === 'business') {
        $entity = $query['entity'] ?? '';
        if (!is_string($entity) || ($entity !== '' && !preg_match('/^[a-z_]{1,24}$/D', $entity))) throw new InvalidArgumentException('操作记录筛选条件无效。');
        return $filters + ['entity' => $entity];
    }
    $action = $query['action'] ?? ''; $user = $query['user'] ?? '';
    if (!is_string($action) || ($action !== '' && !isset(audit_archive_labels('platform')[$action]))
        || !is_string($user) || ($user !== '' && !preg_match('/^(root|system|[a-f0-9]{32})$/D', $user))) throw new InvalidArgumentException('审计筛选条件无效。');
    return $filters + ['action' => $action, 'user' => $user];
}

function audit_archive_matches(string $log, array $record, array $filters): bool {
    $at = (string) ($record['created_at'] ?? '');
    if ($at < $filters['from'] || $at > $filters['to']) return false;
    if ($filters['before'] !== null && (int) $record['id'] >= $filters['before']) return false;
    if ($log === 'business') return $filters['entity'] === '' || ($record['entity'] ?? '') === $filters['entity'];
    if ($filters['action'] !== '' && ($record['action'] ?? '') !== $filters['action']) return false;
    return $filters['user'] === '' || ($record['actor'] ?? '') === $filters['user'] || ($record['target'] ?? '') === $filters['user'];
}

/** Parts that may hold records of the range, newest first (no payloads yet); refused when too much to unpack. */
function audit_archive_parts(PDO $pdo, string $log, array $filters): array {
    $s = $pdo->prepare('SELECT period,part,first_id,last_id,text_bytes FROM qsl_audit_archives WHERE log=? AND last_at>=? AND first_at<=?' . ($filters['before'] !== null ? ' AND first_id<?' : '') . ' ORDER BY last_id DESC');
    $s->execute(array_merge([$log, $filters['from'], $filters['to']], $filters['before'] !== null ? [$filters['before']] : []));
    $parts = $s->fetchAll(PDO::FETCH_ASSOC);
    if (array_sum(array_map(static fn(array $p): int => (int) $p['text_bytes'], $parts)) > AUDIT_ARCHIVE_READ_BYTES) {
        throw new InvalidArgumentException('这段时间的归档记录太多，请缩短时间范围后再读取。');
    }
    return $parts;
}

/** Records of one part that pass the filters, in id order. */
function audit_archive_records(PDO $pdo, string $log, array $part, array $filters): array {
    $s = $pdo->prepare('SELECT period,part,text_bytes,payload,payload_sha256 FROM qsl_audit_archives WHERE log=? AND period=? AND part=?');
    $s->execute([$log, $part['period'], (int) $part['part']]);
    $row = $s->fetch(PDO::FETCH_ASSOC);
    if (!$row) return [];
    $records = [];
    foreach (explode("\n", audit_archive_text($row)) as $line) {
        if ($line === '') continue;
        $record = json_decode($line, true);
        if (!is_array($record) || !isset($record['id'], $record['created_at'])) throw new RuntimeException('AUDIT_ARCHIVE_CORRUPT ' . $part['period'] . '/' . $part['part']);
        if (audit_archive_matches($log, $record, $filters)) $records[] = $record;
    }
    usort($records, static fn(array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);
    return $records;
}

/** One page of archived records in the shape of the live list (newest first, 50 a page, `before` id cursor). */
function audit_archive_read(PDO $pdo, string $log, array $query): array {
    audit_archive_spec($log);
    $filters = audit_archive_query($log, $query);
    $found = [];
    foreach (audit_archive_parts($pdo, $log, $filters) as $part) {
        // parts come newest first: once a page and one more are found, older parts cannot hold anything newer
        if (count($found) > AUDIT_ARCHIVE_PAGE && (int) $part['last_id'] < (int) $found[AUDIT_ARCHIVE_PAGE]['id']) break;
        $found = array_merge($found, audit_archive_records($pdo, $log, $part, $filters));
        usort($found, static fn(array $a, array $b): int => (int) $b['id'] <=> (int) $a['id']);
        $found = array_slice($found, 0, AUDIT_ARCHIVE_PAGE + 1);
    }
    $more = count($found) > AUDIT_ARCHIVE_PAGE;
    $items = array_slice($found, 0, AUDIT_ARCHIVE_PAGE);
    $items = $log === 'platform' ? audit_archive_platform_names($pdo, $items) : array_map(static function (array $item): array {
        $item['created_at'] = audit_archive_iso((string) $item['created_at']);
        if (!is_array($item['details'] ?? null)) $item['details'] = [];
        return $item;
    }, $items);
    return ['items' => $items, 'next_before' => $more ? (string) end($items)['id'] : null, 'actions' => audit_archive_labels($log)];
}

/** Platform rows show account names as the live list does (looked up now; deleted accounts show their id). */
function audit_archive_platform_names(PDO $pdo, array $items): array {
    $ids = [];
    foreach ($items as $item) foreach (['actor', 'target'] as $key) if (preg_match('/^[a-f0-9]{32}$/D', (string) ($item[$key] ?? ''))) $ids[$item[$key]] = true;
    $names = [];
    if ($ids) {
        $s = $pdo->prepare('SELECT id,username,callsign FROM qsl_platform_users WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $s->execute(array_keys($ids));
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $row) $names[$row['id']] = $row;
    }
    foreach ($items as &$item) {
        foreach (['actor', 'target'] as $key) { $item[$key . '_name'] = $names[$item[$key] ?? '']['username'] ?? null; $item[$key . '_callsign'] = $names[$item[$key] ?? '']['callsign'] ?? null; }
        if (!is_array($item['details'] ?? null)) $item['details'] = [];
    }
    unset($item);
    return $items;
}

/** A spreadsheet cell that cannot start a formula. */
function audit_archive_cell(string $value): string { return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value; }

/** Writes the archived records of a range as CSV (UTF-8 with BOM, oldest first) to $out; returns how many. */
function audit_archive_csv(PDO $pdo, string $log, array $query, $out): int {
    audit_archive_spec($log);
    $filters = audit_archive_query($log, ['before' => ''] + $query);   // the whole range, no page cursor
    $labels = audit_archive_labels($log);
    $parts = audit_archive_parts($pdo, $log, $filters);
    usort($parts, static fn(array $a, array $b): int => (int) $a['first_id'] <=> (int) $b['first_id']);
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $log === 'business' ? ['id', 'time_utc', 'actor', 'action', 'action_name', 'entity', 'entity_id', 'details'] : ['id', 'time_utc', 'actor', 'action', 'action_name', 'target', 'details'], ',', '"', '');
    $count = 0;
    foreach ($parts as $part) foreach (audit_archive_records($pdo, $log, $part, $filters) as $record) {
        $details = is_array($record['details'] ?? null) ? json_encode($record['details'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string) ($record['details'] ?? '');
        $cells = [(string) $record['id'], (string) $record['created_at'], (string) ($record['actor'] ?? ''), (string) ($record['action'] ?? ''), (string) ($labels[$record['action'] ?? ''] ?? '')];
        $cells = array_merge($cells, $log === 'business' ? [(string) ($record['entity'] ?? ''), (string) ($record['entity_id'] ?? ''), $details] : [(string) ($record['target'] ?? ''), $details]);
        fputcsv($out, array_map('audit_archive_cell', $cells), ',', '"', '');
        $count++;
    }
    return $count;
}

/** Called from site.php: once a day per account, after the response, move what has expired. Never throws. */
function audit_retention_background(): void {
    try {
        if (PHP_SAPI === 'cli') return;
        $dir = dirname(__DIR__) . '/cache';
        if (!is_dir($dir) || !is_writable($dir)) return;
        $scope = substr(hash('sha256', (string) (app_config()['db']['database'] ?? '')), 0, 16);
        $path = $dir . '/audit-tick-' . $scope . '.txt';
        $handle = @fopen($path, 'c+'); if (!$handle) return;
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) return;
            clearstatcache(true, $path);
            if ((int) trim((string) stream_get_contents($handle)) > time() - 86400) return;
            ftruncate($handle, 0); rewind($handle); fwrite($handle, (string) time()); fflush($handle); @chmod($path, 0600);
        } finally { flock($handle, LOCK_UN); fclose($handle); }
        $platform = empty($GLOBALS['platform_tenant']);   // the platform log lives with the system administrator's site
        register_shutdown_function(static function () use ($platform): void {
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            @set_time_limit(300); ignore_user_abort(true);
            try { audit_archive_run(db(), 'business'); } catch (Throwable $error) { error_log('Business log archive failed: ' . get_class($error)); }
            if ($platform) {
                try { require_once __DIR__ . '/platform.php'; audit_archive_run(platform_db(), 'platform'); }
                catch (Throwable $error) { error_log('Platform log archive failed: ' . get_class($error)); }
            }
        });
    } catch (Throwable $error) { error_log('Audit archive scheduling skipped: ' . get_class($error)); }
}
