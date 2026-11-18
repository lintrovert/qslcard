<?php
declare(strict_types=1);
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/wavelog.php';
handle_cors();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_response(['error' => '仅支持 GET。'], 405);
}
$config = wavelog_urls();
$data = [];
foreach (['oqrs_url'] as $key) {
    $url = $config[$key] ?? '';
    $data[$key] = parse_url($url, PHP_URL_SCHEME) === 'https' ? $url : '';
}
json_response(['data' => $data]);
