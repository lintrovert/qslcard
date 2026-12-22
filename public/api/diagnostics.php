<?php
declare(strict_types=1);
// 系统设置 → 诊断 (system administrator only). GET: every section with its findings (backend/lib/diagnostics.php).
// POST {action:'clear_cache'} deletes the cached copies; {action:'start_worker'} starts the background process now.
// Both answer with the fresh report.
require __DIR__ . '/../../backend/lib/bootstrap.php';
require_once __DIR__ . '/../../backend/lib/diagnostics.php';
handle_cors(); header('Cache-Control: no-store'); platform_root_only();
try {
    $root = dirname(__DIR__, 2); $method = $_SERVER['REQUEST_METHOD']; $done = [];
    if ($method === 'POST') {
        $action = read_json()['action'] ?? '';
        if ($action === 'clear_cache') $done = ['cleared' => diagnostics_clear_cache($root)];
        elseif ($action === 'start_worker') {
            require_once __DIR__ . '/../../backend/lib/worker.php';
            qsl_worker_ensure(true);
            for ($i = 0; $i < 20 && !qsl_worker_alive(); $i++) usleep(250000);   // its first heartbeat, up to 5 s
            $done = ['started' => qsl_worker_alive()];
        } else throw new InvalidArgumentException('不支持的操作。');
    } elseif ($method !== 'GET') json_response(['error' => '仅支持 GET 或 POST。'], 405);
    $sections = diagnostics_report(db(), $root);
    json_response(['data' => ['checked_at' => diagnostics_iso(time()), 'counts' => diagnostics_counts($sections), 'sections' => $sections] + $done]);
} catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (Throwable $error) { error_log('Diagnostics failed: ' . get_class($error)); json_response(['error' => '诊断暂时无法完成。'], 503); }
