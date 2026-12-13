<?php
declare(strict_types=1);
// Local-first sync with Wavelog. This site's database is the primary copy: every page reads it, and what is changed here
// is written to Wavelog (at once, or queued while Wavelog cannot be reached; this site wins when both sides changed).
// About once a minute while the site is in use, one small query asks Wavelog whether the authorised stations' QSOs
// changed; only then is the log pulled (just the new rows when only rows were added), plus a full pull at least every
// 10 minutes for the columns the check does not cover. New and updated card requests are picked up in the same run.
// No cron or systemd: signed-in pages start it through api/sync.php, visitor pages through site.php.
require_once __DIR__ . '/qso-log.php';
require_once __DIR__ . '/local-cache.php';

const WAVELOG_SYNC_INTERVAL = 60;    // seconds between runs while the site is in use
const WAVELOG_SYNC_FORCED = 10;      // "sync now" from a page: at most this often
const WAVELOG_SYNC_FULL = 600;       // full pull at least this often
const WAVELOG_SYNC_STALE = 300;      // a run claimed longer ago than this is taken as dead

/** Columns the change check covers (only those the Wavelog table really has). */
const WAVELOG_SYNC_CHECKED = ['COL_NAME', 'COL_QTH', 'COL_COMMENT', 'COL_NOTES', 'COL_TX_PWR', 'COL_TIME_OFF', 'COL_LOTW_QSL_RCVD', 'COL_LOTW_QSL_SENT', 'COL_EQSL_QSL_SENT', 'COL_DXCC'];

/** The database bridge is set up with stations to read (the API token is not needed for reading). */
function wavelog_sync_ready(array $bridge): bool {
    if (empty($bridge['enabled']) || !($bridge['station_ids'] ?? [])) return false;
    return !empty($bridge['database']) || (!empty($bridge['database_config']) && is_readable($bridge['database_config']));
}

function wavelog_sync_path(array $bridge): string {
    $key = hash('sha256', json_encode([qsl_cache_database_key(app_config()['db']), qso_log_scope($bridge)], JSON_THROW_ON_ERROR));
    return dirname(__DIR__) . '/cache/wavelog-sync-' . substr($key, 0, 24) . '.json';
}

/** Reads and optionally changes the run state under an exclusive file lock. Returns the (new) state, or null without a cache folder. */
function wavelog_sync_state(array $bridge, ?callable $change = null): ?array {
    $path = wavelog_sync_path($bridge);
    if (!is_dir(dirname($path))) @mkdir(dirname($path), 0700, true);
    if (!is_dir(dirname($path)) || !is_writable(dirname($path))) return null;
    $handle = @fopen($path, 'c+');
    if (!$handle) return null;
    try {
        if (!flock($handle, LOCK_EX)) return null;
        $state = json_decode((string) stream_get_contents($handle), true);
        $state = (is_array($state) ? $state : []) + ['version' => 0, 'signature' => null, 'top' => 0, 'full_at' => 0, 'claimed_at' => 0, 'done_at' => 0, 'error' => '', 'changed_at' => 0];
        if ($change) {
            $next = $change($state);
            if (is_array($next)) {
                $state = $next;
                ftruncate($handle, 0); rewind($handle); fwrite($handle, json_encode($state)); fflush($handle);
                @chmod($path, 0600);
            }
        }
        return $state;
    } finally { flock($handle, LOCK_UN); fclose($handle); }
}

/** True when this request may start the next run (none running, the last one long enough ago). */
function wavelog_sync_claim(array $bridge, int $interval): bool {
    $claimed = false;
    wavelog_sync_state($bridge, static function (array $state) use ($interval, &$claimed) {
        $now = time();
        $running = $state['claimed_at'] > $state['done_at'] && $state['claimed_at'] > $now - WAVELOG_SYNC_STALE;
        if ($running || $state['claimed_at'] > $now - $interval) return null;
        $claimed = true; $state['claimed_at'] = $now;
        return $state;
    });
    return $claimed;
}

/**
 * One cheap aggregate over the authorised stations' QSOs: row count, highest id, and a checksum of the checked
 * columns for all rows and for the rows up to a given id (so "only new rows" can be told from "rows changed").
 */
