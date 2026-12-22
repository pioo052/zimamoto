<?php
declare(strict_types=1);

namespace Zimamoto\Controllers;

use Zimamoto\AiException;
use Zimamoto\ApiException;
use Zimamoto\Database;
use Zimamoto\ExamRepository;
use Zimamoto\Http\Request;
use Zimamoto\Http\Response;
use Zimamoto\Present;
use Zimamoto\Services\ExaminationGenerator;
use Zimamoto\Services\StudyNoteGenerator;
use Zimamoto\Validator;

final class AiController extends Controller
{
    private const GENERATOR_TYPES = ['mcq', 'true_false', 'short_answer'];

    public function status(Request $r): never
    {
        $this->user($r);
        $gemini = $this->gemini();
        Response::ok([
            'configured' => $gemini->isConfigured(),
            'model' => $gemini->isConfigured() ? $gemini->model() : null,
            'envFile' => (string) ($this->config['env_file'] ?? ''),
            'envFileFound' => (bool) ($this->config['env_file_found'] ?? false),
        ]);
    }

    /** Generate a draft examination with Gemini from selected study documents. */
    public function generateExam(Request $r): never
    {
        $user = $this->user($r);
        $this->rateLimit('ai', 'user:' . $user['id'], 'You have reached the AI generation limit for this hour.');
        $data = Validator::validate($r->body, [
            'subjectId' => 'required|integer|min:1',
            'documentIds' => 'required|array|min:1|max:20',
            'questionCount' => 'required|integer|min:3|max:30',
            'difficulty' => 'required|in:easy,medium,hard,advanced',
            'types' => 'required|array|min:1|max:3',
            'durationMinutes' => 'required|integer|min:5|max:300',
            'title' => 'nullable|string|max:160',
        ], ['documentIds' => 'Source documents', 'questionCount' => 'Number of questions', 'durationMinutes' => 'Time limit']);

        $types = array_values(array_unique(array_filter(array_map('strval', $data['types']), static fn($t) => in_array($t, self::GENERATOR_TYPES, true))));
        if ($types === []) {
            throw new ApiException(422, 'Please correct the highlighted fields.', ['types' => ['Choose at least one valid question type.']]);
        }
        $subject = $this->ownedSubject((int) $data['subjectId'], (int) $user['id']);
        $docIds = array_values(array_unique(array_map('intval', $data['documentIds'])));
        $docs = $this->usableDocuments((int) $user['id'], (int) $subject['id'], $docIds);

        $started = microtime(true);
        try {
            $questions = (new ExaminationGenerator($this->gemini()))->generate([
                'types' => $types,
                'questionCount' => (int) $data['questionCount'],
                'difficulty' => (string) $data['difficulty'],
            ], $docs);
        } catch (AiException $e) {
            $this->logAi((int) $user['id'], 'exam_generation', 'error', $e->getMessage(), (int) ((microtime(true) - $started) * 1000));
            throw $e;
        }
        $durationMs = (int) ((microtime(true) - $started) * 1000);

        $titleInput = isset($data['title']) && is_string($data['title']) ? trim(strip_tags($data['title'])) : '';
        $title = $titleInput !== '' ? mb_substr($titleInput, 0, 160) : $subject['name'] . ' — ' . ucfirst((string) $data['difficulty']) . ' Examination';
        $settings = [
            'questionCount' => (int) $data['questionCount'],
            'types' => $types,
            'sourceDocumentIds' => $docIds,
            'difficulty' => (string) $data['difficulty'],
        ];

        $examId = null;
        try {
            $examId = Database::transaction(function () use ($user, $subject, $title, $data, $settings, $questions): int {
                $now = Database::now();
                $stmt = $this->pdo->prepare(
                    'INSERT INTO exams (user_id, subject_id, title, description, status, difficulty, duration_minutes, generation_mode, settings_json, created_at, updated_at)
                     VALUES (?, ?, ?, NULL, \'draft\', ?, ?, \'ai\', ?, ?, ?)'
                );
                $stmt->execute([$user['id'], $subject['id'], $title, $data['difficulty'], $data['durationMinutes'], json_encode($settings, JSON_UNESCAPED_UNICODE), $now, $now]);
                $id = (int) $this->pdo->lastInsertId();
                ExamRepository::insertQuestions($this->pdo, $id, $questions);
                return $id;
            });
        } catch (\Throwable $e) {
            $this->logAi((int) $user['id'], 'exam_generation', 'error', mb_substr($e->getMessage(), 0, 300), $durationMs);
            throw $e;
        }
        $this->logAi((int) $user['id'], 'exam_generation', 'success', null, $durationMs);
        $this->logActivity((int) $user['id'], 'exam_generated', "Generated \"{$title}\" with " . count($questions) . ' questions using Gemini', (int) $subject['id'], $examId);

        $row = $this->ensureOwned(ExamRepository::find($this->pdo, (int) $examId, (int) $user['id']));
        Response::ok(ExamRepository::full($this->pdo, $row), 201);
    }

    /** Generate simplified study notes with Gemini. */
    public function generateNotes(Request $r): never
    {
        $user = $this->user($r);
        $this->rateLimit('ai', 'user:' . $user['id'], 'You have reached the AI generation limit for this hour.');
        $data = Validator::validate($r->body, [
            'subjectId' => 'required|integer|min:1',
            'documentIds' => 'required|array|min:1|max:10',
            'title' => 'nullable|string|max:160',
        ], ['documentIds' => 'Source documents']);
        $subject = $this->ownedSubject((int) $data['subjectId'], (int) $user['id']);
        $docIds = array_values(array_unique(array_map('intval', $data['documentIds'])));
        $docs = $this->usableDocuments((int) $user['id'], (int) $subject['id'], $docIds);

        $started = microtime(true);
        try {
            $note = (new StudyNoteGenerator($this->gemini()))->generate((string) $subject['name'], $docs);
        } catch (AiException $e) {
            $this->logAi((int) $user['id'], 'study_notes', 'error', $e->getMessage(), (int) ((microtime(true) - $started) * 1000));
            throw $e;
        }
        $durationMs = (int) ((microtime(true) - $started) * 1000);

        $titleInput = isset($data['title']) && is_string($data['title']) ? trim(strip_tags($data['title'])) : '';
        $title = $titleInput !== '' ? mb_substr($titleInput, 0, 160) : mb_substr($note['title'] !== '' ? $note['title'] : ($subject['name'] . ' — Study Notes'), 0, 160);
        $content = [
            'summary' => $note['summary'],
            'sections' => $note['sections'],
            'keyTerms' => $note['keyTerms'],
            'revisionHighlights' => $note['revisionHighlights'],
            'examples' => $note['examples'],
        ];
        $stmt = $this->pdo->prepare(
            'INSERT INTO study_notes (user_id, subject_id, title, content_json, source_document_ids_json, generation_mode, created_at) VALUES (?, ?, ?, ?, ?, \'ai\', ?)'
        );
        $stmt->execute([$user['id'], $subject['id'], $title, json_encode($content, JSON_UNESCAPED_UNICODE), json_encode($docIds), Database::now()]);
        $noteId = (int) $this->pdo->lastInsertId();
        $this->logAi((int) $user['id'], 'study_notes', 'success', null, $durationMs);
        $this->logActivity((int) $user['id'], 'study_notes', "Generated study notes \"{$title}\" with Gemini", (int) $subject['id']);
        Response::ok($this->fetchNote($noteId, (int) $user['id']), 201);
    }

    public function notesIndex(Request $r): never
    {
        $user = $this->user($r);
        $p = $this->paginate($r, 20, 50);
        $where = ['n.user_id = ?'];
        $params = [$user['id']];
        $subjectId = (int) ($r->queryParam('subjectId') ?? '0');
        if ($subjectId > 0) {
            $where[] = 'n.subject_id = ?';
            $params[] = $subjectId;
        }
        $whereSql = implode(' AND ', $where);
        $total = (int) $this->scalar("SELECT COUNT(*) FROM study_notes n WHERE {$whereSql}", $params);
        $stmt = $this->pdo->prepare(
            "SELECT n.*, s.name AS subject_name FROM study_notes n JOIN subjects s ON s.id = n.subject_id
             WHERE {$whereSql} ORDER BY n.created_at DESC, n.id DESC LIMIT ? OFFSET ?"
        );
        $stmt->execute([...$params, $p['perPage'], $p['offset']]);
        Response::paginated(array_map(static fn($row) => Present::note($row), $stmt->fetchAll()), $this->meta($p['page'], $p['perPage'], $total));
    }

    public function notesDestroy(Request $r, array $params): never
    {
        $user = $this->user($r);
        $id = (int) ($params['id'] ?? 0);
        $stmt = $this->pdo->prepare('SELECT * FROM study_notes WHERE id = ? AND user_id = ?');
        $stmt->execute([$id, $user['id']]);
        $note = $this->ensureOwned($stmt->fetch(), 'Study note not found.');
        $this->pdo->prepare('DELETE FROM study_notes WHERE id = ? AND user_id = ?')->execute([$id, $user['id']]);
        $this->logActivity((int) $user['id'], 'study_notes_deleted', "Deleted study notes \"{$note['title']}\"", (int) $note['subject_id']);
        Response::ok(['message' => 'Study notes deleted.']);
    }

    /** @return array<string, mixed> */
    private function fetchNote(int $id, int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT n.*, s.name AS subject_name FROM study_notes n JOIN subjects s ON s.id = n.subject_id WHERE n.id = ? AND n.user_id = ?');
        $stmt->execute([$id, $userId]);
        return Present::note($this->ensureOwned($stmt->fetch(), 'Study note not found.'));
    }

    /** @return array<string, mixed> */
    private function ownedSubject(int $subjectId, int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM subjects WHERE id = ? AND user_id = ?');
        $stmt->execute([$subjectId, $userId]);
        return $this->ensureOwned($stmt->fetch(), 'Subject not found.');
    }

    /**
     * @param list<int> $docIds
     * @return list<array{title: string, text: string}>
     */
    private function usableDocuments(int $userId, int $subjectId, array $docIds): array
    {
        $placeholders = implode(',', array_fill(0, count($docIds), '?'));
        $stmt = $this->pdo->prepare("SELECT * FROM documents WHERE user_id = ? AND subject_id = ? AND id IN ({$placeholders}) ORDER BY id ASC");
        $stmt->execute([$userId, $subjectId, ...$docIds]);
        $rows = $stmt->fetchAll();
        if (count($rows) !== count($docIds)) {
            throw new ApiException(422, 'Please correct the highlighted fields.', ['documentIds' => ['Select documents that belong to the chosen subject.']]);
        }
        $docs = [];
        foreach ($rows as $row) {
            if ($row['status'] === 'failed' || trim((string) $row['extracted_text']) === '') {
                throw new ApiException(422, 'Please correct the highlighted fields.', ['documentIds' => ["\"{$row['title']}\" has no readable text. Remove it or upload a readable document."]]);
            }
            $docs[] = ['title' => (string) $row['title'], 'text' => (string) $row['extracted_text']];
        }
        return $docs;
    }
}
