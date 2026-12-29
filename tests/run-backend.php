<?php
declare(strict_types=1);
// Runs the self-contained backend tests one after another and sums up the results (Windows, Linux and macOS).
// Usage:  php tests/run-backend.php [name ...]        e.g.  php tests/run-backend.php schema-smoke mail-smoke
// Each test creates and drops its own temporary databases on the MySQL / MariaDB server at 127.0.0.1:3306 with the
// account in QSL_TEST_DB_USER / QSL_TEST_DB_PASSWORD. Every test runs with the same PHP as this script, from the
// project folder, and writes its output to a log file (the folder is printed at the end). Exit code 0 only when all
// selected tests passed. tests/received-smoke.php is not part of the list: it needs a running local site.
$root = dirname(__DIR__);
$tests = ['schema-smoke', 'install-smoke', 'platform-smoke', 'notifications-smoke', 'receipt-smoke', 'oqrs-smoke', 'performance-smoke',
    'backup-smoke', 'mail-smoke', 'mail-settings-smoke', 'mail-oauth-smoke', 'receipt-alert-smoke', 'public-gallery-smoke', 'web-backup-smoke', 'logbook-smoke',
    'legacy-upgrade-smoke', 'member-settings-smoke', 'site-features-smoke', 'public-log-smoke', 'visitor-limits-smoke', 'widgets-smoke', 'tracking-smoke', 'registration-quota-smoke', 'mail-bilingual', 'password-policy-smoke', 'password-recovery-smoke',
    'vault-smoke', 'db-tls-smoke', 'net-guard-smoke', 'http-security-smoke',
    'request-notice-smoke', 'public-cache-smoke', 'request-mails-smoke', 'mail-templates-smoke', 'dxcc-smoke', 'visitor-mails-smoke', 'audit-archive-smoke',
    'diagnostics-smoke', 'worker-smoke', 'card-scan-smoke', 'agreement-smoke', 'card-number-smoke'];
$tests = array_map(static fn(string $name): string => 'tests/' . $name . '.php', $tests);

$name = static fn(string $file): string => basename($file, '.php');
$wanted = array_map($name, array_slice($argv, 1));
if (array_intersect($wanted, ['-h', '--help'])) {
    echo "Usage: php tests/run-backend.php [name ...]\nTests: " . implode(' ', array_map($name, $tests)) . "\n";
    exit(0);
}
if ($wanted) {
    $unknown = array_diff($wanted, array_map($name, $tests));
    if ($unknown) { fwrite(STDERR, 'Unknown test: ' . implode(', ', $unknown) . "\nTests: " . implode(' ', array_map($name, $tests)) . "\n"); exit(2); }
    $tests = array_values(array_filter($tests, static fn(string $file): bool => in_array($name($file), $wanted, true)));
}
$logs = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qsl-test-logs';
if (!is_dir($logs) && !mkdir($logs, 0700, true) && !is_dir($logs)) { fwrite(STDERR, "Cannot create the log folder $logs\n"); exit(2); }

// the line that best sums up a test: its last PASS / SKIP / FAIL line or uncaught error, else its last line
$summary = static function (string $output): string {
    $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $output) ?: []), 'strlen'));
    $marked = array_values(array_filter($lines, static fn(string $line): bool => (bool) preg_match('/^(PASS|SKIP|FAIL)|Uncaught/', $line)));
    $line = $marked ? end($marked) : ($lines ? end($lines) : '');
    return preg_match('/^.{0,110}/su', $line, $match) ? $match[0] : substr($line, 0, 110);
};
$width = max(array_map(static fn(string $file): int => strlen($name($file)), $tests ?: ['']));
$failed = [];
foreach ($tests as $test) {
    $log = $logs . DIRECTORY_SEPARATOR . $name($test) . '.log';
    $start = hrtime(true);
    $process = proc_open([PHP_BINARY, $root . '/' . $test], [0 => ['pipe', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log . '.err', 'w']], $pipes, $root);
    if (!is_resource($process)) { $failed[] = $name($test); echo str_pad('FAIL', 6) . str_pad($name($test), $width + 2) . "   -   could not start PHP\n"; continue; }
    fclose($pipes[0]);
    $code = proc_close($process);
    $seconds = (hrtime(true) - $start) / 1e9;
    $last = $summary((string) @file_get_contents($log) . "\n" . (string) @file_get_contents($log . '.err'));
    $status = $code !== 0 ? 'FAIL' : (str_starts_with($last, 'SKIP') ? 'SKIP' : 'ok');
    if ($code !== 0) { $failed[] = $name($test); }
    printf("%-6s%-{$width}s  %6.1fs  %s%s\n", $status, $name($test), $seconds, $code !== 0 ? "(exit $code) " : '', $last);
}
printf("\n%d test%s, %d failed%s\nlogs: %s\n", count($tests), count($tests) === 1 ? '' : 's', count($failed), $failed ? ': ' . implode(', ', $failed) : '', $logs);
exit($failed ? 1 : 0);
