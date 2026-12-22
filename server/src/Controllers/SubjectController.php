<?php
declare(strict_types=1);

namespace Zimamoto\Controllers;

use Zimamoto\ApiException;
use Zimamoto\Database;
use Zimamoto\ExamRepository;
use Zimamoto\Http\Request;
use Zimamoto\Http\Response;
use Zimamoto\Present;
use Zimamoto\Validator;

final class SubjectController extends Controller
{
    private const SELECT = 'SELECT s.*,
        (SELECT COUNT(*) FROM documents d WHERE d.subject_id = s.id) AS document_count,
        (SELECT COUNT(*) FROM exams e WHERE e.subject_id = s.id) AS exam_count,
        (SELECT COUNT(*) FROM exams e WHERE e.subject_id = s.id AND e.status = \'published\') AS published_exam_count,
        (SELECT COUNT(*) FROM exam_attempts a JOIN exams e ON e.id = a.exam_id WHERE e.subject_id = s.id AND a.status = \'submitted\') AS attempt_count,
        (SELECT AVG(a.percentage) FROM exam_attempts a JOIN exams e ON e.id = a.exam_id WHERE e.subject_id = s.id AND a.status = \'submitted\') AS average_percentage
        FROM subjects s';

    public function index(Request $r): never
    {
        $user = $this->user($r);
        $p = $this->paginate($r, 50, 100);
        $archived = $r->queryParam('archived', 'active');
        $search = trim((string) $r->queryParam('search', ''));
        $sort = $r->queryParam('sort', 'recent');

        $where = ['s.user_id = ?'];
        $params = [$user['id']];
        if ($archived === 'only') {
            $where[] = 's.archived_at IS NOT NULL';
        } elseif ($archived === 'all') {
            // no filter
        } else {
            $where[] = 's.archived_at IS NULL';
        }
        if ($search !== '') {
            $where[] = "(s.name LIKE ? ESCAPE '!' OR COALESCE(s.code, '') LIKE ? ESCAPE '!' OR COALESCE(s.description, '') LIKE ? ESCAPE '!')";
            $like = $this->likePattern($search);
            array_push($params, $like, $like, $like);
        }
        $whereSql = implode(' AND ', $where);
        $order = $sort === 'name' ? $this->nameExpression('s.name') . ' ASC' : 's.updated_at DESC, s.id DESC';

        $total = (int) $this->scalar("SELECT COUNT(*) FROM subjects s WHERE {$whereSql}", $params);
        $stmt = $this->pdo->prepare(self::SELECT . " WHERE {$whereSql} ORDER BY {$order} LIMIT ? OFFSET ?");
        $stmt->execute([...$params, $p['perPage'], $p['offset']]);
        $items = array_map([Present::class, 'subject'], $stmt->fetchAll());

        Response::paginated($items, $this->meta($p['page'], $p['perPage'], $total) + [
            'activeCount' => (int) $this->scalar('SELECT COUNT(*) FROM subjects WHERE user_id = ? AND archived_at IS NULL', [$user['id']]),
            'archivedCount' => (int) $this->scalar('SELECT COUNT(*) FROM subjects WHERE user_id = ? AND archived_at IS NOT NULL', [$user['id']]),
        ]);
    }

    public function store(Request $r): never
    {
        $user = $this->user($r);
        $data = $this->validated($r->body);
        $this->assertUniqueName((int) $user['id'], $data['name'], null);
        $now = Database::now();
        $stmt = $this->pdo->prepare('INSERT INTO subjects (user_id, name, code, description, academic_year, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$user['id'], $data['name'], $data['code'], $data['description'], $data['academicYear'], $now, $now]);
        $row = $this->fetchOne((int) $this->pdo->lastInsertId(), (int) $user['id']);
        $this->logActivity((int) $user['id'], 'subject_created', "Created subject \"{$data['name']}\"", (int) $row['id']);
        Response::ok(Present::subject($row), 201);
    }

    public function show(Request $r, array $params): never
    {
        $user = $this->user($r);
        $row = $this->fetchOne($this->id($params), (int) $user['id']);
        $docs = $this->pdo->prepare('SELECT * FROM documents WHERE subject_id = ? AND user_id = ? ORDER BY created_at DESC LIMIT 8');
        $docs->execute([$row['id'], $user['id']]);
        $exams = $this->pdo->prepare(ExamRepository::SELECT . ' WHERE e.subject_id = ? AND e.user_id = ? ORDER BY e.updated_at DESC LIMIT 8');
        $exams->execute([$row['id'], $user['id']]);
        $payload = Present::subject($row);
        $payload['recentDocuments'] = array_map(fn($d) => Present::document($d), $docs->fetchAll());
        $payload['recentExams'] = array_map(fn($e) => Present::exam($e), $exams->fetchAll());
        $payload['noteCount'] = (int) $this->scalar('SELECT COUNT(*) FROM study_notes WHERE subject_id = ? AND user_id = ?', [$row['id'], $user['id']]);
        Response::ok($payload);
    }

    public function update(Request $r, array $params): never
    {
        $user = $this->user($r);
        $id = $this->id($params);
        $this->fetchOne($id, (int) $user['id']);
        $data = $this->validated($r->body);
        $this->assertUniqueName((int) $user['id'], $data['name'], $id);
        $stmt = $this->pdo->prepare('UPDATE subjects SET name = ?, code = ?, description = ?, academic_year = ?, updated_at = ? WHERE id = ? AND user_id = ?');
        $stmt->execute([$data['name'], $data['code'], $data['description'], $data['academicYear'], Database::now(), $id, $user['id']]);
        Response::ok(Present::subject($this->fetchOne($id, (int) $user['id'])));
    }

    public function archive(Request $r, array $params): never
    {
        $user = $this->user($r);
        $id = $this->id($params);
        $row = $this->fetchOne($id, (int) $user['id']);
        if ($row['archived_at'] === null) {
            $stmt = $this->pdo->prepare('UPDATE subjects SET archived_at = ?, updated_at = ? WHERE id = ? AND user_id = ?');
            $stmt->execute([Database::now(), Database::now(), $id, $user['id']]);
            $this->logActivity((int) $user['id'], 'subject_archived', "Archived subject \"{$row['name']}\"", $id);
        }
        Response::ok(Present::subject($this->fetchOne($id, (int) $user['id'])));
    }

    public function restore(Request $r, array $params): never
    {
        $user = $this->user($r);
        $id = $this->id($params);
        $row = $this->fetchOne($id, (int) $user['id']);
        if ($row['archived_at'] !== null) {
            $this->assertUniqueName((int) $user['id'], (string) $row['name'], $id);
            $stmt = $this->pdo->prepare('UPDATE subjects SET archived_at = NULL, updated_at = ? WHERE id = ? AND user_id = ?');
            $stmt->execute([Database::now(), $id, $user['id']]);
        }
        Response::ok(Present::subject($this->fetchOne($id, (int) $user['id'])));
    }

    public function destroy(Request $r, array $params): never
    {
        $user = $this->user($r);
        $id = $this->id($params);
        $row = $this->fetchOne($id, (int) $user['id']);
        $submitted = (int) $this->scalar(
            'SELECT COUNT(*) FROM exam_attempts a JOIN exams e ON e.id = a.exam_id WHERE e.subject_id = ? AND a.status = \'submitted\'',
            [$id]
        );
        if ($submitted > 0) {
            throw new ApiException(409, 'This subject has recorded examination results. Archive it instead so your history stays intact.', [], 'SUBJECT_HAS_RESULTS');
        }
        // Remove stored files before the rows cascade away.
        $docs = $this->pdo->prepare('SELECT storage_path FROM documents WHERE subject_id = ? AND user_id = ?');
        $docs->execute([$id, $user['id']]);
        $storage = rtrim((string) $this->config['storage_path'], '/');
        foreach ($docs->fetchAll() as $doc) {
            if (!empty($doc['storage_path'])) {
                $path = $storage . '/' . $doc['storage_path'];
                if (is_file($path)) {
                    @unlink($path);
                }
            }
        }
        $stmt = $this->pdo->prepare('DELETE FROM subjects WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $user['id']]);
        $this->logActivity((int) $user['id'], 'subject_deleted', "Deleted subject \"{$row['name']}\"");
        Response::ok(['message' => 'Subject deleted.']);
    }

    /**
     * @param array<string, mixed> $body
     * @return array{name: string, code: ?string, description: ?string, academicYear: ?string}
     */
    private function validated(array $body): array
    {
        $data = Validator::validate($body, [
            'name' => 'required|string|min:2|max:120',
            'code' => 'nullable|string|max:30',
            'description' => 'nullable|string|max:2000',
            'academicYear' => 'nullable|string|max:30',
        ]);
        $name = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $data['name'])) ?? (string) $data['name']);
        if (mb_strlen($name) < 2) {
            throw new ApiException(422, 'Please correct the highlighted fields.', ['name' => ['Subject name must be at least 2 characters.']]);
        }
        return [
            'name' => $name,
            'code' => $data['code'] !== null ? mb_strtoupper(trim(strip_tags((string) $data['code']))) : null,
            'description' => $data['description'] !== null ? trim(strip_tags((string) $data['description'])) : null,
            'academicYear' => $data['academicYear'] !== null ? trim(strip_tags((string) $data['academicYear'])) : null,
        ];
    }

    private function assertUniqueName(int $userId, string $name, ?int $ignoreId): void
    {
        $sql = 'SELECT id FROM subjects WHERE user_id = ? AND name = ?' . (Database::isMysql() ? '' : ' COLLATE NOCASE') . ' AND archived_at IS NULL';
        $params = [$userId, $name];
        if ($ignoreId !== null) {
            $sql .= ' AND id != ?';
            $params[] = $ignoreId;
        }
        if ($this->scalar($sql, $params) !== false) {
            throw new ApiException(422, 'Please correct the highlighted fields.', ['name' => ['You already have an active subject with this name.']]);
        }
    }

    /** Case-insensitive name comparison for ORDER BY (SQLite needs COLLATE NOCASE; MySQL columns are already case-insensitive). */
    private function nameExpression(string $column): string
    {
        return Database::isMysql() ? $column : $column . ' COLLATE NOCASE';
    }

    /** @return array<string, mixed> */
    private function fetchOne(int $id, int $userId): array
    {
        $stmt = $this->pdo->prepare(self::SELECT . ' WHERE s.id = ? AND s.user_id = ?');
        $stmt->execute([$id, $userId]);
        return $this->ensureOwned($stmt->fetch(), 'Subject not found.');
    }

    /** @param array<string, string> $params */
    private function id(array $params): int
    {
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0) {
            throw new ApiException(404, 'Subject not found.');
        }
        return $id;
    }
}
