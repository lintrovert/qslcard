<?php
// Site root "/": the records page once installed, otherwise the installer. The project root is one level up;
// only public/ is reachable from the web.
$root = dirname(__DIR__);
require_once $root.'/backend/lib/http-security.php';
qsl_security_headers();
header('Cache-Control: no-store');
if (!file_exists($root . '/backend/config.php')) { header('Location: /install.php'); exit; }
header('Content-Type: text/html; charset=utf-8');
readfile(__DIR__ . '/index.html');
