<?php
declare(strict_types=1);

/**
 * Zimamoto backend configuration.
 * Values come from server/.env (if present) and real environment variables.
 * Environment variables win over the .env file.
 */
return (static function (): array {
    $root = dirname(__DIR__);
    $envFile = __DIR__ . '/.env';
    $fileValues = [];
    if (is_file($envFile)) {
        foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $fileValues[trim($key)] = trim(trim($value), "\"'");
        }
    }

    $env = static function (string $key, ?string $default = null) use ($fileValues): ?string {
        $value = getenv($key);
        if ($value === false || $value === '') {
            $value = $fileValues[$key] ?? $default;
        }
        return $value === null ? null : (string) $value;
    };

    $resolve = static function (string $path) use ($root): string {
        $isAbsolute = str_starts_with($path, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1;
        return $isAbsolute ? $path : $root . '/' . ltrim($path, './');
    };

    return [
        'root' => $root,
        'server_dir' => __DIR__,
        'data_dir' => __DIR__ . '/data',
        'db_driver' => strtolower(trim($env('DB_DRIVER', 'sqlite') ?? 'sqlite')) === 'mysql' ? 'mysql' : 'sqlite',
        'db_path' => $resolve($env('DB_PATH', 'server/data/zimamoto.sqlite') ?? ''),
        'db_host' => $env('DB_HOST', '127.0.0.1') ?? '127.0.0.1',
        'db_port' => max(1, (int) ($env('DB_PORT', '3306') ?? '3306')),
        'db_name' => $env('DB_NAME', 'zimamoto') ?? 'zimamoto',
        'db_user' => $env('DB_USER', 'root') ?? 'root',
        'db_password' => $env('DB_PASSWORD', '') ?? '',
        'storage_path' => $resolve($env('STORAGE_PATH', 'server/data/uploads') ?? ''),
        'log_path' => __DIR__ . '/data/logs/app.log',
        'env_file' => $envFile,
        'env_file_found' => is_file($envFile),
        'gemini_api_key' => $env('GEMINI_API_KEY', '') ?? '',
        'gemini_model' => $env('GEMINI_MODEL', 'gemini-3.5-flash-lite') ?? 'gemini-3.5-flash-lite',
        'gemini_base_url' => $env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta') ?? '',
        'allowed_origins' => $env('ALLOWED_ORIGINS', '*') ?? '*',
        'token_ttl_days' => max(1, (int) ($env('TOKEN_TTL_DAYS', '30') ?? '30')),
        'max_upload_bytes' => 10 * 1024 * 1024,
        'allowed_upload_extensions' => ['pdf', 'docx', 'txt', 'md', 'csv', 'json', 'html', 'htm'],
        'rate_limits' => [
            'login' => ['max' => max(1, (int) ($env('RATE_LIMIT_LOGIN', '10') ?? '10')), 'window' => 900],
            'register' => ['max' => max(1, (int) ($env('RATE_LIMIT_REGISTER', '5') ?? '5')), 'window' => 3600],
            'ai' => ['max' => max(1, (int) ($env('RATE_LIMIT_AI', '20') ?? '20')), 'window' => 3600],
        ],
    ];
})();
