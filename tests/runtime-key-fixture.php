<?php
declare(strict_types=1);
// Tests that use this checkout's own lib files need a runtime key (backend/tenant-config/.vault-runtime.php).
// A fresh checkout has none: create a temporary one for this run and remove it when the test ends.
// An existing key (an installed site) is left untouched.
(static function (): void {
    $path = dirname(__DIR__) . '/backend/tenant-config/.vault-runtime.php';
    if (is_file($path)) return;
    if (!is_dir(dirname($path))) mkdir(dirname($path), 0700, true);
    file_put_contents($path, '<?php return ' . var_export(base64_encode(random_bytes(32)), true) . ';');
    register_shutdown_function(static function () use ($path): void { @unlink($path); });
})();
