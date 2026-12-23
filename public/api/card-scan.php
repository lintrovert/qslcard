<?php
declare(strict_types=1);
// 拍照录卡 (收到的 QSL → 拍照录卡; settings in 用户设置 → 第三方接口). GET: whether it is set up and ready here, and the settings (keys are
// never returned). PUT: the settings. POST with photos (images[], front and back): has them read and looks up the QSOs —
// nothing is stored. POST {action:'match', call, qsos}: looks up again after the owner corrected what was read.
// POST {action:'test', …settings as typed}: whether the key works.
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/card-scan.php';
require __DIR__ . '/../../backend/lib/agreement.php';
handle_cors(); header('Cache-Control: no-store'); require_admin();
try {
    if (!card_scan_allowed()) json_response(['error' => '当前账号无通联日志或收卡图片权限，无法使用拍照录卡。'], 403);
    $pdo = db(); $method = $_SERVER['REQUEST_METHOD'];
    $answer = static fn(): array => ['ready' => card_scan_ready($pdo), 'configured' => card_scan_instructions() !== '', 'site_enabled' => site_feature('card_scan'), 'settings' => card_scan_settings_public($pdo)];
    if ($method === 'GET') json_response(['data' => $answer()]);
    if ($method === 'PUT') { $input = read_json(); if (($input['enabled'] ?? null) === true) agreement_require_third_party($pdo); card_scan_settings_save($pdo, $input); json_response(['data' => $answer()]); }
    if ($method !== 'POST') json_response(['error' => '不支持的请求方法。'], 405);

    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/form-data') !== 0) {
        $input = read_json(); $action = $input['action'] ?? '';
        if ($action === 'test') {
            agreement_require_third_party($pdo); $started = microtime(true);
            card_scan_test(card_scan_settings_input(['enabled' => false] + (($input['key'] ?? '') === '' ? array_diff_key($input, ['key' => 1]) : $input), card_scan_settings($pdo)));
            json_response(['data' => ['ok' => true, 'ms' => (int) round((microtime(true) - $started) * 1000)]]);
        }
        if ($action !== 'match') throw new InvalidArgumentException('不支持的操作。');
        if (!card_scan_ready($pdo)) throw new InvalidArgumentException(card_scan_instructions() === '' ? CARD_SCAN_NO_INSTRUCTIONS : '拍照录卡尚未开启，请先在用户设置 → 第三方接口中填写 API 密钥并开启。');
        $call = card_scan_call($input['call'] ?? null);
        if ($call === '') throw new InvalidArgumentException('请填写正确的呼号。');
        $qsos = [];
        foreach (is_array($input['qsos'] ?? null) ? array_slice(array_values($input['qsos']), 0, CARD_SCAN_QSOS) : [] as $q) if (is_array($q)) $qsos[] = card_scan_qso($q);
        json_response(['data' => ['matches' => card_scan_match($pdo, $call, $qsos)]]);
    }

    if (!card_scan_ready($pdo)) throw new InvalidArgumentException(card_scan_instructions() === '' ? CARD_SCAN_NO_INSTRUCTIONS : '拍照录卡尚未开启，请先在用户设置 → 第三方接口中填写 API 密钥并开启。');
    agreement_require_third_party($pdo);
    $files = $_FILES['images'] ?? null; $jpegs = [];
    if (!$files || !is_array($files['error'] ?? null) || !$files['error']) throw new InvalidArgumentException('请选择卡片照片。');
    if (count($files['error']) > CARD_SCAN_IMAGES) throw new InvalidArgumentException('一次最多识别 2 张照片（正面和背面）。');
    foreach ($files['error'] as $i => $error) {
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($files['tmp_name'][$i])) throw new InvalidArgumentException('图片上传失败，请检查服务器上传大小限制（upload_max_filesize / post_max_size）。');
        if ($files['size'][$i] > 8 * 1024 * 1024) throw new InvalidArgumentException('单张图片不能超过 8MB。');
        $jpegs[] = normalize_qsl_image($files['tmp_name'][$i])['data'];   // upright, re-encoded: no camera data (place, device) is sent
    }
    $lock = card_scan_lock();
    if (!$lock) json_response(['error' => '正在识别另一张卡片，请稍后重试。'], 429);
    @set_time_limit(150);
    json_response(['data' => card_scan_run($pdo, $jpegs)]);
} catch (CardScanException $error) { json_response(['error' => $error->getMessage()], $error->getCode() === 422 || $error->getCode() === 429 ? $error->getCode() : 502); }
catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (Throwable $error) { error_log('Card scan failed: ' . get_class($error)); json_response(['error' => '拍照录卡暂时不可用，请稍后重试。'], 503); }
