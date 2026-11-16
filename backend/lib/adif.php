<?php
declare(strict_types=1);
// ADIF (.adi) parsing and writing. Tags are <NAME:LENGTH[:TYPE]>DATA; the optional header ends at <EOH>, each
// record at <EOR>. Field names are case-insensitive. Lengths are read as bytes and, when that would split a
// UTF-8 character, as characters (both conventions exist in the wild).

function adif_parse(string $text, int $maxRecords = 50000): array {
    if (str_starts_with($text, "\xEF\xBB\xBF")) $text = substr($text, 3);
    $records = []; $header = []; $current = []; $pos = 0; $len = strlen($text);
    // A header exists when <EOH> appears before the first <EOR>; its free text and fields precede <EOH>.
    $eoh = stripos($text, '<eoh>'); $eor = stripos($text, '<eor>');
    $inHeader = $eoh !== false && ($eor === false || $eoh < $eor);
    while ($pos < $len) {
        $open = strpos($text, '<', $pos);
        if ($open === false) break;
        $close = strpos($text, '>', $open);
        if ($close === false) break;
        $tag = substr($text, $open + 1, $close - $open - 1);
        $pos = $close + 1;
        $parts = explode(':', $tag);
        $name = strtoupper(trim($parts[0]));
        if ($name === 'EOH') { $inHeader = false; $current = []; continue; }
        if ($name === 'EOR') { if ($current) $records[] = $current; $current = []; if (count($records) > $maxRecords) throw new InvalidArgumentException('ADIF 记录过多（上限 ' . $maxRecords . ' 条）。'); continue; }
        if (count($parts) < 2 || !ctype_digit(trim($parts[1])) || !preg_match('/^[A-Z0-9_]{1,64}$/D', $name)) continue;
        $length = (int) trim($parts[1]);
        $value = substr($text, $pos, $length);
        if (!mb_check_encoding($value, 'UTF-8')) {
            // Length counted in characters rather than bytes.
            $chars = mb_substr(substr($text, $pos), 0, $length, 'UTF-8');
            if (mb_check_encoding($chars, 'UTF-8')) $value = $chars;
        }
        $pos += strlen($value);
        if ($inHeader) $header[$name] = $value; else $current[$name] = $value;
    }
    return ['header' => $header, 'records' => $records];
}

function adif_field(string $name, $value): string {
    $value = (string) $value;
    if ($value === '') return '';
    $value = str_replace(["\r\n", "\r"], "\n", $value);
    return '<' . strtoupper($name) . ':' . mb_strlen($value, 'UTF-8') . '>' . $value . ' ';
}

const ADIF_BANDS = [['2190m', .1357, .1378], ['630m', .472, .479], ['160m', 1.8, 2.0], ['80m', 3.5, 4.0], ['60m', 5.06, 5.45], ['40m', 7.0, 7.3], ['30m', 10.1, 10.15],
    ['20m', 14.0, 14.35], ['17m', 18.068, 18.168], ['15m', 21.0, 21.45], ['12m', 24.89, 24.99], ['10m', 28.0, 29.7], ['6m', 50, 54], ['4m', 70, 71], ['2m', 144, 148],
    ['1.25m', 222, 225], ['70cm', 420, 450], ['33cm', 902, 928], ['23cm', 1240, 1300], ['13cm', 2300, 2450]];

function adif_band_for_mhz(float $mhz): string {
    foreach (ADIF_BANDS as [$band, $low, $high]) if ($mhz >= $low && $mhz <= $high) return $band;
    return '';
}

/**
 * One ADIF record -> local log columns. Throws InvalidArgumentException with a readable reason.
 * Frequencies: ADIF uses MHz; the local log (like Wavelog) stores Hz.
 */
