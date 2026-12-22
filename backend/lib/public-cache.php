<?php
declare(strict_types=1);
// Visitor pages' public data, answered from the encrypted local cache (local-cache.php) so a visit does not wait for
// the database, which may be hosted far from this server (each round trip and connection then costs a lot).
// Only anonymous GET requests (no admin token) for: site.php (station name, footer, switches), oqrs.php's station
// data and station list (?station= / ?tenant= / ?action=directory) and the Public Log's pages (public-log.php, never
// its call-sign search). Never look-ups, checks or submissions.
// A copy younger than QSL_PUBLIC_CACHE_FRESH seconds is served as is. An older one (up to QSL_PUBLIC_CACHE_LIFE) is
// served at once and the script then runs after the response to refresh it (PHP-FPM only; elsewhere it runs as usual).
// Saving settings that change these answers starts a new generation (qsl_public_cache_bump), so changes show at once.
require_once __DIR__ . '/local-cache.php';

const QSL_PUBLIC_CACHE_FRESH = 60;
const QSL_PUBLIC_CACHE_LIFE = 86400;

function qsl_public_cache_generation_path(?string $root = null): string { return ($root ?? dirname(__DIR__, 2)) . '/backend/cache/public-generation'; }

function qsl_public_cache_generation(?string $root = null): string
{
    $value = @file_get_contents(qsl_public_cache_generation_path($root));
    return is_string($value) && preg_match('/^[a-f0-9]{16}$/D', trim($value)) ? trim($value) : '0';
}

/** Settings behind the public answers changed (request options, appearance, stations): older copies are unused. */
function qsl_public_cache_bump(?string $root = null): void
{
    $path = qsl_public_cache_generation_path($root);
    if (!is_dir(dirname($path)) && !@mkdir(dirname($path), 0700, true)) return;
    if (is_link($path)) return;
    $temp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
    if (@file_put_contents($temp, bin2hex(random_bytes(8))) !== false && @rename($temp, $path)) return;
    @unlink($temp);
}

/** Cache key for this request, or null when it must not be answered from the cache. */
function qsl_public_cache_key(): ?string
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || ($_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '') !== '' || ($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== '') return null;
    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    $allowed = ['site.php' => ['station', 'tenant'], 'oqrs.php' => ['station', 'tenant', 'action'], 'public-log.php' => ['station', 'tenant', 'page', 'year', 'map']];
    if (!isset($allowed[$script])) return null;
    $query = $_GET;
    foreach ($query as $name => $value) {
        if (!in_array($name, $allowed[$script], true) || !is_string($value) || strlen($value) > 64) return null;
    }
    if (isset($query['action']) && $query['action'] !== 'directory') return null;
    ksort($query);
    $db = function_exists('app_config') ? (app_config()['db'] ?? []) : [];
    return 'v2|' . $script . '?' . http_build_query($query) . '|' . qsl_public_cache_generation() . '|' . qsl_cache_database_key(is_array($db) ? $db : []);
}

/** Called by bootstrap before any database work. Serves a cached answer (and exits) or arranges to store this one. */
function qsl_public_cache_serve(): void
{
    try { $key = qsl_public_cache_key(); } catch (Throwable $error) { return; }
    if ($key === null) return;
    $hit = qsl_cache_read('public', $key);
    $data = is_array($hit['data'] ?? null) ? $hit['data'] : null;
    $refresh = $data !== null && (int) ($data['at'] ?? 0) < time() - QSL_PUBLIC_CACHE_FRESH;
    if ($data !== null && is_string($data['body'] ?? null) && (!$refresh || function_exists('fastcgi_finish_request'))) {
        http_response_code(200);
        foreach (['content_type' => 'Content-Type', 'cache_control' => 'Cache-Control'] as $field => $name) {
            if (is_string($data[$field] ?? null) && $data[$field] !== '' && !preg_match('/[\r\n]/', $data[$field])) header($name . ': ' . $data[$field]);
        }
        header('X-QSL-Cache: ' . ($refresh ? 'stale' : 'hit'));
        echo $data['body'];
        if (!$refresh) exit;
        // older copy sent; refresh it after the response (the visitor does not wait)
        fastcgi_finish_request();
        set_error_handler(static fn(int $no, string $message): bool => str_contains($message, 'headers already sent') || str_contains($message, 'Cannot modify header'), E_WARNING);
    }
    $quiet = $refresh && function_exists('fastcgi_finish_request');   // elsewhere no older copy was sent: this is the answer
    ob_start(static function (string $buffer, int $phase) use ($key, $quiet): string {
        static $body = '';
        $body .= $buffer;
        if ($phase & PHP_OUTPUT_HANDLER_FINAL) {
            // only a successful answer ({"data":…}, no error); the status code cannot tell once an older copy was sent
            $json = $body !== '' && strlen($body) < 1024 * 1024 ? json_decode($body, true) : null;
            if (http_response_code() === 200 && is_array($json) && array_key_exists('data', $json) && !isset($json['error'])) {
                $headers = ['content_type' => '', 'cache_control' => ''];
                foreach (headers_list() as $line) {
                    [$name, $value] = array_map('trim', explode(':', $line, 2) + [1 => '']);
                    if (strcasecmp($name, 'Content-Type') === 0) $headers['content_type'] = $value;
                    if (strcasecmp($name, 'Cache-Control') === 0) $headers['cache_control'] = $value;
                }
                if (str_starts_with($headers['content_type'], 'application/json')) qsl_cache_write('public', $key, ['at' => time(), 'body' => $body] + $headers, QSL_PUBLIC_CACHE_LIFE);
            }
        }
        return $quiet ? '' : $buffer;
    });
}
