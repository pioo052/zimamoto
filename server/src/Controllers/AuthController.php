<?php
declare(strict_types=1);

namespace Zimamoto\Controllers;

use Zimamoto\ApiException;
use Zimamoto\Auth as AuthService;
use Zimamoto\Database;
use Zimamoto\Http\Request;
use Zimamoto\Http\Response;
use Zimamoto\Validator;

final class AuthController extends Controller
{
    public function register(Request $r): never
    {
        $this->rateLimit('register', 'ip:' . $r->ip(), 'Too many registration attempts from this network.');
        $data = Validator::validate($r->body, [
            'name' => 'required|string|min:2|max:120',
            'email' => 'required|email|max:190',
            'password' => 'required|string|min:8|max:200',
            'university' => 'nullable|string|max:160',
            'programme' => 'nullable|string|max:160',
            'yearOfStudy' => 'nullable|integer|min:1|max:10',
        ]);

        $existing = $this->scalar('SELECT id FROM users WHERE email = ?', [$data['email']]);
        if ($existing !== false) {
            throw new ApiException(422, 'Please correct the highlighted fields.', ['email' => ['An account with this email already exists.']]);
        }

        $now = Database::now();
        $stmt = $this->pdo->prepare(
            'INSERT INTO users (name, email, password_hash, university, programme, year_of_study, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $data['name'],
            $data['email'],
            password_hash($data['password'], PASSWORD_DEFAULT),
            $data['university'],
            $data['programme'],
            $data['yearOfStudy'],
            $now,
            $now,
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $token = $this->auth->issueToken($id);
        $this->logActivity($id, 'account', 'Created your Zimamoto account');

        $row = $this->ensureOwned($this->fetchUser($id));
        Response::ok(['user' => AuthService::presentUser($row), 'token' => $token], 201);
    }

    public function login(Request $r): never
    {
        $this->rateLimit('login', 'ip:' . $r->ip(), 'Too many sign-in attempts.');
        $data = Validator::validate($r->body, [
            'email' => 'required|email|max:190',
            'password' => 'required|string|max:200',
        ]);
        $row = $this->fetchUserByEmail($data['email']);
        if ($row === false || !password_verify($data['password'], (string) $row['password_hash'])) {
            throw new ApiException(401, 'Email or password is incorrect.', ['email' => ['Email or password is incorrect.']], 'INVALID_CREDENTIALS');
        }
        $this->auth->purgeExpired();
        $token = $this->auth->issueToken((int) $row['id']);
        Response::ok(['user' => AuthService::presentUser($row), 'token' => $token]);
    }

    public function me(Request $r): never
    {
        $user = $this->user($r);
        Response::ok($user);
    }

    public function logout(Request $r): never
    {
        $this->user($r);
        $this->auth->revoke($r);
        Response::ok(['message' => 'Signed out.']);
    }

    /** @return array<string, mixed>|false */
    private function fetchUser(int $id): array|false
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch();
    }

    /** @return array<string, mixed>|false */
    private function fetchUserByEmail(string $email): array|false
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE email = ?');
        $stmt->execute([$email]);
        return $stmt->fetch();
    }
}