function adif_record_to_local(array $r, int $stationId): array {
    $call = strtoupper(trim($r['CALL'] ?? ''));
    if (!preg_match('/^[A-Z0-9][A-Z0-9\/]{1,31}$/D', $call)) throw new InvalidArgumentException('呼号无效');
    $date = trim($r['QSO_DATE'] ?? ''); $time = trim($r['TIME_ON'] ?? '');
    if (!preg_match('/^[0-9]{8}$/D', $date)) throw new InvalidArgumentException('QSO_DATE 应为 YYYYMMDD');
    if (!preg_match('/^[0-9]{4}([0-9]{2})?$/D', $time)) throw new InvalidArgumentException('TIME_ON 应为 HHMM 或 HHMMSS');
    $stamp = DateTimeImmutable::createFromFormat('!YmdHis', $date . str_pad($time, 6, '0'), new DateTimeZone('UTC'));
    if (!$stamp || $stamp->format('YmdHis') !== $date . str_pad($time, 6, '0') || $stamp->format('Y') < 1900 || $stamp->getTimestamp() > time() + 86400) throw new InvalidArgumentException('通联时间无效或晚于今天');
    $mhz = static fn($v) => is_numeric($v) && (float) $v > 0 ? (int) round((float) $v * 1000000) : null;
    $freq = $mhz($r['FREQ'] ?? null); $freqRx = $mhz($r['FREQ_RX'] ?? null);
    $band = strtolower(trim($r['BAND'] ?? '')) ?: ($freq ? adif_band_for_mhz($freq / 1000000) : '');
    if ($band === '') throw new InvalidArgumentException('缺少 BAND 且无法从 FREQ 推断');
    $mode = strtoupper(trim($r['MODE'] ?? ''));
    if ($mode === '' || strlen($mode) > 20) throw new InvalidArgumentException('缺少 MODE');
    $adifDate = static function ($v) { $v = trim((string) $v); return preg_match('/^[0-9]{8}$/D', $v) ? substr($v, 0, 4) . '-' . substr($v, 4, 2) . '-' . substr($v, 6, 2) . ' 00:00:00' : null; };
    $flag = static fn($v) => strtoupper(substr(trim((string) $v), 0, 1));
    $record = array_change_key_case($r, CASE_UPPER); ksort($record);
    $raw = json_encode(['adif' => $record], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    return ['station_id' => $stationId, 'call_sign' => $call, 'time_on' => $stamp->format('Y-m-d H:i:s'), 'band' => mb_substr($band, 0, 10), 'mode' => $mode,
        'submode' => strtoupper(mb_substr(trim($r['SUBMODE'] ?? ''), 0, 20)), 'freq_hz' => $freq, 'freq_rx_hz' => $freqRx,
        'rst_sent' => mb_substr(trim($r['RST_SENT'] ?? ''), 0, 10), 'rst_rcvd' => mb_substr(trim($r['RST_RCVD'] ?? ''), 0, 10),
        'gridsquare' => strtoupper(mb_substr(trim($r['GRIDSQUARE'] ?? ''), 0, 12)),
        'qsl_sent' => $flag($r['QSL_SENT'] ?? ''), 'qsl_sent_date' => $adifDate($r['QSLSDATE'] ?? ''), 'qsl_rcvd' => $flag($r['QSL_RCVD'] ?? ''), 'qsl_rcvd_date' => $adifDate($r['QSLRDATE'] ?? ''),
        'eqsl_rcvd' => $flag($r['EQSL_QSL_RCVD'] ?? ''), 'eqsl_rcvd_date' => $adifDate($r['EQSL_QSLRDATE'] ?? ''),
        'raw' => $raw, 'row_hash' => hash('sha256', $raw)];
}

/** Local log row (wavelog- or local-origin) -> ADIF field map with every stored detail. */
function adif_from_local_row(array $row): array {
    $raw = json_decode((string) $row['raw'], true) ?: [];
    $fields = [];
    if (isset($raw['adif']) && is_array($raw['adif'])) $fields = $raw['adif'];
    else foreach ($raw as $key => $value) {
        if (!is_string($key) || !str_starts_with($key, 'COL_') || $value === null || $value === '' || in_array($key, ['COL_PRIMARY_KEY', 'COL_TIME_ON', 'COL_TIME_OFF', 'COL_FREQ', 'COL_FREQ_RX'], true)) continue;
        $name = substr($key, 4);
        if (preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}( [0-9:]{8})?$/D', (string) $value)) $value = str_replace('-', '', substr((string) $value, 0, 10));
        $fields[$name] = $value;
    }
    if (!isset($raw['adif'])) {
        if (!empty($raw['COL_TIME_OFF'])) { $fields['QSO_DATE_OFF'] = str_replace('-', '', substr($raw['COL_TIME_OFF'], 0, 10)); $fields['TIME_OFF'] = str_replace(':', '', substr($raw['COL_TIME_OFF'], 11, 8)); }
        if (!empty($raw['COL_FREQ_RX']) && is_numeric($raw['COL_FREQ_RX'])) $fields['FREQ_RX'] = rtrim(rtrim(sprintf('%.6f', $raw['COL_FREQ_RX'] / 1000000), '0'), '.');
    }
    // Normalised columns always win (they reflect the latest synced/edited state).
    $fields['CALL'] = $row['call_sign']; $fields['QSO_DATE'] = str_replace('-', '', substr($row['time_on'], 0, 10)); $fields['TIME_ON'] = str_replace(':', '', substr($row['time_on'], 11, 8));
    $fields['BAND'] = $row['band']; $fields['MODE'] = $row['mode'];
    foreach (['submode' => 'SUBMODE', 'rst_sent' => 'RST_SENT', 'rst_rcvd' => 'RST_RCVD', 'gridsquare' => 'GRIDSQUARE', 'qsl_sent' => 'QSL_SENT', 'qsl_rcvd' => 'QSL_RCVD', 'eqsl_rcvd' => 'EQSL_QSL_RCVD'] as $col => $name) {
        if ((string) ($row[$col] ?? '') !== '') $fields[$name] = $row[$col]; else unset($fields[$name]);
    }
    if (!empty($row['freq_hz'])) $fields['FREQ'] = rtrim(rtrim(sprintf('%.6f', $row['freq_hz'] / 1000000), '0'), '.');
    foreach (['qsl_sent_date' => 'QSLSDATE', 'qsl_rcvd_date' => 'QSLRDATE', 'eqsl_rcvd_date' => 'EQSL_QSLRDATE'] as $col => $name) if (!empty($row[$col])) $fields[$name] = str_replace('-', '', substr($row[$col], 0, 10));
    unset($fields['STATION_ID']);
    ksort($fields);
    return $fields;
}

function adif_document(array $records, string $program = 'QSL Manager'): string {
    $out = 'QSL Manager ADIF export ' . gmdate('Y-m-d H:i:s') . " UTC\n" . adif_field('ADIF_VER', '3.1.4') . adif_field('PROGRAMID', $program) . adif_field('CREATED_TIMESTAMP', gmdate('Ymd His')) . "<EOH>\n\n";
    foreach ($records as $fields) { foreach ($fields as $name => $value) $out .= adif_field((string) $name, $value); $out .= "<EOR>\n"; }
    return $out;
}
