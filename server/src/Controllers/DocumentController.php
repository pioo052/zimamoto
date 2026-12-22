<?php
declare(strict_types=1);

namespace Zimamoto\Controllers;

use Zimamoto\ApiException;
use Zimamoto\Database;
use Zimamoto\Http\Request;
use Zimamoto\Http\Response;
use Zimamoto\Present;
use Zimamoto\Services\DocumentTextExtractor;
use Zimamoto\Validator;

final class DocumentController extends Controller
{
    private const MAX_PASTE_CHARS = 500000;
    private const MAX_STORED_CHARS = 500000;

    public function index(Request $r): never
    {
        $user = $this->user($r);
        $p = $this->paginate($r, 20, 100);
        $where = ['d.user_id = ?'];
        $params = [$user['id']];
        $subjectId = (int) ($r->queryParam('subjectId') ?? '0');
        if ($subjectId > 0) {
            $where[] = 'd.subject_id = ?';
            $params[] = $subjectId;
        }
        $search = trim((string) $r->queryParam('search', ''));
        if ($search !== '') {
            $where[] = "(d.title LIKE ? ESCAPE '!' OR COALESCE(d.original_name, '') LIKE ? ESCAPE '!')";
            $like = $this->likePattern($search);
            array_push($params, $like, $like);
        }
        $status = $r->queryParam('status', '');
        if (in_array($status, ['ready', 'partial', 'failed'], true)) {
            $where[] = 'd.status = ?';
            $params[] = $status;
        }
        $whereSql = implode(' AND ', $where);
        $total = (int) $this->scalar("SELECT COUNT(*) FROM documents d WHERE {$whereSql}", $params);
        $stmt = $this->pdo->prepare(
            "SELECT d.*, s.name AS subject_name FROM documents d JOIN subjects s ON s.id = d.subject_id
             WHERE {$whereSql} ORDER BY d.created_at DESC, d.id DESC LIMIT ? OFFSET ?"
        );
        $stmt->execute([...$params, $p['perPage'], $p['offset']]);
        $items = array_map(static fn($row) => Present::document($row), $stmt->fetchAll());
        Response::paginated($items, $this->meta($p['page'], $p['perPage'], $total));
    }

    public function show(Request $r, array $params): never
    {
        $user = $this->user($r);
        $row = $this->fetchOne((int) ($params['id'] ?? 0), (int) $user['id']);
        Response::ok(Present::document($row, true));
    }

    public function store(Request $r): never
    {
        $user = $this->user($r);
        $subjectId = (int) ($r->input('subjectId') ?? 0);
        $subject = $this->ownedSubject($subjectId, (int) $user['id']);

        $file = $r->files['file'] ?? null;
        if (is_array($file) && isset($file['error']) && (int) $file['error'] !== UPLOAD_ERR_NO_FILE) {
            $this->storeUpload($r, $user, $subject, $file);
        }
        $this->storePaste($r, $user, $subject);
    }

