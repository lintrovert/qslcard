<?php
declare(strict_types=1);
function notification_language(string $callsign): string
{
    foreach (explode('/', strtoupper(trim($callsign))) as $part) {
        if (preg_match('/^(?:B[A-Z]*[0-9][A-Z0-9]*|VR2[A-Z0-9]*|XX9[A-Z0-9]*)$/D', $part)) return 'zh';
    }
    return 'en';
}
