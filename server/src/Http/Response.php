<?php
declare(strict_types=1);

namespace Zimamoto\Http;

final class Response
{
    /**
     * Send a JSON response in the standard envelope and stop the request.
     *
     * @param array<string, mixed> $payload
     */
    public static function json(array $payload, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        exit;
    }

    /** @param mixed $data */
    public static function ok($data, int $status = 200): never
    {
        self::json(['data' => $data], $status);
    }

    /**
     * @param list<mixed> $items
     * @param array<string, mixed> $meta
     */
    public static function paginated(array $items, array $meta, int $status = 200): never
    {
        self::json(['data' => $items, 'meta' => $meta], $status);
    }

    /** @param array<string, list<string>> $errors */
    public static function error(string $message, int $status, array $errors = [], ?string $code = null): never
    {
        $payload = ['message' => $message];
        if ($errors !== []) {
            $payload['errors'] = $errors;
        }
        if ($code !== null) {
            $payload['code'] = $code;
        }
        self::json($payload, $status);
    }
}
