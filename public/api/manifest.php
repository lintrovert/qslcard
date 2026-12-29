<?php
declare(strict_types=1);
// Web app manifest: what a phone needs to open the site from its Home Screen as an app (name, icons, full screen).
// Linked by the signed-in pages and the sign-in page only (web/admin.html, web/public.html), so a visitor who saves a
// request page or the public log keeps that page's own address. Holds nothing but the site's public name.
$root = dirname(__DIR__, 2);
require_once $root . '/backend/lib/http-security.php';
qsl_security_headers();
if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) qsl_http_reject('仅支持 GET。', 405);
$config = is_file($root . '/backend/config.php') ? require $root . '/backend/config.php' : [];
$default = 'QSL 卡片寄送管理';
$name = trim((string) ($config['app']['site_name'] ?? '')) ?: $default;
$icon = static fn(int $size, string $purpose): array => ['src' => "/assets/app-icon-$size.png", 'sizes' => "{$size}x$size", 'type' => 'image/png', 'purpose' => $purpose];
header('Content-Type: application/manifest+json; charset=utf-8');
header('Cache-Control: no-cache');
echo json_encode([
    'id' => '/', 'start_url' => '/', 'scope' => '/', 'display' => 'standalone',
    'name' => $name, 'short_name' => $name === $default ? 'QSL' : $name,   // the name under the icon (web/src/lib/home-screen.ts)
    'background_color' => '#ffffff', 'theme_color' => '#ffffff',
    'icons' => [$icon(192, 'any'), $icon(512, 'any'), $icon(192, 'maskable'), $icon(512, 'maskable')],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