function wavelog_sync_signature(PDO $remote, array $bridge, int $top): array {
    $table = qso_log_table($bridge); $stations = qso_log_stations($bridge);
    static $columns = [];
    if (!isset($columns[$table])) {
        $have = array_map(static fn($row) => (string) $row['Field'], $remote->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_ASSOC));
        $want = array_merge(['COL_PRIMARY_KEY'], array_keys(QSO_LOG_COLUMNS), WAVELOG_SYNC_CHECKED);
        $columns[$table] = array_values(array_intersect($want, $have));
    }
    $crc = 'CRC32(CONCAT_WS(0x1f,' . implode(',', array_map(static fn($c) => "`$c`", $columns[$table])) . '))';
    $s = $remote->prepare("SELECT COUNT(*) AS n, COALESCE(MAX(COL_PRIMARY_KEY),0) AS top, COALESCE(BIT_XOR($crc),0) AS all_sum,
        COALESCE(BIT_XOR(IF(COL_PRIMARY_KEY<=?,$crc,0)),0) AS old_sum FROM `$table` WHERE station_id IN (" . implode(',', array_fill(0, count($stations), '?')) . ')');
    $s->execute(array_merge([$top], $stations));
    $row = $s->fetch(PDO::FETCH_ASSOC);
    return ['n' => (int) $row['n'], 'top' => (int) $row['top'], 'all' => (string) $row['all_sum'], 'old' => (string) $row['old_sum']];
}

/** Local fingerprint of the card requests (to tell whether an import changed anything). */
function wavelog_sync_requests_digest(PDO $local): string {
    $row = $local->query('SELECT COUNT(*),COALESCE(MAX(id),0),COALESCE(SUM(revision),0) FROM qsl_reply_plans')->fetch(PDO::FETCH_NUM);
    return implode(':', $row);
}

/**
 * One run: write this site's queued changes and new QSOs to Wavelog, check Wavelog for changes and pull them, import
 * card requests. Records the result in the run state (version goes up when anything changed). Never throws.
 * $post: the Wavelog API call for new QSOs (tests pass a fake; null = the real API).
 */
function wavelog_sync_run(array $bridge, bool $requests, ?callable $post = null): array {
    $changed = false; $logError = ''; $requestError = ''; $busy = false; $local = null;
    $problem = static function (Throwable $e, string $what): string {
        require_once __DIR__ . '/wavelog-receipt.php';
        $found = receipt_db_problem($e, $what);
        error_log('Wavelog sync failed (' . $what . '): ' . get_class($e));
        return mb_substr(trim($found['message'] . ' ' . $found['debug']), 0, 500);
    };
    $state = wavelog_sync_state($bridge) ?? ['version' => 0, 'signature' => null, 'top' => 0, 'full_at' => 0];
    $signature = $state['signature']; $top = (int) $state['top']; $fullAt = (int) $state['full_at'];
    try {
        require_once __DIR__ . '/qso-log-push.php';
        require_once __DIR__ . '/qso-log-edit.php';
        $local = db(); $remote = oqrs_db($bridge);
        $lockName = 'qsl-log-' . substr(qso_log_scope($bridge), 0, 48);
        $lock = $local->prepare('SELECT GET_LOCK(?,0)'); $lock->execute([$lockName]);
        if ((int) $lock->fetchColumn() !== 1) $busy = true;
        else {
            try {
                // this site first: receipt changes and LogBook edits saved while Wavelog was away, then new local QSOs
                $receipts = qso_log_replay_receipts($local, $remote, $bridge);
                $edits = qso_log_replay_edits($local, $remote, $bridge);
                $pushed = ['linked' => 0, 'created' => 0, 'failed' => 0];
                $s = $local->prepare("SELECT COUNT(*) FROM qsl_log_qsos WHERE source=? AND origin='local' AND remote_id IS NULL AND sync_state IN ('pending_push','push_failed')");
                $s->execute([receipt_source($bridge)]);
                if ((int) $s->fetchColumn() > 0) $pushed = qso_log_push($local, $remote, $bridge, $post);
                $wrote = $receipts['applied'] + $receipts['discarded'] + $edits['applied'] + $edits['discarded'] + $pushed['created'] + $pushed['linked'] > 0;
                // then Wavelog: pull only when something changed there (or the periodic full pull is due)
                $now = wavelog_sync_signature($remote, $bridge, $top);
                $full = $wrote || $signature === null || time() - $fullAt >= WAVELOG_SYNC_FULL || $now['n'] < (int) ($signature['n'] ?? 0) || $now['old'] !== (string) ($signature['all'] ?? '');
                $added = !$full && $now['top'] > $top;
                if ($full || $added) {
                    $pull = qso_log_pull($local, $remote, $bridge, 500, $full ? 0 : $top);
                    if ($full) $fullAt = time();
                    $changed = $wrote || $pull['inserted'] + $pull['updated'] + $pull['remote_deleted'] > 0;
                    require_once __DIR__ . '/wavelog-database.php'; wavelog_database_invalidate($bridge);
                }
                $signature = ['n' => $now['n'], 'all' => $now['all']]; $top = $now['top'];
                qso_log_retry_reply_plans($local, $bridge);
            } finally {
                try { $local->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]); } catch (Throwable $ignored) {}
            }
        }
    } catch (Throwable $e) {
        if ($e instanceof InvalidArgumentException && $e->getMessage() === 'QSO_LOG_BUSY') $busy = true;
        else $logError = $problem($e, 'Wavelog 同步');
    }
    // card requests on their own: a problem with the log never holds up new requests (and the other way round)
    if ($requests) {
        try {
            require_once __DIR__ . '/reply-sync.php';
            $local ??= db();
            $before = wavelog_sync_requests_digest($local);
            for ($i = 0; $i < 5; $i++) { $import = reply_import_requests($local, $bridge); if (!$import['has_more']) break; }
            if (wavelog_sync_requests_digest($local) !== $before) $changed = true;
        } catch (Throwable $e) { $requestError = $problem($e, '申请同步'); }
    }
    $error = $logError !== '' ? $logError : $requestError;
    $final = wavelog_sync_state($bridge, static function (array $s) use ($changed, $error, $logError, $busy, $signature, $top, $fullAt) {
        $s['done_at'] = time(); $s['error'] = $error;
        if ($logError === '' && !$busy) { $s['signature'] = $signature; $s['top'] = $top; $s['full_at'] = $fullAt; }
        if ($changed) { $s['version']++; $s['changed_at'] = time(); }
        return $s;
    });
    return ['changed' => $changed, 'busy' => $busy, 'error' => $error, 'version' => (int) ($final['version'] ?? 0)];
}

