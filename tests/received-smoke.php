<?php
declare(strict_types=1);
require __DIR__ . '/../backend/lib/received.php';
function check_received(bool $ok, string $message): void { if (!$ok) { throw new RuntimeException($message); } }
function received_http(string $path, string $method = 'GET', ?array $body = null, bool $upload = false): array {
    $curl = curl_init('http://127.0.0.1:8090/public/api/' . $path);
    $headers = ['X-Admin-Token: ' . (getenv('QSL_TEST_ADMIN_TOKEN') ?: '')];
    if (!$upload) { $headers[] = 'Content-Type: application/json'; }
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers]);
    if ($body !== null) { curl_setopt($curl, CURLOPT_POSTFIELDS, $upload ? $body : json_encode($body)); }
    $raw = curl_exec($curl); $status = curl_getinfo($curl, CURLINFO_HTTP_CODE); curl_close($curl);
    return [$status, json_decode((string) $raw, true)['data'] ?? null, $raw];
}
$ids = [];
$file = tempnam(sys_get_temp_dir(), 'qslimg');
$badFile = tempnam(sys_get_temp_dir(), 'qslbad');
try {
    check_received(extension_loaded('gd'), 'Run with php -d extension=gd');
    check_received(incoming_details(['incoming_received_at' => '2026-10-31'])['incoming_received_at'] === '2026-10-31 00:00:00', 'Date-only input rejected');
    check_received(incoming_details(['incoming_received_at' => '2024-02-29'])['incoming_received_at'] === '2024-02-29 00:00:00', 'Leap date rejected');
    foreach (['2023-02-29', '2026-13-01', '2026-10-00', '0000-01-01', '20261-01-01'] as $badDate) {
        try { incoming_details(['incoming_received_at' => $badDate]); throw new LogicException('Invalid date accepted'); } catch (InvalidArgumentException $expected) { }
    }
    foreach (['OM89', 'om89xp', 'OM89XP00'] as $grid) check_received(incoming_details(['incoming_grid' => $grid])['incoming_grid'] === strtoupper($grid), 'Grid precision rejected');
    foreach ([['incoming_grid' => 'OM89YZ'], ['incoming_grid' => 'SS00'], ['incoming_received_at' => '2026-02-30T12:00']] as $bad) {
        try { incoming_details($bad); throw new LogicException('Invalid details accepted'); } catch (InvalidArgumentException $expected) { }
    }
    $cards = [];
    foreach (['2026-01-01', '2026-02-01T12:00', null] as $time) {
        $input = ['call_sign' => 'TEST' . bin2hex(random_bytes(3)), 'sent_date' => '2026-01-01', 'address' => 'test', 'incoming_card_received' => true, 'incoming_received_at' => $time, 'incoming_grid' => 'OM89'];
        [$status, $card] = received_http('cards.php', 'POST', $input);
        check_received($status === 201, 'Create failed'); $ids[] = $card['id']; $cards[] = $card;
    }
    $gallery = received_http('received.php')[1];
    $testRows = array_values(array_filter($gallery['cards'], static function ($row) use ($ids) { return in_array($row['id'], $ids); }));
    check_received(array_column($testRows, 'id') === [$ids[1], $ids[0], $ids[2]], 'Received time ordering failed');
    check_received($gallery['origin_grid'] === 'OM89XP', 'Origin missing');
    $edit = $cards[2]; unset($edit['received_date'], $edit['status']);
    $updated = received_http('cards.php?id=' . $ids[2], 'PUT', $edit);
    check_received($updated[0] === 200 && $updated[1]['received_date'] === null && $updated[1]['status'] === 'sent', 'Unconfirmed edit changed receipt');
    $receipt = received_http('public.php?token=' . $cards[2]['public_token'], 'POST', [])[1];
    $updated = received_http('cards.php?id=' . $ids[2], 'PUT', $edit);
    check_received($updated[0] === 200 && $updated[1]['received_date'] === $receipt['received_date'] && $updated[1]['status'] === 'received', 'Editor erased QR receipt');
    $card = $cards[0];
    $card['incoming_grid'] = 'bad';
    check_received(received_http('cards.php?id=' . $ids[0], 'PUT', $card)[0] === 422, 'Invalid grid accepted through API');
    check_received(received_http('cards.php?id=' . $ids[0])[1]['incoming_grid'] === 'OM89', 'Invalid edit did not roll back');
    $image = imagecreatetruecolor(800, 500); imagefill($image, 0, 0, imagecolorallocate($image, 235, 242, 247));
    imagestring($image, 5, 30, 30, 'TEST QSL CARD', imagecolorallocate($image, 20, 70, 60)); imagepng($image, $file); imagedestroy($image);
    file_put_contents($badFile, '<?php echo "not an image";');
    check_received(received_http('card-images.php?card_id=' . $ids[0], 'POST', ['image' => new CURLFile($badFile, 'image/jpeg', 'bad.jpg')], true)[0] === 422, 'Spoofed image accepted');
    [$status, $uploaded] = received_http('card-images.php?card_id=' . $ids[0], 'POST', ['image' => new CURLFile($file, 'image/png', 'card.png')], true);
    check_received($status === 201, 'Image upload failed');
    $thumb = received_http('card-images.php?id=' . $uploaded['id'] . '&size=thumb');
    $info = getimagesizefromstring($thumb[2]);
    check_received($thumb[0] === 200 && $info[0] <= 400 && $info[1] <= 400 && $info[2] === IMAGETYPE_JPEG, 'Thumbnail/normalization failed');
    $public = received_http('public.php?token=' . $cards[0]['public_token'])[1];
    check_received(!array_intersect(['images', 'incoming_grid', 'incoming_received_at'], array_keys($public)), 'Private incoming details leaked');
    $card = $cards[0]; $card['incoming_card_received'] = false;
    received_http('cards.php?id=' . $ids[0], 'PUT', $card);
    check_received(!in_array($ids[0], array_column(received_http('received.php')[1]['cards'], 'id')), 'Unchecked card still in gallery');
    check_received(received_http('card-images.php?card_id=' . $ids[0], 'POST', ['image' => new CURLFile($file, 'image/png', 'card.png')], true)[0] === 422, 'Upload to unchecked card accepted');
    received_http('cards.php?id=' . $ids[0], 'DELETE');
    check_received(received_http('card-images.php?id=' . $uploaded['id'])[0] === 404, 'Image not cascade deleted');
    echo "PASS: grid precision, date validation, rollback, received-time order, origin, upload validation, JPEG normalization, thumbnail, privacy, flag filtering, cascade cleanup\n";
} finally {
    foreach ($ids as $id) { received_http('cards.php?id=' . $id, 'DELETE'); }
    unlink($file); unlink($badFile);
}
