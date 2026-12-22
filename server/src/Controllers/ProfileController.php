<?php
declare(strict_types=1);

namespace Zimamoto\Controllers;

use Zimamoto\ApiException;
use Zimamoto\Auth as AuthService;
use Zimamoto\Database;
use Zimamoto\Http\Request;
use Zimamoto\Http\Response;
use Zimamoto\Validator;

final class ProfileController extends Controller
{
    public function update(Request $r): never
    {
        $user = $this->user($r);
        $data = Validator::validate($r->body, [
            'name' => 'required|string|min:2|max:120',
            'email' => 'required|email|max:190',
            'university' => 'nullable|string|max:160',
            'programme' => 'nullable|string|max:160',
            'yearOfStudy' => 'nullable|integer|min:1|max:10',
        ]);
        $clash = $this->scalar('SELECT id FROM users WHERE email = ? AND id != ?', [$data['email'], $user['id']]);
        if ($clash !== false) {
            throw new ApiException(422, 'Please correct the highlighted fields.', ['email' => ['This email is used by another account.']]);
        }
        $stmt = $this->pdo->prepare('UPDATE users SET name = ?, email = ?, university = ?, programme = ?, year_of_study = ?, updated_at = ? WHERE id = ?');
        $stmt->execute([$data['name'], $data['email'], $data['university'], $data['programme'], $data['yearOfStudy'], Database::now(), $user['id']]);

        $row = $this->pdo->prepare('SELECT * FROM users WHERE id = ?');
        $row->execute([$user['id']]);
        $fresh = $this->ensureOwned($row->fetch());
        Response::ok(AuthService::presentUser($fresh));
    }

    public function password(Request $r): never
    {
        $user = $this->user($r);
        $data = Validator::validate($r->body, [
            'currentPassword' => 'required|string|max:200',
            'password' => 'required|string|min:8|max:200',
            'passwordConfirmation' => 'required|string|max:200',
        ], ['password' => 'New password', 'currentPassword' => 'Current password', 'passwordConfirmation' => 'Password confirmation']);

        $stmt = $this->pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
        $stmt->execute([$user['id']]);
        $hash = (string) $stmt->fetchColumn();
        if (!password_verify($data['currentPassword'], $hash)) {
            throw new ApiException(422, 'Please correct the highlighted fields.', ['currentPassword' => ['Your current password is not correct.']]);
        }
        if ($data['password'] !== $data['passwordConfirmation']) {
            throw new ApiException(422, 'Please correct the highlighted fields.', ['passwordConfirmation' => ['The new password and confirmation do not match.']]);
        }
        if ($data['password'] === $data['currentPassword']) {
            throw new ApiException(422, 'Please correct the highlighted fields.', ['password' => ['Choose a password that is different from your current one.']]);
        }
        $upd = $this->pdo->prepare('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?');
        $upd->execute([password_hash($data['password'], PASSWORD_DEFAULT), Database::now(), $user['id']]);
        // Sign out every other session; keep the current token valid.
        $currentHash = hash('sha256', (string) $r->bearerToken());
        $del = $this->pdo->prepare('DELETE FROM auth_tokens WHERE user_id = ? AND token_hash != ?');
        $del->execute([$user['id'], $currentHash]);
        $this->logActivity((int) $user['id'], 'security', 'Changed account password');
        Response::ok(['message' => 'Password updated. Other sessions were signed out.']);
    }
}
