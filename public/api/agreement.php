<?php
declare(strict_types=1);
// 最终用户协议 and the authorization of third-party services (backend/lib/agreement.php), for the signed-in account.
// GET: what has been agreed. POST {action:'accept', version, third_party, language} or {action:'third_party', version,
// agreed, language}: the answer; 409 when the page showed an older text.
require __DIR__ . '/../../backend/lib/bootstrap.php';
require __DIR__ . '/../../backend/lib/agreement.php';
handle_cors(); header('Cache-Control: no-store'); require_admin();
try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') json_response(['data' => agreement_state(db())]);
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_response(['error' => '不支持的请求方法。'], 405);
    json_response(['data' => agreement_answer(db(), read_json())]);
} catch (DomainException $error) { json_response(['error' => $error->getMessage()], 409); }
catch (InvalidArgumentException $error) { json_response(['error' => $error->getMessage()], 422); }
catch (Throwable $error) { error_log('Agreement failed: ' . get_class($error)); json_response(['error' => '暂时无法保存，请稍后重试。'], 503); }
