<?php
declare(strict_types=1);
// Widgets other sites may show in a frame (a QRZ.com biography or any other site): the QSL request box
// (/widgets/qcr/CALL) and the Public Log box (/widgets/log/CALL). Each has its own switch and remembers how its embed code
// was set up (theme, size). Stored per account in qsl_widget_settings: one row per widget, options as JSON.
require_once __DIR__ . '/oqrs.php';
require_once __DIR__ . '/site-features.php';

const WIDGET_NAMES = ['qcr', 'log'];
const WIDGET_SIZES = ['s', 'm', 'l', 'custom'];

/** How each widget's embed code starts out: dark, medium, full width (0 = 100%), the height that fits. */
function widget_embed_defaults(string $widget): array
{
    return match ($widget) {
        'qcr' => ['theme' => 'dark', 'size' => 'm', 'width' => 0, 'height' => 240],
        'log' => ['theme' => 'dark', 'size' => 'm', 'width' => 0, 'height' => 610, 'qso_count' => 10],
    };
}

/** One widget's embed settings, checked; $strict throws on a bad value, otherwise the default is used. */
function widget_embed(string $widget, mixed $input, bool $strict): array
{
    $defaults = widget_embed_defaults($widget);
    $input = is_array($input) ? $input : [];
    $fail = static function (string $message, string $key) use ($strict, $defaults) {
        if ($strict) throw new InvalidArgumentException($message);
        return $defaults[$key];
    };
    $embed = [];
    $embed['theme'] = in_array($input['theme'] ?? null, ['dark', 'light'], true) ? $input['theme'] : $fail('控件外观只能是深色或浅色。', 'theme');
    $embed['size'] = in_array($input['size'] ?? null, WIDGET_SIZES, true) ? $input['size'] : $fail('控件大小不正确。', 'size');
    $width = $input['width'] ?? null;
    $embed['width'] = is_int($width) && ($width === 0 || ($width >= 200 && $width <= 1600)) ? $width : $fail('宽度须为 200–1600 像素，或选“自适应”。', 'width');
    $height = $input['height'] ?? null;
    $embed['height'] = is_int($height) && $height >= 60 && $height <= 2000 ? $height : $fail('高度须为 60–2000 像素。', 'height');
    if ($widget === 'log') {
        $count = $input['qso_count'] ?? null;
        $embed['qso_count'] = is_int($count) && $count >= 5 && $count <= 50 ? $count : $fail('控件每页 QSO 数须为 5–50。', 'qso_count');
    }
    return $embed;
}

/** Both widgets: switch and embed settings. Unsaved: request box on, the Public Log box as the Public Log page's own
 *  switch (so nothing changed for accounts that had it open). */
function widget_settings(PDO $pdo): array
{
    $rows = [];
    try { foreach ($pdo->query('SELECT widget,enabled,options FROM qsl_widget_settings') as $row) $rows[$row['widget']] = $row; }
    catch (PDOException $error) { if ($error->getCode() !== '42S02') throw $error; }
    $settings = [];
    foreach (WIDGET_NAMES as $name) {
        $row = $rows[$name] ?? null;
        $stored = $row ? json_decode((string) $row['options'], true) : [];
        $stored = is_array($stored) ? $stored : [];
        $settings[$name] = ['enabled' => $row ? (int) $row['enabled'] === 1 : widget_default_enabled($pdo, $name), 'embed' => widget_embed($name, $stored['embed'] ?? null, false)];
    }
    return $settings;
}

function widget_default_enabled(PDO $pdo, string $name): bool
{
    if ($name === 'qcr') return true;
    try { return (int) $pdo->query('SELECT enabled FROM qsl_public_log_settings WHERE id=1')->fetchColumn() === 1; }
    catch (PDOException $error) { if (in_array($error->getCode(), ['42S02', '42S22'], true)) return false; throw $error; }
}

/** Whether the whole site lets this widget show (站点功能: 外站控件, and 访客来卡申请 for the request box). */
function widget_site_open(string $name): bool
{
    $features = site_features();
    return $features['widgets'] && ($name !== 'qcr' || $features['requests']);
}

function widget_enabled(PDO $pdo, string $name): bool
{
    return widget_settings($pdo)[$name]['enabled'];
}

/** The settings form as sent by Settings → 控件 (both widgets), checked. */
function validate_widget_settings(array $input): array
{
    $settings = [];
    foreach (WIDGET_NAMES as $name) {
        $entry = $input[$name] ?? null;
        if (!is_array($entry) || !is_bool($entry['enabled'] ?? null)) throw new InvalidArgumentException('控件设置格式不正确。');
        $settings[$name] = ['enabled' => $entry['enabled'], 'embed' => widget_embed($name, $entry['embed'] ?? null, true)];
    }
    return $settings;
}

/** Saves both rows (so later defaults never change what was saved); returns what changed ("log.enabled", …). */
function widget_save(PDO $pdo, array $settings): array
{
    $current = widget_settings($pdo);
    $changed = [];
    foreach (WIDGET_NAMES as $name) foreach (['enabled', 'embed'] as $part) {
        if ($settings[$name][$part] !== $current[$name][$part]) $changed[] = $name . '.' . $part;
    }
    $saved = (int) $pdo->query('SELECT COUNT(*) FROM qsl_widget_settings')->fetchColumn();
    if (!$changed && $saved >= count(WIDGET_NAMES)) return [];
    $write = $pdo->prepare('INSERT INTO qsl_widget_settings (widget,enabled,options) VALUES (?,?,?) ON DUPLICATE KEY UPDATE enabled=VALUES(enabled),options=VALUES(options)');
    foreach (WIDGET_NAMES as $name) {
        $write->execute([$name, $settings[$name]['enabled'] ? 1 : 0, json_encode(['embed' => $settings[$name]['embed']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
    }
    return $changed;
}

/** The account's call sign: a member's own, or the default station's. */
function widget_station(PDO $pdo): string
{
    return strtoupper(trim((string) (($GLOBALS['platform_tenant']['callsign'] ?? '') ?: station_callsign($pdo))));
}
