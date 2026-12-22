<?php
declare(strict_types=1);

namespace Zimamoto\Controllers;

use PDO;
use Zimamoto\ApiException;
use Zimamoto\Auth;
use Zimamoto\Database;
use Zimamoto\Http\Request;
use Zimamoto\RateLimiter;
use Zimamoto\Services\GeminiService;

abstract class Controller
{
    protected PDO $pdo;
    protected Auth $auth;
    /** @var array<string, mixed> */
    protected array $config;

    /** @param array<string, mixed> $config */
    public function __construct(array $config)
    {
        $this->config = $config;
        Database::init($config);
        $this->pdo = Database::pdo();
        $this->auth = new Auth($this->pdo, (int) $config['token_ttl_days']);
    }

    /** @return array<string, mixed> */
    protected function user(Request $r): array
    {
        return $this->auth->requireUser($r);
    }

    protected function gemini(): GeminiService
    {
        return new GeminiService(
            (string) $this->config['gemini_api_key'],
            (string) $this->config['gemini_model'],
            (string) $this->config['gemini_base_url'],
            90,
            (string) ($this->config['env_file'] ?? ''),
        );
    }

    /** @return array{page: int, perPage: int, offset: int} */
    protected function paginate(Request $r, int $default = 20, int $max = 100): array
    {
        $page = max(1, (int) ($r->queryParam('page') ?? '1'));
        $perPage = min($max, max(1, (int) ($r->queryParam('perPage') ?? (string) $default)));
        return ['page' => $page, 'perPage' => $perPage, 'offset' => ($page - 1) * $perPage];
    }

    /** @return array<string, int> */
    protected function meta(int $page, int $perPage, int $total): array
    {
        return [
            'page' => $page,
            'perPage' => $perPage,
            'total' => $total,
            'totalPages' => max(1, (int) ceil($total / $perPage)),
        ];
    }

    protected function logActivity(int $userId, string $type, string $description, ?int $subjectId = null, ?int $examId = null): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO activities (user_id, type, description, subject_id, exam_id, created_at) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([$userId, $type, $description, $subjectId, $examId, Database::now()]);
    }

    protected function logAi(int $userId, string $type, string $status, ?string $error, ?int $durationMs): void
    {
        try {
            $stmt = $this->pdo->prepare('INSERT INTO ai_generations (user_id, type, model, status, error_message, duration_ms, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$userId, $type, $this->gemini()->model(), $status, $error !== null ? mb_substr($error, 0, 500) : null, $durationMs, Database::now()]);
        } catch (\Throwable) {
            // Usage logging must never break the main request.
        }
    }

    protected function rateLimit(string $action, string $key, string $message): void
    {
        $limit = $this->config['rate_limits'][$action];
        $retryAfter = (new RateLimiter($this->pdo))->hit($action, $key, (int) $limit['max'], (int) $limit['window']);
        if ($retryAfter <= 0) {
            return;
        }
        header('Retry-After: ' . $retryAfter);
        $wait = $retryAfter >= 120 ? (int) ceil($retryAfter / 60) . ' minutes' : $retryAfter . ' seconds';
        throw new ApiException(429, "{$message} Please try again in {$wait}.", [], 'RATE_LIMITED');
    }

    protected function likePattern(string $term): string
    {
        return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
    }

    /**
     * @param array<int|string, mixed> $params
     */
    protected function scalar(string $sql, array $params = []): mixed
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function ensureOwned(array|false $row, string $message = 'Resource not found.'): array
    {
        if ($row === false) {
            throw new ApiException(404, $message);
        }
        return $row;
    }
}
