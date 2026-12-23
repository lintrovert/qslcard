<?php
declare(strict_types=1);
// 系统设置 → 诊断 (system administrator only, api/diagnostics.php): a read-only check of the server, the files, the
// database and the background work.
//
// Section: {title, items}. Item: {label, value, state: ok | info | warn | error, args?, time?, hint?, hint_args?}.
// label, value and hint are catalog texts ({0}, {1} … filled from args / hint_args on the page); time is an ISO moment
// the page shows in the visitor's own way. Nothing secret goes in: no passwords, keys, tokens, addresses of databases
// or full server paths. A section that fails becomes one error line, so one problem never hides the rest.

const DIAGNOSTICS_PHP = '8.1.0';          // oldest PHP the site is written for
const DIAGNOSTICS_UPLOAD = 8 * 1048576;   // one card photo may be 8 MB
const DIAGNOSTICS_CTY_DAYS = 365;         // a country file older than this misses new entities and prefixes
const DIAGNOSTICS_BACKUP_DAYS = 30;

function diagnostics_item(string $label, string $value, string $state = 'ok', array $extra = []): array
{
    return ['label' => $label, 'value' => $value, 'state' => $state] + $extra;
}

/** An ini size ("64M", "1G", "-1") in bytes; -1 = no limit. */
function diagnostics_bytes(string $value): int
{
    $value = trim($value); $number = (int) $value;
    if ($number < 0) return -1;
    return $number * (['K' => 1024, 'M' => 1048576, 'G' => 1073741824][strtoupper(substr($value, -1))] ?? 1);
}

function diagnostics_size(int|float $bytes): string
{
    return $bytes >= 1073741824 ? number_format($bytes / 1073741824, 1) . ' GB' : ($bytes >= 1048576 ? number_format($bytes / 1048576, 1) . ' MB' : max(0, (int) ceil($bytes / 1024)) . ' KB');
}

function diagnostics_iso(int $time): string { return gmdate('Y-m-d\TH:i:s\Z', $time); }

/** Every section. */
function diagnostics_report(PDO $pdo, string $root): array
{
    $sections = [];
    foreach (['本站' => 'site', '服务器' => 'server', 'PHP 扩展' => 'extensions', 'PHP 设置' => 'settings', '文件与目录' => 'files', '后台任务' => 'worker', '邮件' => 'mail', '日志数据' => 'log'] as $title => $part) {
        try { $items = ('diagnostics_' . $part)($pdo, $root); }
        catch (Throwable $error) {
            error_log('Diagnostics failed: ' . $part . ' ' . get_class($error));
            $items = [diagnostics_item('检查失败', get_class($error), 'error')];
        }
        $sections[] = ['key' => $part, 'title' => $title, 'items' => $items];
    }
    return $sections;
}

/** {error, warn}: how many lines need attention. */
function diagnostics_counts(array $sections): array
{
    $counts = ['error' => 0, 'warn' => 0];
    foreach ($sections as $section) foreach ($section['items'] as $item) if (isset($counts[$item['state'] ?? ''])) $counts[$item['state']]++;
    return $counts;
}

function diagnostics_site(PDO $pdo, string $root): array
{
    $one = static fn(string $sql): int => (int) $pdo->query($sql)->fetchColumn();
    // the release copies every file, so the newest program file says how fresh this copy is
    $newest = 0;
    foreach (['backend/lib/*.php', 'public/api/*.php', 'public/assets/*', 'public/*.html'] as $pattern) foreach (glob($root . '/' . $pattern) ?: [] as $file) $newest = max($newest, (int) @filemtime($file));
    $items = [diagnostics_item('程序文件更新时间', '', 'info', ['time' => diagnostics_iso($newest)])];
    $pending = qsl_schema_pending($pdo);
    $items[] = $pending ? diagnostics_item('数据库结构', '还有 {0} 项待更新', 'warn', ['args' => [count($pending)], 'hint' => '将在下次打开网页时自动补齐；如状态持续不变，请查看服务器错误日志。'])
        : diagnostics_item('数据库结构', '已是最新');
    $items[] = diagnostics_item('QSO', '{0} 条', 'info', ['args' => [$one('SELECT COUNT(*) FROM qsl_log_qsos')]]);
    $items[] = diagnostics_item('卡片', '{0} 张', 'info', ['args' => [$one('SELECT COUNT(*) FROM qsl_cards')]]);
    $items[] = diagnostics_item('成员账号', '{0} 个', 'info', ['args' => [(int) platform_db()->query("SELECT COUNT(*) FROM qsl_platform_users WHERE status='active'")->fetchColumn()]]);
    return $items;
}

