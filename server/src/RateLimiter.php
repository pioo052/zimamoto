<?php
declare(strict_types=1);

namespace Zimamoto;

use PDO;

/**
 * Fixed-window rate limiter stored in the database (SQLite or MySQL).
 * Each bucket + key pair has a window start time and a request count.
 */
final class RateLimiter
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Record one attempt. Returns 0 when the request is allowed,
     * or the number of seconds until the window resets when it is limited.
     */
    public function hit(string $bucket, string $key, int $maxAttempts, int $windowSeconds): int
    {
        $now = time();

        // Remove old rows now and then so the table stays small.
        if (random_int(1, 50) === 1) {
            $cleanup = $this->pdo->prepare('DELETE FROM rate_limits WHERE window_start <= ?');
            $cleanup->bindValue(1, $now - 86400, PDO::PARAM_INT);
            $cleanup->execute();
        }

        // One atomic statement starts a new window or adds one to the current window.
        // Numbers are bound as integers so SQLite compares them as numbers, not text.
        $expiredBefore = $now - $windowSeconds;
        $upsert = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'INSERT INTO rate_limits (bucket, rate_key, window_start, count) VALUES (?, ?, ?, 1)
               ON DUPLICATE KEY UPDATE
                 count = IF(window_start <= ?, 1, count + 1),
                 window_start = IF(window_start <= ?, ?, window_start)'
            : 'INSERT INTO rate_limits (bucket, rate_key, window_start, count) VALUES (?, ?, ?, 1)
               ON CONFLICT(bucket, rate_key) DO UPDATE SET
                 count = CASE WHEN rate_limits.window_start <= ? THEN 1 ELSE rate_limits.count + 1 END,
                 window_start = CASE WHEN rate_limits.window_start <= ? THEN ? ELSE rate_limits.window_start END';
        $stmt = $this->pdo->prepare($upsert);
        $stmt->bindValue(1, $bucket);
        $stmt->bindValue(2, $key);
        $stmt->bindValue(3, $now, PDO::PARAM_INT);
        $stmt->bindValue(4, $expiredBefore, PDO::PARAM_INT);
        $stmt->bindValue(5, $expiredBefore, PDO::PARAM_INT);
        $stmt->bindValue(6, $now, PDO::PARAM_INT);
        $stmt->execute();

        $row = $this->pdo->prepare('SELECT window_start, count FROM rate_limits WHERE bucket = ? AND rate_key = ?');
        $row->execute([$bucket, $key]);
        $limit = $row->fetch();
        if ($limit === false || (int) $limit['count'] <= $maxAttempts) {
            return 0;
        }
        return max(1, (int) $limit['window_start'] + $windowSeconds - $now);
    }
}
