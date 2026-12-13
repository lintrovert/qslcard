<?php
declare(strict_types=1);
// Widgets other sites may show in a frame (a QRZ.com biography or any other site): the QSL request box
// (/widgets/qcr/CALL), the Public Log box (/widgets/log/CALL) and the radio status (/widgets/on_air/CALL, like
// Wavelog's on-air widget). Each has its own switch and remembers how its embed code was set up (theme, size); the
// radio status also what it shows. Stored per account in qsl_widget_settings: one row per widget, options as JSON.
// The radio status reads Wavelog's CAT table (radios reported by WaveLogGate, FLRig, …) through the log bridge:
// only the radios of the Wavelog users that own this account's authorised stations.
require_once __DIR__ . '/oqrs.php';
require_once __DIR__ . '/adif.php';
require_once __DIR__ . '/local-cache.php';
require_once __DIR__ . '/site-features.php';

const WIDGET_NAMES = ['qcr', 'log', 'radio'];
const WIDGET_SIZES = ['s', 'm', 'l', 'custom'];
const WIDGET_RADIO_DEFAULTS = ['timeout_min' => 30, 'show_name' => true, 'only_latest' => true, 'last_seen' => true, 'show_power' => false];
const WIDGET_RADIO_CACHE_SECONDS = 20;

/** How each widget's embed code starts out: dark, medium, full width (0 = 100%), the height that fits. */
function widget_embed_defaults(string $widget): array
{
    return match ($widget) {
        'qcr' => ['theme' => 'dark', 'size' => 'm', 'width' => 0, 'height' => 240],
        'log' => ['theme' => 'dark', 'size' => 'm', 'width' => 0, 'height' => 610, 'qso_count' => 10],
        'radio' => ['theme' => 'dark', 'size' => 'm', 'width' => 0, 'height' => 165, 'text' => 'm'],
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
    if ($widget === 'radio') $embed['text'] = in_array($input['text'] ?? null, ['s', 'm', 'l'], true) ? $input['text'] : $fail('文字大小不正确。', 'text');
    return $embed;
}

/** What the radio status shows, checked like widget_embed(). */
function widget_radio_options(mixed $input, bool $strict): array
{
    $input = is_array($input) ? $input : [];
    $options = [];
    $timeout = $input['timeout_min'] ?? null;
    if (is_int($timeout) && $timeout >= 5 && $timeout <= 1440) $options['timeout_min'] = $timeout;
    elseif ($strict) throw new InvalidArgumentException('在线判定时间须为 5–1440 分钟。');
    else $options['timeout_min'] = WIDGET_RADIO_DEFAULTS['timeout_min'];
    foreach (['show_name', 'only_latest', 'last_seen', 'show_power'] as $key) {
        if (is_bool($input[$key] ?? null)) $options[$key] = $input[$key];
        elseif ($strict) throw new InvalidArgumentException('控件设置格式不正确。');
        else $options[$key] = WIDGET_RADIO_DEFAULTS[$key];
    }
    return $options;
}

/** All three widgets: switch, embed settings and (radio) what it shows. Unsaved: request box on, radio off, the
 *  Public Log box as the Public Log page's own switch (so nothing changed for accounts that had it open). */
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
        $entry = ['enabled' => $row ? (int) $row['enabled'] === 1 : widget_default_enabled($pdo, $name), 'embed' => widget_embed($name, $stored['embed'] ?? null, false)];
        if ($name === 'radio') $entry['options'] = widget_radio_options($stored['options'] ?? null, false);
        $settings[$name] = $entry;
    }
    return $settings;
}

