<?php
declare(strict_types=1);
// Radio status for other sites (a QRZ.com biography or any other site) in an iframe: /widgets/on_air/BA1TEST
// [?theme=light][&size=s|m|l]. Like Wavelog's on-air widget: ON AIR while a radio reported within the owner's time
// limit (设置 → 控件), with its frequency, mode and band; otherwise OFF AIR and, if the owner allows, when a radio was
// last seen. Rendered here with no script (QRZ's biography sandbox runs none); reloads itself every minute where the
// frame may. Closed unless the owner switched it on; shows nothing but the radios' state.
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/widgets.php';
qsl_widget_frame_headers();
header('Content-Type: text/html; charset=utf-8');
header('Referrer-Policy: no-referrer');

$e = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$light = ($_GET['theme'] ?? '') === 'light';
$size = in_array($_GET['size'] ?? '', ['s', 'l'], true) ? $_GET['size'] : 'm';
$station = widget_station();
$open = false; $state = null; $options = WIDGET_RADIO_DEFAULTS; $unavailable = false; $now = time();
try {
    $permitted = empty($GLOBALS['platform_tenant']) || platform_permissions($GLOBALS['platform_tenant'])['wavelog'];
    $matches = !isset($_GET['station']) || (is_string($_GET['station']) && strtoupper(trim($_GET['station'])) === $station);
    if ($permitted && $matches) {
        $settings = widget_settings(db())['radio'];
        $open = $settings['enabled'] && widget_site_open('radio');
        $options = $settings['options'];
    }
    if ($open) {
        try { $state = widget_radio_state(widget_radios(oqrs_config()), $options, $now); }
        catch (RuntimeException $error) { $unavailable = true; }
    }
} catch (Throwable $error) {
    error_log('Radio widget failed: ' . get_class($error));
    $open = false;
}
header('Cache-Control: ' . ($open && !$unavailable ? 'public, max-age=30' : 'no-store'));
if (!$open) http_response_code(404);
elseif ($unavailable) http_response_code(503);
$onAir = $state !== null && $state['on_air'];
$utc = static fn(int $time) => gmdate('Y-m-d H:i', $time) . ' UTC';
?><!doctype html>
<html lang="en" data-theme="<?= $light ? 'light' : 'dark' ?>" class="size-<?= $size ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer">
<?php if ($open): ?>
<meta http-equiv="refresh" content="60">
<?php endif; ?>
<title><?= $e($station !== '' ? $station . ' ' : '') ?>Radio status</title>
<style>
  /* dark = this site's dark theme; light = its light theme (same colours as the QSL request box) */
  :root { --bg: #14161b; --fg: #9a9ea8; --title: #e9ebef; --line: #32353c; --soft: #1d2027; --on: #4ade80; --on-soft: rgba(74, 222, 128, .14); --on-ring: rgba(74, 222, 128, .5); --off: #9a9ea8; --off-soft: rgba(154, 158, 168, .14); }
  :root[data-theme="light"] { --bg: #ffffff; --fg: #5d6573; --title: #1a1f2b; --line: #dfe2e8; --soft: #f3f5f8; --on: #15803d; --on-soft: rgba(21, 128, 61, .1); --on-ring: rgba(21, 128, 61, .45); --off: #5d6573; --off-soft: rgba(93, 101, 115, .12); }
  * { box-sizing: border-box; }
  html { font-size: 15px; }
  html.size-s { font-size: 13px; }
  html.size-l { font-size: 18px; }
  html, body { margin: 0; background: var(--bg); color: var(--fg); }
  body { padding: 1rem 1.2rem; overflow: hidden; font: 1rem/1.45 system-ui, -apple-system, "Segoe UI", "PingFang SC", "Microsoft YaHei", sans-serif; }
  header { display: flex; align-items: center; gap: .8rem; }
  .logo { width: 2.8rem; height: 2.8rem; flex: none; border-radius: .7rem; }
  h1 { margin: 0; font-size: 1.35rem; line-height: 1.2; color: var(--title); font-weight: 650; letter-spacing: .02em; }
  .status { display: inline-flex; align-items: center; gap: .45rem; margin: .3rem 0 0; padding: .1rem .65rem .1rem .5rem; border-radius: 999px; font-size: .8rem; font-weight: 650; letter-spacing: .04em; }
  .status.on { color: var(--on); background: var(--on-soft); }
  .status.off { color: var(--off); background: var(--off-soft); }
  .dot { width: .6rem; height: .6rem; border-radius: 50%; background: currentColor; flex: none; }
  .on .dot { animation: pulse 1.8s ease-out infinite; }
  @keyframes pulse { 0% { box-shadow: 0 0 0 0 var(--on-ring); } 70% { box-shadow: 0 0 0 .45rem transparent; } 100% { box-shadow: 0 0 0 0 transparent; } }
  @media (prefers-reduced-motion: reduce) { .on .dot { animation: none; } }
  ul { list-style: none; margin: .8rem 0 0; padding: 0; display: grid; gap: .35rem; }
  li { display: flex; flex-wrap: wrap; align-items: baseline; gap: .2rem .6rem; padding: .4rem .7rem; border: 1px solid var(--line); border-radius: .6rem; background: var(--soft); }
  .freq { color: var(--title); font-weight: 650; font-size: 1.15rem; font-variant-numeric: tabular-nums; }
  .tag { font-size: .8rem; padding: 0 .45rem; border: 1px solid var(--line); border-radius: .35rem; color: var(--title); }
  .power { font-size: .85rem; font-variant-numeric: tabular-nums; }
  /* the name takes what is left of the line and shortens (never wraps, so the suggested frame height holds) */
  .name { flex: 1 1 0; min-width: 0; text-align: right; font-size: .85rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .foot { margin: .7rem 0 0; font-size: .8rem; }
  p { margin: 0; }
</style>
</head>
<body id="radioWidget" data-state="<?= !$open ? 'closed' : ($unavailable ? 'unavailable' : ($onAir ? 'on' : 'off')) ?>">
<?php if (!$open): ?>
  <header><img class="logo" src="/assets/qsl-logo.svg" alt=""><div><h1>Radio status / 电台状态</h1><p id="radioClosed">This widget is switched off. / 控件已关闭。</p></div></header>
<?php else: ?>
  <header>
    <img class="logo" src="/assets/qsl-logo.svg" alt="">
    <div>
      <h1 id="radioStation"><?= $e($station !== '' ? $station : 'Radio status / 电台状态') ?></h1>
      <p id="radioStatus" class="status <?= $onAir ? 'on' : 'off' ?>"><span class="dot" aria-hidden="true"></span><?= $onAir ? 'ON AIR · 在线' : 'OFF AIR · 离线' ?></p>
    </div>
  </header>
<?php if ($unavailable): ?>
  <p class="foot" id="radioUpdated">Radio status unavailable right now. / 电台状态暂不可用。</p>
<?php elseif ($onAir): ?>
  <ul id="radioList" aria-label="Radios / 电台">
<?php foreach ($state['radios'] as $radio): $parts = widget_radio_parts($radio); ?>
    <li>
      <span class="freq"><?= $e($parts['frequency'] !== '' ? $parts['frequency'] : '—') ?></span>
<?php foreach (array_filter([$parts['mode'], $parts['band'], $parts['satellite']]) as $tag): ?>
      <span class="tag"><?= $e($tag) ?></span>
<?php endforeach; ?>
<?php if ($options['show_power'] && $radio['power'] !== null): ?>
      <span class="power"><?= $e(rtrim(rtrim(number_format($radio['power'], 1, '.', ''), '0'), '.')) ?> W</span>
<?php endif; ?>
<?php if ($options['show_name'] && $radio['radio'] !== ''): ?>
      <span class="name"><?= $e($radio['radio']) ?></span>
<?php endif; ?>
    </li>
<?php endforeach; ?>
  </ul>
<?php [$en, $zh] = widget_ago($now - $state['updated']); ?>
  <p class="foot" id="radioUpdated">Updated <?= $e($en) ?> (<?= $e($utc($state['updated'])) ?>) · <?= $e($zh) ?>更新</p>
<?php elseif ($options['last_seen'] && $state['last_seen'] !== null): [$en, $zh] = widget_ago($now - $state['last_seen']); ?>
  <p class="foot" id="radioUpdated">Last seen <?= $e($en) ?> (<?= $e($utc($state['last_seen'])) ?>) · 上次在线：<?= $e($zh) ?></p>
<?php else: ?>
  <p class="foot" id="radioUpdated">Not on the air right now. / 当前不在线。</p>
<?php endif; endif; ?>
</body>
</html>
