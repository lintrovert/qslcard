<?php
declare(strict_types=1);
// The signed-in account's widgets (设置 → 控件): the QSL request box and the Public Log box — each switched on or off on
// its own, and how each embed code was set up (theme, size). GET also gives the station call sign, whether the account
// may use the log and whether public logs are allowed (and the Public Log settings the log box follows).
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/public-log.php';
require __DIR__ . '/../../backend/lib/widgets.php';
handle_cors(); header('Cache-Control: no-store'); require_admin();
$answer = static function (PDO $pdo): void {
    $station = widget_station($pdo);
    json_response(['data' => ['widgets' => widget_settings($pdo), 'station' => $station, 'tenant' => $GLOBALS['platform_tenant']['id'] ?? null,
        'configured' => $station !== '', 'log' => logbook_allowed(),
        'log_allowed' => public_log_allowed(), 'public_log' => public_log_settings($pdo)]]);
};
try {
    $pdo = db();
    if ($_SERVER['REQUEST_METHOD'] === 'GET') $answer($pdo);
    if ($_SERVER['REQUEST_METHOD'] !== 'PUT') json_response(['error' => '不支持的请求方法。'], 405);
    $settings = validate_widget_settings(read_json());
    $current = widget_settings($pdo);
    // switching on needs what the widget shows to be available; one already on may stay on (it shows its notice)
    if ($settings['log']['enabled'] && !$current['log']['enabled'] && !public_log_allowed()) throw new InvalidArgumentException('系统管理员尚未允许公开日志，暂时不能开启日志控件。');
    $pdo->beginTransaction();
    try {
        $changed = widget_save($pdo, $settings);
        if ($changed) business_audit($pdo, 'settings_widgets', 'settings', 'widgets', ['fields' => $changed]);
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    $answer($pdo);
} catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (Throwable $error) { error_log('Widget settings error: ' . get_class($error)); json_response(['error' => '控件设置读写失败，请检查数据库连接及读写权限。'], 500); }