/**
 * For api/sync.php: run now when due (sooner when the page asks with $force), otherwise wait for a run already in
 * progress. Tells whether this site's data changed meanwhile and returns the state's version.
 */
function wavelog_sync_now(array $bridge, bool $requests, bool $force = false): array {
    $start = wavelog_sync_state($bridge);
    if ($start === null) return ['changed' => false, 'version' => 0, 'error' => '', 'synced_at' => null];
    if (wavelog_sync_claim($bridge, $force ? WAVELOG_SYNC_FORCED : WAVELOG_SYNC_INTERVAL)) {
        @set_time_limit(120); ignore_user_abort(true);
        $run = wavelog_sync_run($bridge, $requests);
        return ['changed' => $run['changed'], 'version' => $run['version'], 'error' => $run['error'], 'synced_at' => gmdate('Y-m-d\TH:i:s\Z')];
    }
    // another request is running it: wait (up to 25 s) and report its outcome
    $deadline = microtime(true) + 25; $state = $start;
    while ($state['claimed_at'] > $state['done_at'] && $state['claimed_at'] > time() - WAVELOG_SYNC_STALE && microtime(true) < $deadline) {
        usleep(300000); $state = wavelog_sync_state($bridge) ?? $state;
    }
    return ['changed' => $state['version'] !== $start['version'], 'version' => (int) $state['version'], 'error' => (string) $state['error'],
        'synced_at' => $state['done_at'] ? gmdate('Y-m-d\TH:i:s\Z', (int) $state['done_at']) : null];
}

/** The last run's problem, for pages that show it (empty when the last run went well). */
function wavelog_sync_error(array $bridge): string {
    try { return (string) (wavelog_sync_state($bridge)['error'] ?? ''); } catch (Throwable $e) { return ''; }
}
