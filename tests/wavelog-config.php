<?php
declare(strict_types=1);
require __DIR__ . '/../backend/lib/bootstrap.php';
require __DIR__ . '/../backend/lib/wavelog.php';
function check(bool $ok): void {
    if (!$ok) { throw new RuntimeException('URL configuration test failed'); }
}
$config['wavelog'] = ['site_url' => 'https://example.test/logger/', 'callsign' => 'ba1test'];
check(wavelog_urls() === [
    'base_url' => 'https://example.test/logger/api/v2',
    'oqrs_url' => 'https://example.test/logger/widgets/oqrs/BA1TEST',
    'visitor_url' => 'https://example.test/logger/visitor/BA1TEST',
]);
$oldSource = wavelog_source();
$config['wavelog']['base_url'] = 'https://api.example.test/index.php/api/v2/';
$config['wavelog']['oqrs_url'] = 'https://public.example.test/requests';
check(wavelog_urls()['base_url'] === 'https://api.example.test/index.php/api/v2');
check(wavelog_urls()['oqrs_url'] === 'https://public.example.test/requests');
check(wavelog_source() !== $oldSource);
$config['wavelog'] = ['base_url' => 'https://legacy.example.test/api/v2/'];
check(wavelog_source() === hash('sha256', 'https://legacy.example.test/api/v2'));
check(wavelog_urls()['oqrs_url'] === '');
echo "PASS: site URL, subdirectory, overrides, legacy config, source identity\n";
