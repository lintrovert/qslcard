<?php
declare(strict_types=1);
// 系统设置 → 站点功能 (system administrator only): GET the site-wide switches; POST {action:'set', key, enabled} or
// {action:'reset', key} (key 'all' = every feature back to its default). Each change goes to the platform log.
require __DIR__ . '/../../backend/lib/bootstrap.php';
require_once __DIR__ . '/../../backend/lib/site-features.php';
handle_cors(); header('Cache-Control: no-store'); platform_root_only();
try {
    $method = $_SERVER['REQUEST_METHOD'];
    if ($method === 'GET') json_response(['data' => ['features' => site_features_public()]]);
    if ($method !== 'POST') json_response(['error' => '仅支持 GET 或 POST。'], 405);
    $input = read_json(); $action = $input['action'] ?? ''; $key = $input['key'] ?? null;
    if (!is_string($key)) throw new InvalidArgumentException('不支持的站点功能。');
    if ($action === 'set') {
        if (!is_bool($input['enabled'] ?? null)) throw new InvalidArgumentException('开关格式不正确。');
        $changed = site_features_save([$key => $input['enabled']]);
    } elseif ($action === 'reset') $changed = site_features_reset($key === 'all' ? null : $key);
    else throw new InvalidArgumentException('不支持的操作。');
    if ($changed) {
        $now = site_features(); $details = [];
        foreach ($changed as $name) $details[$name] = $now[$name];
        platform_audit(site_features_db(), 'root', 'site_features', 'platform', ['features' => $details]);
        qsl_public_cache_bump();   // visitor pages (request page, widgets, public log, gallery) follow at once
        require_once __DIR__ . '/../../backend/lib/worker.php'; qsl_worker_ensure(true);   // the background worker follows the new settings
    }
    json_response(['data' => ['features' => site_features_public(), 'changed' => $changed]]);
} catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (Throwable $error) { error_log('Site features failed: ' . get_class($error)); json_response(['error' => '站点功能暂时无法读取或保存。'], 503); }