function diagnostics_server(PDO $pdo, string $root): array
{
    $old = version_compare(PHP_VERSION, DIAGNOSTICS_PHP, '<');
    $items = [diagnostics_item('PHP', PHP_VERSION . ' (' . PHP_SAPI . ')', $old ? 'error' : 'ok', $old ? ['hint' => '本站需要 PHP {0} 或更高版本。', 'hint_args' => [DIAGNOSTICS_PHP]] : [])];
    $items[] = diagnostics_item('网页服务器', preg_replace('/[^A-Za-z0-9 .\/_-]/', '', substr((string) ($_SERVER['SERVER_SOFTWARE'] ?? ''), 0, 60)) ?: '未知', 'info');
    $items[] = diagnostics_item('数据库', substr((string) $pdo->query('SELECT VERSION()')->fetchColumn(), 0, 80), 'info');
    $times = [];
    for ($i = 0; $i < 5; $i++) { $t = hrtime(true); $pdo->query('SELECT 1')->fetchColumn(); $times[] = (hrtime(true) - $t) / 1e6; }
    sort($times); $ms = $times[2];
    $items[] = diagnostics_item('数据库延迟', '{0} 毫秒', $ms > 150 ? 'error' : ($ms > 20 ? 'warn' : 'ok'), ['args' => [$ms < 10 ? number_format($ms, 1) : (string) round($ms)]]
        + ($ms > 20 ? ['hint' => '每次查询均产生该延迟。数据库与网站位于同一服务器时，通常低于 1 毫秒。'] : []));
    $clock = (int) $pdo->query('SELECT UNIX_TIMESTAMP()')->fetchColumn(); $drift = abs($clock - time());
    $items[] = diagnostics_item('服务器时间', '', $drift > 5 ? 'warn' : 'ok', ['time' => diagnostics_iso(time())] + ($drift > 5 ? ['hint' => '与数据库的时间相差 {0} 秒，请校准两边的时间。', 'hint_args' => [$drift]] : []));
    $items[] = diagnostics_item('OpenSSL', OPENSSL_VERSION_TEXT, 'info');
    $free = @disk_free_space($root);
    if ($free !== false) $items[] = diagnostics_item('磁盘剩余空间', diagnostics_size($free), $free < 200 * 1048576 ? 'error' : ($free < 1073741824 ? 'warn' : 'ok'));
    $cache = function_exists('opcache_get_status') && (bool) ini_get('opcache.enable');
    $items[] = diagnostics_item('OPcache', $cache ? '已开启' : '未开启', $cache ? 'ok' : 'info', $cache ? [] : ['hint' => '开启后可提升 PHP 页面的响应速度。']);
    return $items;
}

function diagnostics_extensions(PDO $pdo, string $root): array
{
    $items = [];
    // [needed: true = the site cannot work without it, what needs it]
    foreach (['pdo_mysql' => [true, '连接数据库'], 'openssl' => [true, '加密保存密码和密钥'], 'mbstring' => [true, '处理中文等文字'], 'curl' => [false, '物流查询和外部接口'],
        'gd' => [false, '收卡图片和申请图片'], 'sodium' => [false, '加密备份'], 'zlib' => [false, '归档操作记录'], 'exif' => [false, '按拍摄方向转正照片']] as $name => [$needed, $use])
        $items[] = extension_loaded($name) ? diagnostics_item($name, '已安装', 'ok', ['hint' => $use]) : diagnostics_item($name, '未安装', $needed ? 'error' : 'warn', ['hint' => $use]);
    return $items;
}

function diagnostics_settings(PDO $pdo, string $root): array
{
    $items = [];
    foreach (['memory_limit' => 128 * 1048576, 'upload_max_filesize' => DIAGNOSTICS_UPLOAD, 'post_max_size' => DIAGNOSTICS_UPLOAD] as $name => $least) {
        $value = (string) ini_get($name); $bytes = diagnostics_bytes($value);
        $low = $bytes >= 0 && $bytes < $least && !($name === 'post_max_size' && $bytes === 0);   // post_max_size 0 = no limit
        $items[] = diagnostics_item($name, $value, $low ? 'warn' : 'ok', $low ? ['hint' => '建议至少 {0}。', 'hint_args' => [diagnostics_size($least)]] : []);
    }
    $seconds = (int) ini_get('max_execution_time');
    $items[] = diagnostics_item('max_execution_time', (string) $seconds, $seconds !== 0 && $seconds < 30 ? 'warn' : 'ok', $seconds !== 0 && $seconds < 30 ? ['hint' => '建议至少 {0} 秒。', 'hint_args' => [30]] : []);
    $items[] = ini_get('display_errors') && !in_array(strtolower((string) ini_get('display_errors')), ['0', 'off', 'stderr'], true)
        ? diagnostics_item('display_errors', '已开启', 'warn', ['hint' => '公开网站应关闭，避免把错误详情显示给访客。']) : diagnostics_item('display_errors', '已关闭');
    return $items;
}

