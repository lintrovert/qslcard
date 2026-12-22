<?php
declare(strict_types=1);
// Public answer cache (public-cache.php): which requests may be answered from it (anonymous GET of site.php and of
// oqrs.php's station data / station list only, never with a token, never look-ups, checks or other parameters), that
// saving settings starts a new generation (new key), that a stored copy reads back, and that the request renewing an
// old copy gets a full answer on servers without PHP-FPM too. Temporary directory and a PHP server of its own only.
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$root = sys_get_temp_dir() . '/qsl_public_cache_' . bin2hex(random_bytes(5));
mkdir($root . '/backend/lib', 0700, true);
require __DIR__ . '/vault-fixture.php'; copy_vault_fixture($root);
file_put_contents($root . '/backend/tenant-config/.vault-runtime.php', '<?php return ' . var_export(base64_encode(random_bytes(32)), true) . ';');
copy(__DIR__ . '/../backend/lib/public-cache.php', $root . '/backend/lib/public-cache.php');
function app_config(): array { return ['db' => ['host' => '127.0.0.1', 'database' => 'x']]; }
require $root . '/backend/lib/public-cache.php';
$server = null;
try {
    $key = static function (string $script, array $get, string $method = 'GET', array $headers = []): ?string {
        $_SERVER = ['REQUEST_METHOD' => $method, 'SCRIPT_NAME' => '/api/' . $script] + $headers; $_GET = $get;
        return qsl_public_cache_key();
    };
    foreach ([['site.php', []], ['site.php', ['station' => 'BA1TEST']], ['site.php', ['tenant' => str_repeat('a', 32)]], ['oqrs.php', ['station' => 'BA1TEST']], ['oqrs.php', ['action' => 'directory']]] as [$script, $get]) {
        check($key($script, $get) !== null, 'Cacheable: ' . $script . ' ' . json_encode($get));
    }
    foreach ([
        ['oqrs.php', ['action' => 'lookup', 'callsign' => 'JA1AAA']], ['oqrs.php', ['action' => 'verify']], ['oqrs.php', ['station' => 'BA1TEST', 'callsign' => 'X']],
        ['site.php', ['session' => '1']], ['cards.php', []], ['widget.php', ['station' => 'BA1TEST']], ['site.php', ['station' => ['x']]], ['site.php', ['station' => str_repeat('A', 65)]],
    ] as [$script, $get]) check($key($script, $get) === null, 'Never cached: ' . $script . ' ' . json_encode($get));
    check($key('oqrs.php', ['station' => 'BA1TEST'], 'POST') === null, 'Never cached: POST');
    check($key('site.php', [], 'GET', ['HTTP_X_ADMIN_TOKEN' => 'abc']) === null && $key('site.php', [], 'GET', ['HTTP_AUTHORIZATION' => 'Bearer x']) === null, 'Never cached with a token');
    check($key('site.php', ['station' => 'BA1TEST', 'tenant' => 'x']) === $key('site.php', ['tenant' => 'x', 'station' => 'BA1TEST']), 'Parameter order does not matter');
    check($key('site.php', ['station' => 'BA1TEST']) !== $key('site.php', ['station' => 'VR2ABC']), 'One copy per station');
    // saving settings: new generation, new key; a stored copy reads back under its own key only
    $before = $key('oqrs.php', ['station' => 'BA1TEST']);
    qsl_cache_write('public', $before, ['at' => time(), 'body' => '{"data":{}}'], 60, $root);
    check((qsl_cache_read('public', $before, $root)['data']['body'] ?? '') === '{"data":{}}', 'Stored copy reads back');
    qsl_public_cache_bump($root);
    check(qsl_public_cache_generation($root) !== '0' && $key('oqrs.php', ['station' => 'BA1TEST']) !== $before, 'Saving settings starts a new generation');
    $second = qsl_public_cache_generation($root); qsl_public_cache_bump($root);
    check(qsl_public_cache_generation($root) !== $second, 'Every save starts another one');
    // over HTTP: stored on the first visit, served from the copy, renewed once it is old, never an empty answer
    file_put_contents($root . '/site.php', "<?php\nfunction app_config(): array { return ['db' => ['host' => '127.0.0.1', 'database' => 'x']]; }\nrequire __DIR__ . '/backend/lib/public-cache.php';\nqsl_public_cache_serve();\nheader('Content-Type: application/json; charset=utf-8');\n\$n = (int) @file_get_contents(__DIR__ . '/count') + 1; file_put_contents(__DIR__ . '/count', \$n);\necho json_encode(['data' => ['n' => \$n]]); exit;\n");
    $socket = stream_socket_server('tcp://127.0.0.1:0'); $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1); fclose($socket);
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root], [['pipe', 'r'], ['file', $root . '/server.log', 'a'], ['file', $root . '/server.log', 'a']], $pipes, $root);
    $visit = static function () use ($port): string { return (string) @file_get_contents('http://127.0.0.1:' . $port . '/site.php'); };
    for ($i = 0; $i < 50 && ($first = $visit()) === ''; $i++) usleep(100000);
    check($first === '{"data":{"n":1}}' && $visit() === $first, 'Second visit served from the copy: ' . $first);
    $_SERVER = ['REQUEST_METHOD' => 'GET', 'SCRIPT_NAME' => '/site.php']; $_GET = [];
    $stored = qsl_cache_read('public', (string) qsl_public_cache_key(), $root)['data'] ?? null;
    check(is_array($stored) && $stored['body'] === $first, 'Stored by the server under the same key');
    qsl_cache_write('public', (string) qsl_public_cache_key(), ['at' => time() - QSL_PUBLIC_CACHE_FRESH - 5] + $stored, 600, $root);
    $renewed = $visit();
    check($renewed === '{"data":{"n":2}}', 'The visit that renews an old copy gets the new answer: ' . var_export($renewed, true));
    check($visit() === $renewed, 'The renewed copy is served');
    echo "PASS: public answer cache — anonymous GET of site.php and oqrs.php station data / list only (no token, no look-ups, checks, POST or other parameters), one copy per station, settings saves start a new generation, stored copies read back. Temporary directory only.\n";
} finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $item) $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    rmdir($root);
}
