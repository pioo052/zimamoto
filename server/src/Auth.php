<?php
declare(strict_types=1);

namespace Zimamoto;

use PDO;
use Zimamoto\Http\Request;

final class Auth
{
    public function __construct(private readonly PDO $pdo, private readonly int $ttlDays)
    {
    }

    public function issueToken(int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $now = Database::now();
        $expires = gmdate('Y-m-d H:i:s', time() + $this->ttlDays * 86400);
        $stmt = $this->pdo->prepare('INSERT INTO auth_tokens (user_id, token_hash, expires_at, created_at) VALUES (?, ?, ?, ?)');
        $stmt->execute([$userId, hash('sha256', $token), $expires, $now]);
        return $token;
    }

    /** @return array<string, mixed>|null */
    public function user(Request $request): ?array
    {
        if ($request->user !== null) {
            return $request->user;
        }
        $token = $request->bearerToken();
        if ($token === null) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT u.* FROM auth_tokens t JOIN users u ON u.id = t.user_id WHERE t.token_hash = ? AND t.expires_at > ?'
        );
        $stmt->execute([hash('sha256', $token), Database::now()]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $request->user = self::presentUser($row);
        $request->token = $token;
        return $request->user;
    }

    /** @return array<string, mixed> */
    public function requireUser(Request $request): array
    {
        $user = $this->user($request);
        if ($user === null) {
            throw new ApiException(401, 'You must sign in to continue.', [], 'UNAUTHENTICATED');
        }
        return $user;
    }

    public function revoke(Request $request): void
    {
        $token = $request->bearerToken();
        if ($token !== null) {
            $stmt = $this->pdo->prepare('DELETE FROM auth_tokens WHERE token_hash = ?');
            $stmt->execute([hash('sha256', $token)]);
        }
    }

    public function purgeExpired(): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM auth_tokens WHERE expires_at <= ?');
        $stmt->execute([Database::now()]);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function presentUser(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'email' => (string) $row['email'],
            'university' => $row['university'],
            'programme' => $row['programme'],
            'yearOfStudy' => $row['year_of_study'] !== null ? (int) $row['year_of_study'] : null,
            'createdAt' => (string) $row['created_at'],
        ];
    }
}