function diagnostics_files(PDO $pdo, string $root): array
{
    clearstatcache();
    $items = [];
    $cache = $root . '/backend/cache';
    $files = glob($cache . '/*.cache') ?: [];
    $items[] = is_dir($cache) && is_writable($cache)
        ? diagnostics_item('缓存目录', '可写入，{0} 个文件，共 {1}', 'ok', ['args' => [count($files), diagnostics_size(array_sum(array_map(static fn(string $f): int => (int) @filesize($f), $files)))]])
        : diagnostics_item('缓存目录', '无法写入', 'warn', ['hint' => '页面响应将变慢，后台任务无法启动。请为 PHP 授予 backend/cache 的写入权限。']);
    $key = $root . '/backend/tenant-config/.vault-runtime.php';
    $items[] = is_file($key) && is_readable($key) ? diagnostics_item('加密密钥', '已就绪') : diagnostics_item('加密密钥', '缺少', 'error', ['hint' => '已保存的密码和密钥无法解密。请从备份恢复 backend/tenant-config。']);
    $items[] = is_file($root . '/backend/install.lock') ? diagnostics_item('安装入口', '已锁定') : diagnostics_item('安装入口', '未锁定', 'error', ['hint' => '缺少 backend/install.lock，安装程序可能被他人重新运行。']);
    require_once __DIR__ . '/dxcc-lookup.php';
    $cty = (int) @filemtime(DXCC_CTY_FILE);
    if ($cty) {
        $stale = $cty < time() - DIAGNOSTICS_CTY_DAYS * 86400;
        $items[] = diagnostics_item('DXCC 国家文件', '{0} 个实体', $stale ? 'warn' : 'ok', ['args' => [count(dxcc_entity_list())], 'time' => diagnostics_iso($cty),
            'hint' => $stale ? '文件已超过一年未更新，可能缺少新增前缀。可从 country-files.com 下载最新的 cty.csv，并替换 backend/data/cty.csv。' : '来自 country-files.com，保存在 backend/data/cty.csv。']);
    } else $items[] = diagnostics_item('DXCC 国家文件', '缺少', 'error', ['hint' => '请将 cty.csv 恢复到 backend/data。']);
    require_once __DIR__ . '/web-backup.php';
    $backup = web_backup_status($root); $last = $backup['items'][0] ?? null;
    if (!$backup['directory_ready']) $items[] = diagnostics_item('数据备份', '备份目录尚未就绪', 'warn', ['hint' => '请在“数据备份”中查看说明。']);
    elseif (!$last) $items[] = diagnostics_item('数据备份', '暂无备份', 'warn', ['hint' => '请在“数据备份”中创建首份备份。']);
    else {
        $failed = $last['verify_ok'] === false; $old = strtotime($last['created_at']) < time() - DIAGNOSTICS_BACKUP_DAYS * 86400;
        $items[] = diagnostics_item('最近一次备份', $failed ? '校验失败，勿依赖' : ($last['verify_ok'] ? '校验通过' : '未校验'), $failed ? 'error' : ($old || !$last['verify_ok'] ? 'warn' : 'ok'),
            ['time' => $last['created_at']] + ($old ? ['hint' => '距离上次备份已超过 {0} 天。', 'hint_args' => [DIAGNOSTICS_BACKUP_DAYS]] : []));
    }
    return $items;
}

function diagnostics_worker(PDO $pdo, string $root): array
{
    require_once __DIR__ . '/worker.php';
    require_once __DIR__ . '/cli-process.php';
    $status = qsl_worker_public_status();
    $can = qsl_cli_binary() !== null && function_exists('proc_open');
    $items = [];
    if ($status['running']) $items[] = diagnostics_item('后台进程', '运行中', 'ok', ['time' => $status['beat']]);
    elseif ($status['state'] === 'off') $items[] = diagnostics_item('后台进程', '无待处理任务，已停止', 'info', ['hint' => '存在定时任务时自动启动。']);
    elseif (!$can) $items[] = diagnostics_item('后台进程', '无法启动', 'warn', ['hint' => '服务器无可用的 PHP 命令行，或已禁用 proc_open。定时任务改为在网页被访问时执行。']);
    else $items[] = diagnostics_item('后台进程', '未运行', 'warn', ($status['beat'] ? ['time' => $status['beat']] : []) + ['hint' => '将在下次网页被访问时自动启动，也可点击“启动后台进程”。']);
    // the latest result of every job (kept across restarts), failed ones by name
    $jobs = json_decode((string) @file_get_contents(qsl_worker_dir() . '/worker-jobs.json'), true);
    $jobs = array_filter(is_array($jobs) ? $jobs : [], static fn($job): bool => is_array($job) && (int) ($job['at'] ?? 0) > time() - 7 * 86400);
    $failed = array_filter($jobs, static fn(array $job): bool => (int) ($job['code'] ?? 0) !== 0 || in_array($job['status'] ?? '', ['failed', 'timeout'], true));
    if ($jobs) $items[] = diagnostics_item('定时任务', '{0} 项，其中 {1} 项最近一次失败', $failed ? 'warn' : 'ok', ['args' => [count($jobs), count($failed)], 'time' => diagnostics_iso(max(array_map(static fn(array $job): int => (int) $job['at'], $jobs)))]);
    foreach (array_slice($failed, 0, 5) as $job)
        $items[] = diagnostics_item(preg_replace('/^[a-f0-9]{24}([a-f0-9]{8}):/', '…$1:', (string) ($job['key'] ?? '?')), '失败', 'warn', ['time' => diagnostics_iso((int) $job['at'])] + (is_string($job['error'] ?? null) && $job['error'] !== '' ? ['hint' => $job['error']] : []));
    return $items;
}

