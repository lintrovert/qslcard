<?php
declare(strict_types=1);
// PHP command-line processes started by the site itself (no cron, systemd or other system controller): the password
// recovery mailer and the background worker (lib/worker.php) are launched this way from an ordinary request.

/** The PHP command-line binary: config app.php_cli (or the older app.recovery_php_cli), else the usual places. */
function qsl_cli_binary(): ?string
{
    $app = function_exists('app_config') ? (app_config()['app'] ?? []) : [];
    $configured = (string) ($app['php_cli'] ?? $app['recovery_php_cli'] ?? '');
    $candidates = $configured !== '' ? [$configured] : [PHP_BINDIR . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php'), '/usr/bin/php', '/usr/local/bin/php'];
    if ($configured === '' && in_array(PHP_SAPI, ['cli', 'cli-server'], true)) array_unshift($candidates, PHP_BINARY);
    foreach (array_unique($candidates) as $path) {
        $real = is_string($path) ? realpath($path) : false;
        if ($real && is_file($real) && is_executable($real)) return $real;
    }
    return null;
}

/**
 * Starts `php <script> <args…>` in the background, detached from this request (it keeps running after the response).
 * True when the process was launched; false when PHP CLI or proc_open is not available here.
 */
function qsl_cli_spawn(string $script, array $args = []): bool
{
    $binary = qsl_cli_binary();
    if (!$binary || !function_exists('proc_open') || !is_file($script)) return false;
    foreach ($args as $arg) if (!is_string($arg) || !preg_match('/^--[a-z][a-z-]*(=[A-Za-z0-9:_.-]*)?$/D', $arg)) throw new InvalidArgumentException('Invalid process argument');
    try {
        if (PHP_OS_FAMILY === 'Windows') {
            $powershell = (getenv('SystemRoot') ?: 'C:\\Windows') . '\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
            if (!is_file($powershell) || !function_exists('iconv')) return false;
            $quote = static fn(string $s): string => "'" . str_replace("'", "''", $s) . "'";
            $arguments = '"' . str_replace('"', '\\"', $script) . '"' . ($args ? ' ' . implode(' ', $args) : '');
            $command = '$ErrorActionPreference = "Stop"; try { Start-Process -FilePath ' . $quote($binary) . ' -ArgumentList ' . $quote($arguments) . ' -WindowStyle Hidden; exit 0 } catch { exit 1 }';
            $run = [$powershell, '-NoProfile', '-NonInteractive', '-EncodedCommand', base64_encode(iconv('UTF-8', 'UTF-16LE', $command))];
        } else {
            $run = ['/bin/sh', '-c', 'nohup ' . escapeshellarg($binary) . ' ' . escapeshellarg($script) . ($args ? ' ' . implode(' ', array_map('escapeshellarg', $args)) : '') . ' </dev/null >/dev/null 2>&1 &'];
        }
        // 'null' and not a file: where open_basedir is set, PHP refuses to open /dev/null by name
        $process = @proc_open($run, [0 => ['null'], 1 => ['null'], 2 => ['null']], $pipes, dirname(__DIR__, 2), null, ['bypass_shell' => true]);
        return is_resource($process) && proc_close($process) === 0;
    } catch (Throwable $error) { error_log('Background process launch failed: ' . get_class($error)); return false; }
}

/**
 * Runs `php <script> <args…>` and waits (at most $timeout seconds, then it is stopped). Returns [exit code, stdout];
 * exit code -1 = could not start or was stopped for taking too long. $tick is called about every 5 s while it runs.
 */
function qsl_cli_run(string $binary, string $script, array $args, int $timeout, ?callable $tick = null): array
{
    if (!function_exists('proc_open')) return [-1, ''];
    $process = @proc_open(array_merge([$binary, $script], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2), null, ['bypass_shell' => true]);
    if (!is_resource($process)) return [-1, ''];
    fclose($pipes[0]); stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
    $out = ''; $deadline = microtime(true) + max(1, $timeout); $code = -1; $nextTick = microtime(true) + 5;
    while (true) {
        $out .= (string) stream_get_contents($pipes[1]); stream_get_contents($pipes[2]);
        $status = proc_get_status($process);
        if (!$status['running']) { $code = (int) $status['exitcode']; break; }
        if (microtime(true) > $deadline) { proc_terminate($process); $code = -1; break; }
        if ($tick && microtime(true) >= $nextTick) { $tick(); $nextTick = microtime(true) + 5; }
        usleep(100000);
    }
    $out .= (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]); fclose($pipes[2]); proc_close($process);
    return [$code, substr($out, 0, 65536)];
}