    public function destroy(Request $r, array $params): never
    {
        $user = $this->user($r);
        $id = (int) ($params['id'] ?? 0);
        $row = $this->fetchOne($id, (int) $user['id']);
        if (!empty($row['storage_path'])) {
            $path = rtrim((string) $this->config['storage_path'], '/') . '/' . $row['storage_path'];
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $stmt = $this->pdo->prepare('DELETE FROM documents WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $user['id']]);
        $this->logActivity((int) $user['id'], 'document_deleted', "Deleted study document \"{$row['title']}\"", (int) $row['subject_id']);
        Response::ok(['message' => 'Document deleted.']);
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $subject
     * @param array<string, mixed> $file
     */
    private function storeUpload(Request $r, array $user, array $subject, array $file): never
    {
        $maxBytes = (int) $this->config['max_upload_bytes'];
        if (!is_uploaded_file((string) $file['tmp_name'])) {
            throw new ApiException(422, 'The upload did not complete. Please try again.', ['file' => ['The upload did not complete. Please try again.']]);
        }
        $code = (int) $file['error'];
        if ($code === UPLOAD_ERR_INI_SIZE || $code === UPLOAD_ERR_FORM_SIZE) {
            throw new ApiException(422, 'This file is too large. Maximum size is 10 MB.', ['file' => ['This file is too large. Maximum size is 10 MB.']]);
        }
        if ($code !== UPLOAD_ERR_OK) {
            throw new ApiException(422, 'The file could not be uploaded. Please try again.', ['file' => ['The file could not be uploaded. Please try again.']]);
        }
        $size = (int) filesize((string) $file['tmp_name']);
        if ($size <= 0) {
            throw new ApiException(422, 'This file is empty.', ['file' => ['This file is empty.']]);
        }
        if ($size > $maxBytes) {
            $mb = (int) round($maxBytes / 1048576);
            throw new ApiException(422, "This file is too large. Maximum size is {$mb} MB.", ['file' => ["This file is too large. Maximum size is {$mb} MB."]]);
        }
        $originalName = basename(str_replace('\\', '/', (string) $file['name']));
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $allowed = (array) $this->config['allowed_upload_extensions'];
        if ($ext === '' || !in_array($ext, $allowed, true)) {
            throw new ApiException(422, 'Unsupported file type. Upload PDF, DOCX, TXT, MD, CSV, JSON or HTML.', ['file' => ['Unsupported file type. Upload PDF, DOCX, TXT, MD, CSV, JSON or HTML.']]);
        }
        $head = (string) file_get_contents((string) $file['tmp_name'], false, null, 0, 8);
        if ($ext === 'pdf' && !str_starts_with(ltrim($head), '%PDF')) {
            throw new ApiException(422, 'This file is not a valid PDF document.', ['file' => ['This file is not a valid PDF document.']]);
        }

        $relative = $user['id'] . '/' . bin2hex(random_bytes(12)) . '.' . $ext;
        $storage = rtrim((string) $this->config['storage_path'], '/');
        $targetDir = $storage . '/' . $user['id'];
        if (!is_dir($targetDir) && !@mkdir($targetDir, 0775, true) && !is_dir($targetDir)) {
            throw new ApiException(500, 'The server could not store the upload right now.');
        }
        $target = $storage . '/' . $relative;
        if (!move_uploaded_file((string) $file['tmp_name'], $target)) {
            throw new ApiException(500, 'The file could not be stored on the server.');
        }
        @chmod($target, 0640);

        $mime = 'application/octet-stream';
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $detected = finfo_file($finfo, $target);
                if (is_string($detected) && $detected !== '') {
                    $mime = $detected;
                }
            }
        }

        $result = (new DocumentTextExtractor())->extract($target, $ext);
        $text = $result['status'] === 'failed' ? '' : mb_substr($result['text'], 0, self::MAX_STORED_CHARS);
        $title = $this->cleanTitle($r->input('title'), pathinfo($originalName, PATHINFO_FILENAME));

        $id = $this->insertDocument([
            'user_id' => (int) $user['id'],
            'subject_id' => (int) $subject['id'],
            'title' => $title,
            'original_name' => mb_substr($originalName, 0, 255),
            'mime_type' => $mime,
            'size_bytes' => $size,
            'storage_path' => $relative,
            'source' => 'upload',
            'status' => $result['status'],
            'error_message' => $result['message'],
            'extracted_text' => $text,
            'char_count' => mb_strlen($text),
        ]);
        $this->logActivity((int) $user['id'], 'document_uploaded', "Uploaded \"{$title}\" to {$subject['name']}", (int) $subject['id']);
        Response::ok(Present::document($this->fetchOne($id, (int) $user['id'])), 201);
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $subject
     */
    private function storePaste(Request $r, array $user, array $subject): never
    {
        $data = Validator::validate($r->body, [
            'title' => 'required|string|max:140',
            'content' => 'required|string|min:20|max:' . self::MAX_PASTE_CHARS,
        ], ['content' => 'Study text']);
        $text = trim(str_replace(["\r\n", "\r"], "\n", (string) $data['content']));
        if (mb_strlen($text) < 20) {
            throw new ApiException(422, 'Please correct the highlighted fields.', ['content' => ['Add at least 20 characters of study text.']]);
        }
        $title = $this->cleanTitle($data['title'], 'Pasted notes');
        $stored = mb_substr($text, 0, self::MAX_STORED_CHARS);
        $id = $this->insertDocument([
            'user_id' => (int) $user['id'],
            'subject_id' => (int) $subject['id'],
            'title' => $title,
            'original_name' => null,
            'mime_type' => 'text/plain',
            'size_bytes' => strlen($text),
            'storage_path' => null,
            'source' => 'paste',
            'status' => mb_strlen($text) > self::MAX_STORED_CHARS ? 'partial' : 'ready',
            'error_message' => mb_strlen($text) > self::MAX_STORED_CHARS ? 'The text was longer than the storage limit and was shortened.' : null,
            'extracted_text' => $stored,
            'char_count' => mb_strlen($stored),
        ]);
        $this->logActivity((int) $user['id'], 'document_pasted', "Added text notes \"{$title}\" to {$subject['name']}", (int) $subject['id']);
        Response::ok(Present::document($this->fetchOne($id, (int) $user['id'])), 201);
    }

    private function cleanTitle(mixed $input, string $fallback): string
    {
        $title = is_string($input) ? trim(preg_replace('/\s+/u', ' ', strip_tags($input)) ?? '') : '';
        if ($title === '') {
            $title = trim(preg_replace('/\s+/u', ' ', strip_tags($fallback)) ?? '');
        }
        if ($title === '') {
            $title = 'Untitled document';
        }
        return mb_substr($title, 0, 140);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function insertDocument(array $data): int
    {
        $now = Database::now();
        $stmt = $this->pdo->prepare(
            'INSERT INTO documents (user_id, subject_id, title, original_name, mime_type, size_bytes, storage_path, source, status, error_message, extracted_text, char_count, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $data['user_id'], $data['subject_id'], $data['title'], $data['original_name'], $data['mime_type'], $data['size_bytes'],
            $data['storage_path'], $data['source'], $data['status'], $data['error_message'], $data['extracted_text'], $data['char_count'], $now, $now,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /** @return array<string, mixed> */
    private function fetchOne(int $id, int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT d.*, s.name AS subject_name FROM documents d JOIN subjects s ON s.id = d.subject_id WHERE d.id = ? AND d.user_id = ?');
        $stmt->execute([$id, $userId]);
        return $this->ensureOwned($stmt->fetch(), 'Document not found.');
    }

    /** @return array<string, mixed> */
    private function ownedSubject(int $subjectId, int $userId): array
    {
        if ($subjectId <= 0) {
            throw new ApiException(422, 'Please correct the highlighted fields.', ['subjectId' => ['Choose a subject for this document.']]);
        }
        $stmt = $this->pdo->prepare('SELECT * FROM subjects WHERE id = ? AND user_id = ?');
        $stmt->execute([$subjectId, $userId]);
        return $this->ensureOwned($stmt->fetch(), 'Subject not found.');
    }
}
