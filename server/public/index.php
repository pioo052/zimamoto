<?php
declare(strict_types=1);

use Zimamoto\AiException;
use Zimamoto\ApiException;
use Zimamoto\Http\Request;
use Zimamoto\Http\Response;

// Never print PHP notices/warnings into JSON responses. Errors go to the server log.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// bootstrap.php loads the config and registers the Zimamoto autoloader.
$config = require dirname(__DIR__) . '/src/bootstrap.php';

$allowed = trim((string) $config['allowed_origins']);
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($allowed === '*' || in_array($origin, array_map('trim', explode(',', $allowed)), true)) {
    header('Access-Control-Allow-Origin: ' . ($allowed === '*' ? '*' : $origin));
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Authorization, Content-Type, Accept');
header('Access-Control-Max-Age: 600');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$logError = static function (string $message) use ($config): void {
    $logDir = dirname((string) $config['log_path']);
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0775, true);
    }
    @file_put_contents((string) $config['log_path'], '[' . gmdate('c') . '] ' . $message . PHP_EOL, FILE_APPEND | LOCK_EX);
};

try {
    $request = Request::fromGlobals();
    $routes = require __DIR__ . '/../src/routes.php';
    $routes($config)->dispatch($request);
} catch (ApiException $e) {
    Response::error($e->getMessage(), $e->status, $e->errors, $e->errorCode);
} catch (AiException $e) {
    $logError('AI error: ' . $e->errorCode . ' ' . $e->getMessage());
    Response::error($e->getMessage(), $e->status, [], $e->errorCode);
} catch (\Throwable $e) {
    $detail = get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
    $logError('Unhandled ' . $detail);
    error_log('ZIMAMOTO_ERROR: ' . $detail);
    Response::error($detail, 500);
}
