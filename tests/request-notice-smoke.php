<?php
declare(strict_types=1);
// The public "eQSL not accepted" notice in five languages: older plain text read as Chinese, blank languages fall back
// to the built-in translations, input validation, and a round trip through the real table. Isolated database only.
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
require __DIR__ . '/../backend/lib/request-options.php';
$user = getenv('QSL_TEST_DB_USER') ?: 'root'; $pass = getenv('QSL_TEST_DB_PASSWORD') ?: '';
$name = 'qsl_notice_' . bin2hex(random_bytes(5));
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
try {
    $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
    $pdo = new PDO("mysql:host=127.0.0.1;port=3306;dbname=$name;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec(file_get_contents(__DIR__ . '/../database/request-options.sql'));
    $defaults = request_notice_defaults();
    check(array_keys($defaults) === ['zh', 'en', 'ja', 'fr', 'ru'] && !array_filter($defaults, fn($t) => trim($t) === ''), 'Five built-in texts');

    // nothing stored: all built-in
    $o = request_options($pdo);
    check($o['eqsl_notices'] === $defaults && $o['eqsl_notice'] === $defaults['zh'] && $o['eqsl_notices_written'] === array_fill_keys(['zh', 'en', 'ja', 'fr', 'ru'], ''), 'Defaults: ' . json_encode($o, JSON_UNESCAPED_UNICODE));

    // an older plain-text notice is the Chinese one; other languages built-in
    $pdo->exec("INSERT INTO qsl_request_options (id,eqsl_enabled,eqsl_notice) VALUES (1,0,'旧的说明')");
    $o = request_options($pdo);
    check($o['eqsl_notice'] === '旧的说明' && $o['eqsl_notices']['zh'] === '旧的说明' && $o['eqsl_notices']['en'] === $defaults['en'] && $o['eqsl_notices_written']['zh'] === '旧的说明', 'Legacy text = Chinese');

    // five languages, one left blank -> built-in for that one
    $stored = request_notice_input(['eqsl_notices' => ['zh' => ' 中文说明 ', 'en' => 'English notice', 'ja' => '', 'fr' => 'Texte', 'ru' => 'Текст']]);
    $pdo->prepare('UPDATE qsl_request_options SET eqsl_notice=? WHERE id=1')->execute([$stored]);
    $o = request_options($pdo);
    check($o['eqsl_notices'] === ['zh' => '中文说明', 'en' => 'English notice', 'ja' => $defaults['ja'], 'fr' => 'Texte', 'ru' => 'Текст'] && $o['eqsl_notice'] === '中文说明', 'Per language: ' . json_encode($o['eqsl_notices'], JSON_UNESCAPED_UNICODE));
    check($o['eqsl_notices_written']['ja'] === '', 'Blank stays blank for the editor');

    // the older single-text input still works (Chinese)
    check(request_notice_stored(request_notice_input(['eqsl_notice' => '单一说明']))['zh'] === '单一说明', 'Single text input');
    foreach ([['eqsl_notices' => 'x'], ['eqsl_notices' => ['zh' => '']], ['eqsl_notices' => ['zh' => 'a', 'en' => str_repeat('x', 6001)]], ['eqsl_notices' => ['zh' => 'a', 'fr' => 5]], ['eqsl_notice' => '  ']] as $bad) {
        try { request_notice_input($bad); throw new LogicException('accepted ' . json_encode($bad)); } catch (InvalidArgumentException $e) {}
    }
    // Eyeball cards wait for the visitor's card: on by default (also before the column exists), stored as set
    check($o['eyeball_requires_card'] === true, 'Eyeball: waits for the card when the column is missing');
    require_once __DIR__ . '/../backend/lib/schema.php';
    check(in_array('platform-column-eyeball_requires_card', qsl_schema_pending($pdo), true), 'Existing installs get the Eyeball column added');
    [$table, $definition] = qsl_platform_columns()['eyeball_requires_card'];
    $pdo->exec("ALTER TABLE `$table` ADD COLUMN `eyeball_requires_card` $definition");
    check(request_options($pdo)['eyeball_requires_card'] === true, 'Eyeball: on by default');
    $pdo->exec('UPDATE qsl_request_options SET eyeball_requires_card=0 WHERE id=1');
    check(request_options($pdo)['eyeball_requires_card'] === false, 'Eyeball: may be mailed first');
    echo "PASS: eQSL notice in five languages: built-in texts, older plain text read as Chinese, blank languages use the built-in translation, five-language and single-text input, validation; real table round trip; Eyeball mail-after-card setting (default on, column added on existing installs). Isolated database only.\n";
} finally { try { $admin->exec("DROP DATABASE IF EXISTS `$name`"); } catch (Throwable $ignored) {} }
