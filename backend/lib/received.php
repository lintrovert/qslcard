<?php
declare(strict_types=1);

function incoming_details(array $data): array
{
    $grid = $data['incoming_grid'] ?? '';
    if (!is_string($grid)) { throw new InvalidArgumentException('网格坐标格式不正确。'); }
    $grid = strtoupper(trim($grid));
    if ($grid !== '' && !preg_match('/^[A-R]{2}[0-9]{2}(?:[A-X]{2}(?:[0-9]{2})?)?$/D', $grid)) {
        throw new InvalidArgumentException('网格坐标须为有效的 4、6 或 8 位 Maidenhead 定位码。');
    }
    $value = $data['incoming_received_at'] ?? '';
    if (!is_string($value) && $value !== null) { throw new InvalidArgumentException('收卡时间格式不正确。'); }
    $value = str_replace('T', ' ', trim((string) $value));
    $time = null;
    if ($value !== '') {
        $format = strlen($value) === 10 ? 'Y-m-d' : (strlen($value) === 16 ? 'Y-m-d H:i' : 'Y-m-d H:i:s');
        $date = DateTimeImmutable::createFromFormat('!' . $format, $value);
        if (!$date || $date->format($format) !== $value || (int) $date->format('Y') < 1000) { throw new InvalidArgumentException('请填写有效收卡日期。'); }
        $time = $date->format('Y-m-d H:i:s');
    }
    return ['incoming_received_at' => $time, 'incoming_grid' => $grid];
}

function save_incoming_details(PDO $pdo, int $cardId, array $data): void
{
    $stmt = $pdo->prepare('SELECT incoming_received_at, incoming_grid FROM qsl_incoming_details WHERE card_id=?');
    $stmt->execute([$cardId]);
    $previous = $stmt->fetch() ?: [];
    $details = incoming_details(array_replace($previous, array_intersect_key($data, array_flip(['incoming_received_at', 'incoming_grid']))));
    $stmt = $pdo->prepare('INSERT INTO qsl_incoming_details (card_id, incoming_received_at, incoming_grid) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE incoming_received_at=VALUES(incoming_received_at), incoming_grid=VALUES(incoming_grid)');
    $stmt->execute([$cardId, $details['incoming_received_at'], $details['incoming_grid']]);
}

function qsl_image_bytes($image, int $maxSide): string
{
    $width = imagesx($image); $height = imagesy($image);
    $ratio = min(1, $maxSide / max($width, $height));
    $target = imagecreatetruecolor(max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio)));
    imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
    imagecopyresampled($target, $image, 0, 0, 0, 0, imagesx($target), imagesy($target), $width, $height);
    ob_start();
    imagejpeg($target, null, 88);
    $bytes = ob_get_clean();
    imagedestroy($target);
    return $bytes;
}

function normalize_qsl_image(string $path): array
{
    if (!extension_loaded('gd')) { throw new RuntimeException('上传图片需要启用 PHP GD 扩展。'); }
    $info = @getimagesize($path);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $info[0] * $info[1] > 16000000 || max($info[0], $info[1]) > 10000) {
        throw new InvalidArgumentException('仅支持 JPEG、PNG、WebP 图片，最多 1600 万像素。');
    }
    $image = @imagecreatefromstring(file_get_contents($path));
    if (!$image) { throw new InvalidArgumentException('图片损坏，无法读取。'); }
    try {
        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($path);
            $orientation = (int) ($exif['Orientation'] ?? 1);
            if (in_array($orientation, [2, 4, 5, 7], true)) { imageflip($image, IMG_FLIP_HORIZONTAL); }
            $angle = [3 => 180, 4 => 180, 5 => 90, 6 => -90, 7 => -90, 8 => 90][$orientation] ?? 0;
            if ($angle) { $rotated = imagerotate($image, $angle, 0); imagedestroy($image); $image = $rotated; }
        }
        $full = qsl_image_bytes($image, 2400);
        $size = getimagesizefromstring($full);
        return ['data' => $full, 'thumb' => qsl_image_bytes($image, 400), 'width' => $size[0], 'height' => $size[1]];
    } finally { imagedestroy($image); }
}
