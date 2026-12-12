<?php
declare(strict_types=1);
// Local development router (php -S 127.0.0.1:8090 dev-router.php), same rules as the production nginx config:
// only public/ is served. "/" runs index.php, "/api/<name>.php" runs an API script, "/<page>" serves <page>.html,
// listed asset types are served as files. Old addresses keep working: "/<page>.html" and "/frontend/..." redirect
// to the clean address, "/backend/api/<name>.php" answers as before.
if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
require_once __DIR__.'/backend/lib/http-security.php';
qsl_security_headers();
$public = realpath(__DIR__.'/public').DIRECTORY_SEPARATOR;
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
$query = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_QUERY);
$notFound = static function (): bool { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'Not found'; return true; };
$redirect = static function (string $to) use ($query): bool { header('Location: '.$to.($query !== null && $query !== '' ? '?'.$query : ''), true, 301); return true; };
$page = '[A-Za-z0-9][A-Za-z0-9_-]*';
$asset = '(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9][A-Za-z0-9_.-]*\.(?:js|css|svg|png|jpg|jpeg|webp|gif|ico|woff|woff2|ttf)';

if (preg_match('~^/frontend/('.$page.')\.html$~D', $path, $m)) return $redirect($m[1] === 'index' ? '/' : '/'.$m[1]);
if (preg_match('~^/frontend/('.$asset.')$~D', $path, $m)) return $redirect('/'.$m[1]);
if (preg_match('~^/('.$page.')\.html$~D', $path, $m)) return $redirect($m[1] === 'index' ? '/' : '/'.$m[1]);
if (preg_match('~^/backend/api/([a-z][a-z0-9-]*)\.php$~D', $path, $m)) $path = '/api/'.$m[1].'.php';

$script = null;
if ($path === '/widget') $script = 'api/widget.php';   // the request box other sites may frame (rendered by PHP, no script)
elseif (preg_match('~^/widgets/qcr/([A-Za-z0-9][A-Za-z0-9/]{1,31})$~D', $path, $m)) { $script = 'api/widget.php'; $_GET['station'] = $m[1]; }   // same box, Wavelog-style address
elseif (preg_match('~^/widgets/log/([A-Za-z0-9][A-Za-z0-9/]{1,31})$~D', $path, $m)) { $script = 'api/widget-log.php'; $_GET['station'] = $m[1]; }   // Public Log box for other sites (no script)
elseif (preg_match('~^/widgets/on_air/([A-Za-z0-9][A-Za-z0-9/]{1,31})$~D', $path, $m)) { $script = 'api/widget-radio.php'; $_GET['station'] = $m[1]; }   // radio status (like Wavelog's on-air widget)
elseif ($path === '/') $script = 'index.php';
elseif ($path === '/install.php') $script = 'install.php';
elseif (preg_match('~^/api/[a-z][a-z0-9-]*\.php$~D', $path)) $script = ltrim($path, '/');
if ($script !== null) {
    $file = realpath($public.$script);
    if (!$file || !is_file($file) || strncmp($file, $public, strlen($public)) !== 0) return $notFound();
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/'.$script;
    $_SERVER['SCRIPT_FILENAME'] = $file;
    unset($_SERVER['PATH_INFO']);
    chdir(dirname($file));
    require $file;
    return true;
}
if (preg_match('~^/('.$page.')$~D', $path, $m) && $m[1] !== 'index') {
    $file = realpath($public.$m[1].'.html');
    if (!$file || !is_file($file) || strncmp($file, $public, strlen($public)) !== 0) return $notFound();
    header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-cache');
    readfile($file);
    return true;
}
if (preg_match('~^/'.$asset.'$~D', $path)) {
    $file = realpath($public.ltrim($path, '/'));
    if (!$file || !is_file($file) || strncmp($file, $public, strlen($public)) !== 0) return $notFound();
    $types = ['js' => 'text/javascript; charset=utf-8', 'css' => 'text/css; charset=utf-8', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif', 'ico' => 'image/x-icon', 'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf'];
    header('Content-Type: '.$types[strtolower(pathinfo($file, PATHINFO_EXTENSION))]);
    readfile($file);
    return true;
}
return $notFound();