function widget_default_enabled(PDO $pdo, string $name): bool
{
    if ($name === 'qcr') return true;
    if ($name === 'radio') return false;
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

/** The settings form as sent by Settings → 控件 (all three widgets), checked. */
function validate_widget_settings(array $input): array
{
    $settings = [];
    foreach (WIDGET_NAMES as $name) {
        $entry = $input[$name] ?? null;
        if (!is_array($entry) || !is_bool($entry['enabled'] ?? null)) throw new InvalidArgumentException('控件设置格式不正确。');
        $settings[$name] = ['enabled' => $entry['enabled'], 'embed' => widget_embed($name, $entry['embed'] ?? null, true)];
        if ($name === 'radio') $settings[$name]['options'] = widget_radio_options($entry['options'] ?? null, true);
    }
    return $settings;
}

/** Saves all three rows (so later defaults never change what was saved); returns what changed ("radio.enabled", …). */
function widget_save(PDO $pdo, array $settings): array
{
    $current = widget_settings($pdo);
    $changed = [];
    foreach (WIDGET_NAMES as $name) foreach (['enabled', 'options', 'embed'] as $part) {
        if (array_key_exists($part, $settings[$name]) && $settings[$name][$part] !== ($current[$name][$part] ?? null)) $changed[] = $name . '.' . $part;
    }
    $saved = (int) $pdo->query('SELECT COUNT(*) FROM qsl_widget_settings')->fetchColumn();
    if (!$changed && $saved === count(WIDGET_NAMES)) return [];
    $write = $pdo->prepare('INSERT INTO qsl_widget_settings (widget,enabled,options) VALUES (?,?,?) ON DUPLICATE KEY UPDATE enabled=VALUES(enabled),options=VALUES(options)');
    foreach (WIDGET_NAMES as $name) {
        $options = ['embed' => $settings[$name]['embed']] + (isset($settings[$name]['options']) ? ['options' => $settings[$name]['options']] : []);
        $write->execute([$name, $settings[$name]['enabled'] ? 1 : 0, json_encode($options, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
    }
    return $changed;
}

/** The account's station call sign: a member's own, or this site's Wavelog call sign. */
function widget_station(): string
{
    return strtoupper(trim((string) (($GLOBALS['platform_tenant']['callsign'] ?? '') ?: ($GLOBALS['platform_root_config']['wavelog']['callsign'] ?? $GLOBALS['config']['wavelog']['callsign'] ?? ''))));
}

// ---- Radio status ----

/** One CAT row in the widget's shape; Wavelog writes the time as UTC text (its own widget reads it the same way). */
function widget_radio_row(array $row): array
{
    $number = static fn($value) => is_numeric($value) && $value > 0 ? $value + 0 : null;
    $text = static fn($value, int $max) => mb_substr(trim((string) ($value ?? '')), 0, $max);
    $seen = is_numeric($row['seen'] ?? null) ? (int) $row['seen'] : (strtotime(((string) ($row['seen'] ?? '')) . ' UTC') ?: 0);
    $frequency = $number($row['frequency'] ?? null);
    $rx = $number($row['frequency_rx'] ?? null);
    return ['radio' => $text($row['radio'] ?? '', 64), 'frequency' => $frequency !== null ? (int) $frequency : null, 'frequency_rx' => $rx !== null ? (int) $rx : null,
        'mode' => strtoupper($text($row['mode'] ?? '', 20)), 'mode_rx' => strtoupper($text($row['mode_rx'] ?? '', 20)),
        'power' => ($power = $number($row['power'] ?? null)) !== null ? round((float) $power, 1) : null,
        'prop_mode' => strtoupper($text($row['prop_mode'] ?? '', 20)), 'sat_name' => $text($row['sat_name'] ?? '', 40), 'seen' => max(0, $seen)];
}

/** Radios of the Wavelog users owning these stations, newest first (Wavelog's `cat` table). */
function widget_wavelog_radios(PDO $wavelog, array $stationIds): array
{
    $ids = array_values(array_filter(array_map('intval', $stationIds), static fn($id) => $id > 0));
    if (!$ids) return [];
    $s = $wavelog->prepare("SELECT radio,frequency,frequency_rx,mode,mode_rx,power,prop_mode,sat_name,DATE_FORMAT(`timestamp`,'%Y-%m-%d %H:%i:%s') AS seen FROM cat
        WHERE `timestamp` IS NOT NULL AND user_id IN (SELECT user_id FROM station_profile WHERE station_id IN (" . implode(',', array_fill(0, count($ids), '?')) . '))
        ORDER BY `timestamp` DESC LIMIT 20');
    $s->execute($ids);
    return array_map('widget_radio_row', $s->fetchAll(PDO::FETCH_ASSOC));
}

/** One entry per radio name (the newest wins), newest first. */
function widget_merge_radios(array ...$lists): array
{
    $by = [];
    foreach ($lists as $list) foreach ($list as $radio) {
        $key = mb_strtolower($radio['radio']);
        if (!isset($by[$key]) || $radio['seen'] > $by[$key]['seen']) $by[$key] = $radio;
    }
    $rows = array_values($by);
    usort($rows, static fn($a, $b) => $b['seen'] <=> $a['seen']);
    return $rows;
}

/**
 * This account's radios, newest first, kept for 20 s so framed pages do not query Wavelog on every view.
 * Throws RuntimeException with a message for the owner when Wavelog cannot be read.
 */
function widget_radios(array $bridge, ?callable $connect = null): array
{
    $ids = array_values(array_filter(array_map('intval', $bridge['station_ids'] ?? []), static fn($id) => $id > 0));
    $wavelog = [];
    if (!empty($bridge['enabled']) && $ids) {
        $key = json_encode([$bridge['database'] ?? $bridge['database_config'] ?? null, $ids, $GLOBALS['platform_tenant']['id'] ?? null], JSON_THROW_ON_ERROR);
        $cached = $connect === null ? qsl_cache_read('widget-radio', $key) : null;
        if ($cached !== null) {
            if (isset($cached['data']['error'])) throw new RuntimeException((string) $cached['data']['error']);
            $wavelog = $cached['data']['radios'] ?? [];
        } else {
            try { $wavelog = widget_wavelog_radios($connect ? $connect() : oqrs_db($bridge), $ids); }
            catch (PDOException $error) {
                $driver = (int) ($error->errorInfo[1] ?? 0);
                $message = $error->getCode() === '42S02' || in_array($driver, [1142, 1143, 1146], true)
                    ? '无法读取 Wavelog 的电台表（cat）：数据库账号没有读取权限，或这个 Wavelog 没有电台表。'
                    : '读取 Wavelog 电台状态失败，请检查 Wavelog 数据库连接。';
                error_log('Radio status read failed: ' . get_class($error) . ' ' . $error->getCode());
                if ($connect === null) qsl_cache_write('widget-radio', $key, ['error' => $message], WIDGET_RADIO_CACHE_SECONDS);
                throw new RuntimeException($message);
            }
            if ($connect === null) qsl_cache_write('widget-radio', $key, ['radios' => $wavelog], WIDGET_RADIO_CACHE_SECONDS);
        }
    }
    return widget_merge_radios($wavelog);
}

/** On air = a radio reported within the timeout; with "only the latest", just the newest one. */
function widget_radio_state(array $radios, array $options, int $now): array
{
    $limit = $options['timeout_min'] * 60;
    $fresh = array_values(array_filter($radios, static fn($r) => $r['seen'] > 0 && $now - $r['seen'] <= $limit));
    if ($options['only_latest']) $fresh = array_slice($fresh, 0, 1);
    $last = $radios ? max(array_column($radios, 'seen')) : 0;
    return ['on_air' => $fresh !== [], 'radios' => $fresh, 'updated' => $fresh ? $fresh[0]['seen'] : null, 'last_seen' => $last > 0 ? $last : null];
}

/** 14074000 → "14.074", 7074500 → "7.0745", 145800000 → "145.800" (MHz, at least three decimals). */
function widget_mhz(int $hz): string
{
    $text = rtrim(number_format($hz / 1e6, 6, '.', ''), '0');
    [$whole, $fraction] = explode('.', $text) + [1 => ''];
    return $whole . '.' . str_pad($fraction, 3, '0');
}

/** "3 min ago" / "3 分钟前" for a number of seconds. */
function widget_ago(int $seconds): array
{
    $seconds = max(0, $seconds);
    if ($seconds < 60) return ['just now', '刚刚'];
    if ($seconds < 3600) { $n = intdiv($seconds, 60); return [$n . ' min ago', $n . ' 分钟前']; }
    if ($seconds < 86400) { $n = intdiv($seconds, 3600); return [$n . ' h ago', $n . ' 小时前']; }
    $n = intdiv($seconds, 86400);
    return [$n . ($n === 1 ? ' day ago' : ' days ago'), $n . ' 天前'];
}

/** A radio line's parts: frequency text ("14.074 MHz" or "TX … / RX … MHz"), mode text, band, satellite. */
function widget_radio_parts(array $radio): array
{
    $tx = $radio['frequency']; $rx = $radio['frequency_rx'];
    $frequency = $tx === null ? '' : ($rx !== null && $rx !== $tx ? 'TX ' . widget_mhz($tx) . ' / RX ' . widget_mhz($rx) . ' MHz' : widget_mhz($tx) . ' MHz');
    $mode = $radio['mode_rx'] !== '' && $radio['mode_rx'] !== $radio['mode'] && $radio['mode'] !== '' ? $radio['mode'] . ' / ' . $radio['mode_rx'] : ($radio['mode'] ?: $radio['mode_rx']);
    $band = $tx !== null ? adif_band_for_mhz($tx / 1e6) : '';
    $satellite = $radio['prop_mode'] === 'SAT' || $radio['sat_name'] !== '' ? trim('SAT ' . $radio['sat_name']) : '';
    return ['frequency' => $frequency, 'mode' => $mode, 'band' => $satellite !== '' ? '' : $band, 'satellite' => $satellite];
}
