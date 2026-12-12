<?php
declare(strict_types=1);
// The signed-in account's widgets (设置 → 控件): the QSL request box, the Public Log box and the radio status — each
// switched on or off on its own, what the radio status shows, and how each embed code was set up (theme, size).
// GET also gives the station call sign, whether Wavelog is connected, whether public logs are allowed (and the Public
// Log settings the log box follows) and the radios read right now, or why they cannot be read.
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/public-log.php';
require __DIR__ . '/../../backend/lib/widgets.php';
handle_cors(); header('Cache-Control: no-store'); require_admin();
$permitted = empty($GLOBALS['platform_tenant']) || platform_permissions($GLOBALS['platform_tenant'])['wavelog'];
$answer = static function (PDO $pdo) use ($permitted): void {
    $bridge = oqrs_config();
    $radio = ['ok' => false, 'error' => '', 'radios' => [], 'now' => time()];
    if (!$permitted) $radio['error'] = '这个账号没有 Wavelog 权限，不能使用电台状态控件。';
    else {
        try { $radio['radios'] = array_slice(widget_radios($bridge), 0, 10); $radio['ok'] = true; }
        catch (RuntimeException $error) { $radio['error'] = $error->getMessage(); }
    }
    json_response(['data' => ['widgets' => widget_settings($pdo), 'station' => widget_station(), 'tenant' => $GLOBALS['platform_tenant']['id'] ?? null,
        'configured' => !empty($bridge['enabled']) && (bool) ($bridge['station_ids'] ?? []), 'wavelog' => $permitted,
        'log_allowed' => public_log_allowed(), 'public_log' => public_log_settings($pdo), 'radio' => $radio]]);
};
try {
    $pdo = db();
    if ($_SERVER['REQUEST_METHOD'] === 'GET') $answer($pdo);
    if ($_SERVER['REQUEST_METHOD'] !== 'PUT') json_response(['error' => '不支持的请求方法。'], 405);
    $settings = validate_widget_settings(read_json());
    $current = widget_settings($pdo);
    // switching on needs what the widget shows to be available; one already on may stay on (it shows its notice)
    if ($settings['log']['enabled'] && !$current['log']['enabled'] && !public_log_allowed()) throw new InvalidArgumentException('系统管理员尚未允许公开日志，暂时不能开启日志控件。');
    if ($settings['radio']['enabled'] && !$current['radio']['enabled'] && !$permitted) throw new InvalidArgumentException('这个账号没有 Wavelog 权限，不能使用电台状态控件。');
    $pdo->beginTransaction();
    try {
        $changed = widget_save($pdo, $settings);
        if ($changed) business_audit($pdo, 'settings_widgets', 'settings', 'widgets', ['fields' => $changed]);
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    $answer($pdo);
} catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (Throwable $error) { error_log('Widget settings error: ' . get_class($error)); json_response(['error' => '控件设置读写失败，请检查数据库连接及读写权限。'], 500); }
