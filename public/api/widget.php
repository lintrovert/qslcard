<?php
declare(strict_types=1);
// Request box for other sites (a QRZ.com biography or any other site) in an iframe: /widgets/qcr/BA1TEST (QSL card request; a short
// widget address, nothing to encode), or /widget?station=BA1TEST; [?theme=light]. The visitor's call sign may be
// left empty: the request page (/request?station=BA1TEST) then asks for it. The visitor picks a QSO card (looked up in
// the log) or an Eyeball card (a physical card exchanged without a QSO): ?type=qso|eyeball. Fits a 240 px frame.
// Rendered here, with no script at all: QRZ shows biographies in a sandbox without scripts, and frames inside it
// inherit that. The visitor's call sign opens this site's request page in a new tab (dark by default) with the
// station and call sign. Other sites may frame it (nginx `location = /widget` and the headers below), like the other
// widgets; the owner can switch it off (设置 → 控件), and so can the system administrator for every site (站点功能). Reads nothing but the station call sign and that switch; stores nothing.
require __DIR__ . '/../../backend/lib/bootstrap.php';
require_once __DIR__ . '/../../backend/lib/worker.php'; qsl_worker_ensure();   // embedded boxes keep the background worker going too
require __DIR__ . '/../../backend/lib/widgets.php';
qsl_widget_frame_headers();
header('Content-Type: text/html; charset=utf-8');
// switched off: a short notice instead of the form; when the switch cannot be read the box stays on, as before
try { $open = widget_site_open('qcr') && widget_enabled(db(), 'qcr'); }
catch (Throwable $error) { error_log('Request widget switch unreadable: ' . get_class($error)); $open = true; }
header('Cache-Control: ' . ($open ? 'public, max-age=60' : 'no-store'));
if (!$open) http_response_code(404);

$valid = static fn($value) => is_string($value) && preg_match('/^[A-Z0-9][A-Z0-9\/]{1,31}$/D', $value);
$asked = strtoupper(trim((string) ($_GET['station'] ?? '')));
// no ?station: this account's call sign (a member's own, or the default station's)
$station = $valid($asked) ? $asked : strtoupper(trim((string) (($GLOBALS['platform_tenant']['callsign'] ?? '') ?: station_callsign(db()))));
if (!$valid($station)) $station = '';
$light = ($_GET['theme'] ?? '') === 'light';
$e = static fn(string $value) => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$who = $station !== '' ? '<strong>' . $e($station) . '</strong>' : 'this station';
$whoZh = $station !== '' ? '<strong>' . $e($station) . '</strong>' : '本台';
?><!doctype html>
<html lang="en" data-theme="<?= $light ? 'light' : 'dark' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer">
<title>QSL Card Request</title>
<style>
  /* dark = this site's dark theme (card, text, input border, primary); light = its light theme */
  :root { --bg: #14161b; --fg: #9a9ea8; --title: #e9ebef; --field: #0f1216; --line: #32353c; --button: #59a0f9; --button-text: #0b0d12; --button-hover: #468de5; }
  :root[data-theme="light"] { --bg: #ffffff; --fg: #5d6573; --title: #1a1f2b; --field: #ffffff; --line: #dfe2e8; --button: #2563eb; --button-text: #ffffff; --button-hover: #1d4fd7; }
  * { box-sizing: border-box; }
  html, body { margin: 0; height: 100%; background: var(--bg); color: var(--fg); font: 16px/1.5 system-ui, -apple-system, "Segoe UI", "PingFang SC", "Microsoft YaHei", sans-serif; }
  body { display: flex; gap: 20px; align-items: flex-start; padding: 20px 24px; overflow: hidden; }
  .logo { width: 68px; height: 68px; flex: none; border-radius: 14px; }
  main { min-width: 0; flex: 1; }
  h1 { margin: 0 0 6px; font-size: 26px; line-height: 1.25; font-weight: 600; color: var(--title); }
  p { margin: 0 0 12px; }
  form { display: grid; gap: 10px; }
  .kinds, .row { display: flex; flex-wrap: wrap; gap: 8px 12px; align-items: center; }
  .kinds label { display: inline-flex; align-items: center; gap: 6px; padding: 4px 12px 4px 8px; border: 1px solid var(--line); border-radius: 999px; cursor: pointer; white-space: nowrap; }
  .kinds label:has(input:checked) { border-color: var(--button); color: var(--title); }
  .kinds input { margin: 0; accent-color: var(--button); width: 16px; height: 16px; }
  .row > label { white-space: nowrap; }
  input[type=text] { flex: 1; min-width: 150px; max-width: 300px; padding: 9px 12px; background: var(--field); color: var(--title); border: 1px solid var(--line); border-radius: 8px; font: inherit; font-size: 17px; text-transform: uppercase; }
  input[type=text]:focus { outline: 2px solid var(--button); outline-offset: 1px; }
  input[type=text]::placeholder { text-transform: none; color: var(--fg); opacity: .7; }
  p strong { color: var(--title); }
  button { padding: 10px 22px; background: var(--button); color: var(--button-text); border: 0; border-radius: 8px; font: inherit; font-weight: 600; cursor: pointer; }
  button:hover { background: var(--button-hover); }
  /* narrower frames: the box's placeholder names the field, so the label goes; smaller logo */
  @media (max-width: 760px) { .row > label { display: none; } .logo { width: 48px; height: 48px; } body { gap: 16px; } }
  @media (max-width: 480px) { html, body { font-size: 14px; } body { padding: 12px; gap: 10px; } .logo { width: 40px; height: 40px; } h1 { font-size: 19px; } p { margin-bottom: 8px; } form { gap: 8px; }
    .kinds label { padding: 2px 10px 2px 6px; } .row > label { display: none; } input[type=text] { min-width: 0; padding: 7px 10px; font-size: 15px; } button { padding: 8px 14px; } }
</style>
</head>
<body>
  <img class="logo" src="/assets/qsl-logo.svg" alt="">
  <main>
    <h1>QSL Card Request</h1>
<?php if (!$open): ?>
    <p id="widgetClosed">This widget is switched off. / 控件已关闭。</p>
<?php else: ?>
    <p>Request a QSL card for your QSO with <span id="widgetStation"><?= $who ?></span>.<br>申请与 <span id="widgetStationZh"><?= $whoZh ?></span> 通联的 QSL 卡片。</p>
    <form id="widgetForm" action="/request" method="get" target="_blank">
<?php if ($station !== ''): ?>
      <input type="hidden" name="station" value="<?= $e($station) ?>">
<?php endif; ?>
      <input type="hidden" name="theme" value="<?= $light ? 'light' : 'dark' ?>">
      <!-- QSO card (default) or EYEBALL: a physical card exchanged without any QSO (direct mail only) -->
      <div class="kinds" role="radiogroup" aria-label="Card type / 卡片类型">
        <label><input type="radio" id="widgetKindQso" name="type" value="qso" checked>QSO card / 通联卡</label>
        <label><input type="radio" id="widgetKindEyeball" name="type" value="eyeball">Eyeball card / Eyeball 卡</label>
      </div>
      <div class="row">
        <label for="widgetCall">Your Callsign / 你的呼号:</label>
        <input type="text" id="widgetCall" name="callsign" maxlength="32" autocomplete="off" spellcheck="false" placeholder="Callsign / 呼号" aria-label="Your Callsign / 你的呼号">
        <button type="submit">Submit / 提交</button>
      </div>
    </form>
<?php endif; ?>
  </main>
</body>
</html>