function diagnostics_mail(PDO $pdo, string $root): array
{
    $enabled = !empty($GLOBALS['platform_root_config']['mail']['enabled'] ?? app_config()['mail']['enabled'] ?? false);
    $items = [$enabled ? diagnostics_item('发信服务器', '已开启') : diagnostics_item('发信服务器', '未开启', 'info', ['hint' => '注册验证、密码找回和通知邮件均依赖此项。'])];
    $jobs = $pdo->query('SELECT status,COUNT(*) FROM qsl_mail_jobs GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
    $late = (int) $pdo->query("SELECT COUNT(*) FROM qsl_mail_jobs WHERE status='pending' AND due_at<UTC_TIMESTAMP()-INTERVAL 1 HOUR")->fetchColumn();
    $items[] = diagnostics_item('等待发送的访客邮件', '{0} 封', $late ? 'warn' : 'ok', ['args' => [(int) ($jobs['pending'] ?? 0)]] + ($late ? ['hint' => '其中 {0} 封已超过预定时间一小时，请检查发信服务器和后台进程。', 'hint_args' => [$late]] : []));
    $bad = (int) $pdo->query("SELECT COUNT(*) FROM qsl_mail_log WHERE status='failed' AND created_at>UTC_TIMESTAMP()-INTERVAL 30 DAY")->fetchColumn();
    $items[] = diagnostics_item('近 30 天发送失败', '{0} 封', $bad ? 'warn' : 'ok', ['args' => [$bad]]);
    return $items;
}

function diagnostics_log(PDO $pdo, string $root): array
{
    require_once __DIR__ . '/stations.php';
    $source = qso_log_key($pdo);
    $count = static function (string $sql, array $params) use ($pdo): int { $s = $pdo->prepare($sql); $s->execute($params); return (int) $s->fetchColumn(); };
    $stations = $count('SELECT COUNT(*) FROM qsl_stations', []);
    $items = [diagnostics_item('台站', '{0} 个', $stations ? 'ok' : 'warn', ['args' => [$stations]] + ($stations ? [] : ['hint' => '尚未添加台站。请在“用户设置 → 账号与安全”中添加。']))];
    $orphans = $count('SELECT COUNT(*) FROM qsl_log_qsos q LEFT JOIN qsl_stations s ON s.id=q.station_id WHERE q.source=? AND s.id IS NULL', [$source]);
    $items[] = diagnostics_item('未归属台站的 QSO', '{0} 条', $orphans ? 'warn' : 'ok', ['args' => [$orphans]] + ($orphans ? ['hint' => '这些 QSO 所属的台站已不存在，按台站筛选时不显示。'] : []));
    // cards, receipts and requests that name a QSO no longer in the log
    $gone = $count('SELECT COUNT(*) FROM (SELECT DISTINCT qso_id FROM qsl_card_qsos WHERE source=?) c LEFT JOIN qsl_log_qsos q ON q.source=? AND q.qso_id=c.qso_id WHERE q.qso_id IS NULL', [$source, $source]);
    $items[] = diagnostics_item('卡片关联的 QSO 已不在日志中', '{0} 条', $gone ? 'info' : 'ok', ['args' => [$gone]] + ($gone ? ['hint' => '卡片仍保留当时的 QSO 内容，不影响寄送。'] : []));
    return $items;
}

/** Deletes the cached copies in backend/cache (they are rebuilt when needed); returns how many. */
function diagnostics_clear_cache(string $root): int
{
    $count = 0;
    foreach (glob($root . '/backend/cache/*.cache') ?: [] as $file) if (is_file($file) && !is_link($file) && @unlink($file)) $count++;
    clearstatcache();
    return $count;
}
