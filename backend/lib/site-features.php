<?php
declare(strict_types=1);
// 站点功能 (系统设置): one switch per feature for the whole site — every account, the system administrator's own site
// included — each with a default that "恢复默认" puts back. Kept in the system administrator's database: open sign-up,
// invite codes and public logs in their own older columns of qsl_platform_settings, the public gallery in its own
// switch (the gallery is the system administrator's alone), and the rest in qsl_platform_settings.site_features (JSON,
// only the ones set away from their default). An account's own settings still apply on top (a member's permissions,
// its own public log, its widgets …); a feature switched off here is off whatever they say.

/** key => [default, where it is kept]. The order is the order of 系统设置 → 站点功能. */
function site_feature_list(): array {
    return [
        'requests' => ['default' => true],                                         // 访客来卡申请 (request page, request box)
        'eqsl' => ['default' => true],                                             // eQSL 卡申请 (the eQSL route on the request page)
        'public_log' => ['default' => false, 'column' => 'public_log_allowed'],    // 公开日志
        'gallery' => ['default' => false, 'gallery' => true],                      // 公开收卡图库
        'widgets' => ['default' => true],                                          // 外站控件 (request, log and radio boxes)
        'notifications' => ['default' => true],                                    // 寄卡邮件通知
        'receipt_alerts' => ['default' => true],                                   // 签收提醒
        'wavelog_sync' => ['default' => true],                                     // Wavelog 实时同步 (automatic; "刷新" still syncs)
        'registration' => ['default' => false, 'column' => 'registration_open'],   // 开放注册
        'invites' => ['default' => true, 'column' => 'invites_enabled'],           // 邀请码
    ];
}

function site_features_db(): PDO {
    return function_exists('platform_db') && isset($GLOBALS['platform_root_config']['db']) ? platform_db() : db();
}

/** key => on/off for the whole site: one small read (the database may be far away), so always current. */
function site_features(): array {
    $row = [];
    try {
        $row = site_features_db()->query('SELECT p.registration_open,p.invites_enabled,p.public_log_allowed,p.site_features,(SELECT public_enabled FROM qsl_gallery_settings WHERE id=1) AS gallery
            FROM (SELECT 1 AS one) x LEFT JOIN qsl_platform_settings p ON p.id=1')->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (PDOException $error) { if (!in_array($error->getCode(), ['42S02', '42S22'], true)) throw $error; }   // tables not made yet: the defaults
    $stored = json_decode((string) ($row['site_features'] ?? ''), true);
    if (!is_array($stored)) $stored = [];
    $features = [];
    foreach (site_feature_list() as $key => $spec) {
        if (isset($spec['column'])) $features[$key] = isset($row[$spec['column']]) ? (bool) $row[$spec['column']] : $spec['default'];
        elseif (!empty($spec['gallery'])) $features[$key] = (bool) ($row['gallery'] ?? false);
        else $features[$key] = is_bool($stored[$key] ?? null) ? $stored[$key] : $spec['default'];
    }
    return $features;
}

function site_feature(string $key): bool {
    $features = site_features();
    if (!array_key_exists($key, $features)) throw new LogicException('Unknown site feature');
    return $features[$key];
}

/** For 系统设置: [{key, enabled, default}] in display order. */
function site_features_public(): array {
    $features = site_features(); $out = [];
    foreach (site_feature_list() as $key => $spec) $out[] = ['key' => $key, 'enabled' => $features[$key], 'default' => $spec['default']];
    return $out;
}

/** Sets switches (key => bool) in one go; returns the keys whose value changed. */
function site_features_save(array $changes): array {
    $list = site_feature_list();
    foreach ($changes as $key => $value) {
        if (!is_string($key) || !isset($list[$key])) throw new InvalidArgumentException('不支持的站点功能。');
        if (!is_bool($value)) throw new InvalidArgumentException('开关格式不正确。');
    }
    $before = site_features(); $pdo = site_features_db();
    $pdo->beginTransaction();
    try {
        $pdo->exec('INSERT IGNORE INTO qsl_platform_settings (id) VALUES (1)');
        $stored = json_decode((string) $pdo->query('SELECT site_features FROM qsl_platform_settings WHERE id=1 FOR UPDATE')->fetchColumn(), true);
        if (!is_array($stored)) $stored = [];
        $json = false;
        foreach ($changes as $key => $value) {
            $spec = $list[$key];
            if (isset($spec['column'])) $pdo->prepare('UPDATE qsl_platform_settings SET `' . $spec['column'] . '`=? WHERE id=1')->execute([(int) $value]);
            elseif (!empty($spec['gallery'])) $pdo->prepare('INSERT INTO qsl_gallery_settings (id,public_enabled) VALUES (1,?) ON DUPLICATE KEY UPDATE public_enabled=VALUES(public_enabled)')->execute([(int) $value]);
            else {
                // only a value away from the default is kept, so a later change of default reaches untouched sites
                if ($value === $spec['default']) unset($stored[$key]); else $stored[$key] = $value;
                $json = true;
            }
        }
        if ($json) $pdo->prepare('UPDATE qsl_platform_settings SET site_features=? WHERE id=1')->execute([$stored ? json_encode($stored) : null]);
        $pdo->commit();
    } catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
    $after = site_features();
    return array_values(array_filter(array_keys($changes), static fn(string $key): bool => $before[$key] !== $after[$key]));
}

/** Puts one feature (or all, key null) back to its default; returns the keys whose value changed. */
function site_features_reset(?string $key = null): array {
    $list = site_feature_list();
    if ($key !== null && !isset($list[$key])) throw new InvalidArgumentException('不支持的站点功能。');
    $changes = [];
    foreach ($key === null ? $list : [$key => $list[$key]] as $name => $spec) $changes[$name] = $spec['default'];
    return site_features_save($changes);
}
