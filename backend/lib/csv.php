<?php
declare(strict_types=1);
// CSV reading for bulk imports: UTF-8 (with or without BOM) or GB18030/GBK as saved by Excel on Chinese Windows,
// comma / semicolon / tab delimiters, a header row whose names are matched against per-import aliases.

/**
 * @param array<string,string[]> $aliases canonical key => accepted header names (case/space-insensitive)
 * @param string[] $required canonical keys that must have a column
 * @return array{columns:string[], rows:array<int,array{line:int,values:array<string,string>}>}
 */
function csv_read(string $bytes, array $aliases, array $required, int $maxRows = 2000): array {
    if (str_starts_with($bytes, "\xEF\xBB\xBF")) $bytes = substr($bytes, 3);
    elseif (!mb_check_encoding($bytes, 'UTF-8')) {
        $converted = @mb_convert_encoding($bytes, 'UTF-8', 'GB18030');
        if (!is_string($converted) || !mb_check_encoding($converted, 'UTF-8')) throw new InvalidArgumentException('CSV 文件编码无法识别，请另存为 UTF-8 编码的 CSV。');
        $bytes = $converted;
    }
    if (trim($bytes) === '') throw new InvalidArgumentException('CSV 文件是空的。');
    $firstLine = strtok($bytes, "\n");
    $delimiter = ',';
    foreach ([';', "\t"] as $candidate) if (substr_count((string) $firstLine, $candidate) > substr_count((string) $firstLine, $delimiter)) $delimiter = $candidate;
    $stream = fopen('php://temp', 'r+'); fwrite($stream, $bytes); rewind($stream);
    $normal = static fn(string $s): string => strtolower(preg_replace('/[\s_\-（）()]+/u', '', $s));
    $lookup = [];
    foreach ($aliases as $key => $names) foreach (array_merge([$key], $names) as $name) $lookup[$normal($name)] = $key;
    $header = fgetcsv($stream, 0, $delimiter, '"', '');
    if (!$header) throw new InvalidArgumentException('CSV 缺少表头行。');
    $map = []; $columns = [];
    foreach ($header as $index => $name) {
        $key = $lookup[$normal((string) $name)] ?? null;
        if ($key !== null && !in_array($key, $columns, true)) { $map[$index] = $key; $columns[] = $key; }
    }
    $missing = array_diff($required, $columns);
    if ($missing) {
        $names = array_map(static fn($k) => $aliases[$k][0] ?? $k, $missing);
        throw new InvalidArgumentException('CSV 缺少必需的列：' . implode('、', $names) . '。请使用模板中的表头。');
    }
    $rows = []; $line = 1;
    while (($cells = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
        $line++;
        if ($cells === [null] || implode('', array_map('strval', $cells)) === '') continue;   // blank line
        if (count($rows) >= $maxRows) throw new InvalidArgumentException("CSV 最多 $maxRows 行，请拆分后分批导入。");
        $values = [];
        foreach ($map as $index => $key) $values[$key] = trim((string) ($cells[$index] ?? ''));
        $rows[] = ['line' => $line, 'values' => $values];
    }
    fclose($stream);
    if (!$rows) throw new InvalidArgumentException('CSV 中没有数据行。');
    return ['columns' => $columns, 'rows' => $rows];
}

/** Accepts YYYY-MM-DD, YYYY/MM/DD, YYYY.MM.DD or YYYYMMDD; returns YYYY-MM-DD or null when empty. */
function csv_date(string $value, string $label): ?string {
    $value = trim($value);
    if ($value === '') return null;
    if (preg_match('/^([0-9]{4})[-\/.]([0-9]{1,2})[-\/.]([0-9]{1,2})$/D', $value, $m) || preg_match('/^([0-9]{4})([0-9]{2})([0-9]{2})$/D', $value, $m)) {
        $date = sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('UTC'));
        if ($parsed && $parsed->format('Y-m-d') === $date && $date >= '1900-01-01') return $date;
    }
    throw new InvalidArgumentException($label . '格式无效（应为 YYYY-MM-DD）');
}

/** Accepts HH:MM, HH:MM:SS, HHMM or HHMMSS (UTC); returns HH:MM:SS or null when empty. */
function csv_time(string $value): ?string {
    $value = trim($value);
    if ($value === '') return null;
    if (preg_match('/^([01][0-9]|2[0-3]):?([0-5][0-9])(?::?([0-5][0-9]))?$/D', $value, $m)) return sprintf('%s:%s:%s', $m[1], $m[2], $m[3] ?? '00');
    throw new InvalidArgumentException('通联时间格式无效（应为 HH:MM，UTC）');
}

function csv_call(string $value): string {
    $call = strtoupper(trim($value));
    if (!preg_match('/^[A-Z0-9][A-Z0-9\/]{1,31}$/D', $call)) throw new InvalidArgumentException('呼号无效');
    return $call;
}
