<?php
declare(strict_types=1);
// Web-triggered encrypted backups (main-site administrator). Archives and the single backup key live outside
// the web root and are never downloadable or displayed through the web; restore stays command-line only.
require_once __DIR__ . '/backup.php';

function web_backup_dir(string $root): string {
    $dir = app_config()['backup']['directory'] ?? (dirname($root) . DIRECTORY_SEPARATOR . 'qsl-backups');
    if (!is_string($dir) || $dir === '') throw new RuntimeException('BACKUP_DIRECTORY_INVALID');
    return rtrim($dir, '/\\');
}

function web_backup_key_path(string $root): string { return web_backup_dir($root) . DIRECTORY_SEPARATOR . 'key' . DIRECTORY_SEPARATOR . 'backup.key'; }

function web_backup_name_valid(string $name): bool { return (bool) preg_match('/^qsl-[0-9]{8}-[0-9]{6}-[a-f0-9]{6}\.qslbackup$/D', $name); }

function web_backup_path(string $root, string $name): string {
    if (!web_backup_name_valid($name)) throw new InvalidArgumentException('备份文件名无效。');
    $path = web_backup_dir($root) . DIRECTORY_SEPARATOR . $name;
    if (!is_file($path) || is_link($path)) throw new InvalidArgumentException('备份不存在。');
    return $path;
}

function web_backup_status(string $root): array {
    $dir = web_backup_dir($root);
    $usable = is_dir($dir) && is_writable($dir) && !backup_inside((string) realpath($dir), (string) realpath($root));
    $items = [];
    if (is_dir($dir)) {
        foreach (glob($dir . DIRECTORY_SEPARATOR . 'qsl-*.qslbackup') ?: [] as $path) {
            $name = basename($path); if (!web_backup_name_valid($name) || is_link($path)) continue;
            $meta = is_file($path . '.json') ? (json_decode((string) file_get_contents($path . '.json'), true) ?: []) : [];
            $items[] = ['name' => $name, 'size' => filesize($path), 'created_at' => gmdate('Y-m-d\TH:i:s\Z', filemtime($path)),
                'databases' => $meta['databases'] ?? null, 'tables' => $meta['tables'] ?? null, 'rows' => $meta['rows'] ?? null, 'files' => $meta['files'] ?? null,
                'sha256' => $meta['sha256'] ?? null, 'verified_at' => $meta['verified_at'] ?? null, 'verify_ok' => $meta['verify_ok'] ?? null];
        }
    }
    usort($items, static fn($a, $b) => strcmp($b['name'], $a['name']));
    $free = $usable ? @disk_free_space($dir) : false;
    return ['directory_ready' => $usable, 'key_ready' => is_file(web_backup_key_path($root)), 'free_bytes' => $free === false ? null : (int) $free, 'items' => $items];
}

function web_backup_init_key(string $root): void {
    $dir = web_backup_dir($root); $keyDir = $dir . DIRECTORY_SEPARATOR . 'key';
    if (!is_dir($dir) || !is_writable($dir)) throw new InvalidArgumentException('备份目录不存在或不可写，请先在服务器上创建：' . $dir);
    if (backup_inside((string) realpath($dir), (string) realpath($root))) throw new RuntimeException('BACKUP_PATH_MUST_BE_OUTSIDE_WEBROOT');
    if (!is_dir($keyDir) && !@mkdir($keyDir, 0700)) throw new RuntimeException('BACKUP_KEY_DIR');
    @chmod($keyDir, 0700);
    $handle = @fopen(web_backup_key_path($root), 'xb');
    if (!$handle) throw new InvalidArgumentException('备份密钥已存在，不能覆盖。');
    try { @chmod(web_backup_key_path($root), 0600); backup_write_bytes($handle, bin2hex(random_bytes(32)) . "\n"); fflush($handle); }
    finally { fclose($handle); }
}

/** Runs a full encrypted backup and its independent verification. Holds the site in maintenance for its duration. */
function web_backup_create(string $root): array {
    $dir = web_backup_dir($root);
    if (!is_file(web_backup_key_path($root))) throw new InvalidArgumentException('请先生成备份密钥。');
    $guard = @fopen($dir . DIRECTORY_SEPARATOR . '.web-backup.lock', 'c');
    if (!$guard || !flock($guard, LOCK_EX | LOCK_NB)) throw new InvalidArgumentException('已有备份正在进行，请稍后刷新。');
    try {
        $latest = web_backup_status($root)['items'][0]['created_at'] ?? null;
        if ($latest && strtotime($latest) > time() - 300) throw new InvalidArgumentException('5 分钟内只能创建一次备份。');
        $password = backup_password(web_backup_key_path($root), $root);
        $name = 'qsl-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.qslbackup';
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        // This request holds a shared maintenance lease; release it so the backup can take the exclusive one.
        unset($GLOBALS['qsl_operations_lock']); gc_collect_cycles();
        @set_time_limit(900); @ini_set('memory_limit', '512M');
        try { $report = backup_create($root, $path, $password); }
        finally { if (function_exists('sodium_memzero')) sodium_memzero($password); }
        @chmod($path, 0600);
        $meta = ['databases' => $report['databases'], 'tables' => $report['tables'], 'rows' => $report['rows'], 'files' => $report['files'],
            'sha256' => hash_file('sha256', $path), 'verified_at' => gmdate('Y-m-d\TH:i:s\Z'), 'verify_ok' => true];
        file_put_contents($path . '.json', json_encode($meta, JSON_THROW_ON_ERROR)); @chmod($path . '.json', 0600);
        return ['name' => $name] + $meta;
    } finally { flock($guard, LOCK_UN); fclose($guard); }
}

function web_backup_verify(string $root, string $name): array {
    $path = web_backup_path($root, $name);
    $password = backup_password(web_backup_key_path($root), $root);
    $metaPath = $path . '.json'; $meta = is_file($metaPath) ? (json_decode((string) file_get_contents($metaPath), true) ?: []) : [];
    try {
        $report = backup_verify($path, $password, $root);
        $meta = array_replace($meta, ['tables' => $report['tables'], 'rows' => $report['rows'], 'databases' => count($report['manifest']['databases']), 'files' => count($report['manifest']['files']), 'verify_ok' => true]);
    } catch (Throwable $error) {
        $meta['verify_ok'] = false;
        $code = preg_match('/^[A-Z][A-Z0-9_]{1,100}$/D', $error->getMessage()) ? $error->getMessage() : 'BACKUP_VERIFY_FAILED';
        $meta['verified_at'] = gmdate('Y-m-d\TH:i:s\Z'); file_put_contents($metaPath, json_encode($meta, JSON_THROW_ON_ERROR)); @chmod($metaPath, 0600);
        throw new InvalidArgumentException('校验失败（' . $code . '）：备份已损坏或与密钥不匹配，请勿依赖此备份。');
    } finally { if (function_exists('sodium_memzero')) sodium_memzero($password); }
    $meta['sha256'] = hash_file('sha256', $path); $meta['verified_at'] = gmdate('Y-m-d\TH:i:s\Z');
    file_put_contents($metaPath, json_encode($meta, JSON_THROW_ON_ERROR)); @chmod($metaPath, 0600);
    return ['name' => $name] + $meta;
}

function web_backup_delete(string $root, string $name, $confirm): void {
    $path = web_backup_path($root, $name);
    if ($confirm !== $name) throw new InvalidArgumentException('请输入完整文件名确认删除。');
    if (!@unlink($path)) throw new RuntimeException('BACKUP_DELETE_FAILED');
    @unlink($path . '.json');
}
