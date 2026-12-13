<?php
declare(strict_types=1);
// Limits on what anonymous visitors can do, kept on this server's disk (backend/cache/limits) so a check costs no
// database round trip (the databases may be far away). One small locked file per bucket holds "window_start count";
// windows are fixed. Per network (an IPv4 address, or an IPv6 /64) and per site (a member's id, or "root").
// The older per-address limit of the request page (oqrs_rate_limit, database table qsl_oqrs_rate_limits) still applies.
// The numbers are in QSL_LIMITS; docs/security-release.md lists them.

const QSL_LIMITS = [
    // [most, per seconds]
    'request_previews_site' => [600, 3600],   // 来卡申请: call-sign look-ups, time matches and date checks, per site
    'requests_site' => [60, 3600],            // 来卡申请: requests submitted (each POST that creates requests), per site
    'confirm_view_ip' => [60, 900],           // 签收: opening a confirmation page, per network
    'confirm_sign_ip' => [10, 900],           // 签收: signing or leaving a message, per network
    'confirm_sign_site' => [200, 3600],       // 签收: signing or leaving a message, per site
    'gallery_ip' => [60, 900],                // 公开图库: the list, per network
    'gallery_image_ip' => [1500, 900],        // 公开图库: images (a page shows many thumbnails), per network
    'request_alerts_site' => [50, 86400],     // new-request alerts mailed to the owner, per site
    'registration_codes' => [30, 3600],       // registration codes mailed, all addresses together
];
// Visitor uploads (eQSL proofs) per site in the last 24 hours, counted from the stored proofs
const QSL_UPLOADS_PER_DAY = 50;
const QSL_UPLOAD_BYTES_PER_DAY = 100 * 1048576;

/** The visitor's network: the IPv4 address, or the /64 an IPv6 address belongs to (one household or server). */
function qsl_client_network(): string {
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $bin = $ip === '' ? false : @inet_pton($ip);
    if ($bin !== false && strlen($bin) === 16 && substr($bin, 0, 12) !== str_repeat("\0", 10) . "\xff\xff") return bin2hex(substr($bin, 0, 8)) . '::/64';
    return $ip;
}

/** The site a request belongs to: a member's account id, or "root" (the system administrator's site). */
function qsl_limit_site(): string {
    $id = $GLOBALS['platform_tenant']['id'] ?? null;
    return is_string($id) && $id !== '' ? $id : 'root';
}

/**
 * Counts $cost against $bucket, at most $limit per $window seconds. Returns 0 when allowed; otherwise the seconds until
 * the window ends, and nothing is counted. When the disk cannot be used the request is allowed (and logged).
 */
function qsl_rate_limit(string $bucket, int $limit, int $window, int $cost = 1, ?string $root = null): int {
    $dir = ($root ?? $GLOBALS['qsl_limits_root'] ?? dirname(__DIR__, 2)) . '/backend/cache/limits';   // tests point it elsewhere
    $handle = null;
    try {
        if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir))) throw new RuntimeException('directory');
        $path = $dir . '/' . hash('sha256', $bucket) . '.lim';
        if (is_link($path)) throw new RuntimeException('link');
        $handle = @fopen($path, 'c+b');
        if (!$handle || !flock($handle, LOCK_EX)) throw new RuntimeException('lock');
        $now = time();
        $saved = explode(' ', trim((string) stream_get_contents($handle)));
        $start = (int) ($saved[0] ?? 0); $count = (int) ($saved[1] ?? 0);
        if ($start + $window <= $now || $start > $now + 60) { $start = $now; $count = 0; }
        if ($count + $cost > $limit) return max(1, $start + $window - $now);
        ftruncate($handle, 0); rewind($handle);
        fwrite($handle, $start . ' ' . ($count + $cost)); fflush($handle);
        if (random_int(1, 500) === 1) qsl_rate_limit_sweep($dir, $now);
        return 0;
    } catch (Throwable $error) {
        error_log('QSL request limits unavailable; request allowed');
        return 0;
    } finally {
        if ($handle) { flock($handle, LOCK_UN); fclose($handle); }
    }
}

/** Removes buckets untouched for two days (every window is at most one day). */
function qsl_rate_limit_sweep(string $dir, int $now): void {
    foreach (glob($dir . '/*.lim') ?: [] as $file) if (!is_link($file) && (@filemtime($file) ?: $now) < $now - 172800) @unlink($file);
}

/** One of QSL_LIMITS for $who (a network or a site): 0, or the seconds to wait. */
function qsl_limit(string $name, string $who): int {
    [$limit, $window] = QSL_LIMITS[$name];
    return qsl_rate_limit($name . ':' . $who, $limit, $window);
}

/** Answers 429 with Retry-After (JSON). */
function qsl_limit_refuse(int $retry, string $message = '请求过于频繁，请稍后再试。'): void {
    header('Retry-After: ' . max(1, $retry));
    header('Cache-Control: no-store');
    json_response(['error' => $message], 429);
}

/** Per network: refuses over the limit. */
function qsl_limit_client(string $name): void {
    $retry = qsl_limit($name, qsl_client_network());
    if ($retry > 0) qsl_limit_refuse($retry);
}

/** Per site: refuses over the limit and notes it once a day in the site's business audit ($kind names what). */
function qsl_limit_site_total(string $name, PDO $pdo, string $kind, string $message = '本站暂时收到的请求过多，请稍后再试。'): void {
    $retry = qsl_limit($name, qsl_limit_site());
    if ($retry === 0) return;
    qsl_limit_audit($pdo, $kind);
    qsl_limit_refuse($retry, $message);
}

/**
 * Notes in the business audit that visitors reached one of this site's limits: once a day per site and kind, with no
 * address, e-mail or count. A failed write is only logged.
 */
function qsl_limit_audit(PDO $pdo, string $kind): void {
    if (qsl_rate_limit('audit:' . $kind . ':' . qsl_limit_site(), 1, 86400) > 0) return;
    $before = $GLOBALS['qsl_business_audit_actor'] ?? null;
    $GLOBALS['qsl_business_audit_actor'] = 'visitor';
    try { business_audit($pdo, 'visitor_limit', 'site', '', ['kind' => $kind]); }
    catch (Throwable $error) { error_log('Visitor limit not recorded: ' . get_class($error)); }
    finally { if ($before === null) unset($GLOBALS['qsl_business_audit_actor']); else $GLOBALS['qsl_business_audit_actor'] = $before; }
}

/**
 * Visitor uploads (eQSL proofs) this site took in the last 24 hours, with the new one: over QSL_UPLOADS_PER_DAY or
 * QSL_UPLOAD_BYTES_PER_DAY it answers 429 with the same neutral sentence as a full member quota (no figures).
 */
function qsl_upload_quota(PDO $pdo, int $incoming): void {
    $row = $pdo->query('SELECT COUNT(*) AS n, COALESCE(SUM(OCTET_LENGTH(image_data)),0) AS bytes FROM qsl_eqsl_proofs WHERE created_at > UTC_TIMESTAMP() - INTERVAL 1 DAY')->fetch(PDO::FETCH_ASSOC);
    if ((int) $row['n'] + 1 <= QSL_UPLOADS_PER_DAY && (int) $row['bytes'] + $incoming <= QSL_UPLOAD_BYTES_PER_DAY) return;
    qsl_limit_audit($pdo, 'eqsl_upload');
    qsl_limit_refuse(3600, '本站暂时无法接收凭证图片，请稍后再试或直接联系电台。');
}
