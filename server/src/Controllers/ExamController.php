<?php
declare(strict_types=1);

namespace Zimamoto\Controllers;

use PDOException;
use Zimamoto\AiException;
use Zimamoto\ApiException;
use Zimamoto\Database;
use Zimamoto\ExamRepository;
use Zimamoto\Http\Request;
use Zimamoto\Http\Response;
use Zimamoto\Present;
use Zimamoto\Services\ExaminationGenerator;
use Zimamoto\Validator;

final class ExamController extends Controller
{
    public function index(Request $r): never
    {
        $user = $this->user($r);
        $p = $this->paginate($r, 20, 100);
        $where = ['e.user_id = ?'];
        $params = [$user['id']];
        $status = $r->queryParam('status', '');
        if (in_array($status, ['draft', 'published'], true)) {
            $where[] = 'e.status = ?';
            $params[] = $status;
        }
        $subjectId = (int) ($r->queryParam('subjectId') ?? '0');
        if ($subjectId > 0) {
            $where[] = 'e.subject_id = ?';
            $params[] = $subjectId;
        }
        $search = trim((string) $r->queryParam('search', ''));
        if ($search !== '') {
            $where[] = "e.title LIKE ? ESCAPE '!'";
            $params[] = $this->likePattern($search);
        }
        $whereSql = implode(' AND ', $where);
        $total = (int) $this->scalar("SELECT COUNT(*) FROM exams e WHERE {$whereSql}", $params);
        $stmt = $this->pdo->prepare(
            "SELECT e.*, s.name AS subject_name,
                (SELECT COUNT(*) FROM exam_questions q WHERE q.exam_id = e.id) AS question_count,
                (SELECT COALESCE(SUM(q.marks), 0) FROM exam_questions q WHERE q.exam_id = e.id) AS total_marks,
                (SELECT COUNT(*) FROM exam_attempts a WHERE a.exam_id = e.id AND a.status = 'submitted') AS attempt_count,
                (SELECT MAX(a.percentage) FROM exam_attempts a WHERE a.exam_id = e.id AND a.status = 'submitted') AS best_percentage
             FROM exams e LEFT JOIN subjects s ON s.id = e.subject_id
             WHERE {$whereSql} ORDER BY e.updated_at DESC, e.id DESC LIMIT ? OFFSET ?"
        );
        $stmt->execute([...$params, $p['perPage'], $p['offset']]);
        Response::paginated(array_map(static fn($row) => Present::exam($row), $stmt->fetchAll()), $this->meta($p['page'], $p['perPage'], $total));
    }

    public function store(Request $r): never
    {
        $user = $this->user($r);
        $data = $this->validatedExam($r->body);
        $this->assertSubjectOwned($data['subjectId'], (int) $user['id']);
        $now = Database::now();
        $stmt = $this->pdo->prepare(
            'INSERT INTO exams (user_id, subject_id, title, description, status, difficulty, duration_minutes, generation_mode, created_at, updated_at)
             VALUES (?, ?, ?, ?, \'draft\', ?, ?, \'manual\', ?, ?)'
        );
        $stmt->execute([$user['id'], $data['subjectId'], $data['title'], $data['description'], $data['difficulty'], $data['durationMinutes'], $now, $now]);
        $id = (int) $this->pdo->lastInsertId();
        $this->logActivity((int) $user['id'], 'exam_created', "Created draft examination \"{$data['title']}\"", $data['subjectId'], $id);
        $row = $this->ownedExam($id, (int) $user['id']);
        Response::ok(Present::exam($row, []), 201);
    }

    public function show(Request $r, array $params): never
    {
        $user = $this->user($r);
        $row = $this->ownedExam((int) ($params['id'] ?? 0), (int) $user['id']);
        Response::ok(ExamRepository::full($this->pdo, $row));
    }

    public function update(Request $r, array $params): never
    {
        $user = $this->user($r);
        $row = $this->ownedExam((int) ($params['id'] ?? 0), (int) $user['id']);
        $data = $this->validatedExam($r->body);
        $this->assertSubjectOwned($data['subjectId'], (int) $user['id']);

        $submitted = (int) $this->scalar("SELECT COUNT(*) FROM exam_attempts WHERE exam_id = ? AND status = 'submitted'", [$row['id']]);
        if ($submitted > 0) {
            $errors = [];
            if ((int) ($row['duration_minutes'] ?? 0) !== $data['durationMinutes']) {
                $errors['durationMinutes'][] = 'The time limit cannot change after students have submitted attempts.';
            }
            if ((string) $row['difficulty'] !== $data['difficulty']) {
                $errors['difficulty'][] = 'The difficulty cannot change after students have submitted attempts.';
            }
            if (($row['subject_id'] !== null ? (int) $row['subject_id'] : null) !== $data['subjectId']) {
                $errors['subjectId'][] = 'The subject cannot change after students have submitted attempts.';
            }
            if ($errors !== []) {
                throw new ApiException(422, 'Some settings are locked because this examination has results.', $errors);
            }
        }
        $stmt = $this->pdo->prepare('UPDATE exams SET subject_id = ?, title = ?, description = ?, difficulty = ?, duration_minutes = ?, updated_at = ? WHERE id = ? AND user_id = ?');
        $stmt->execute([$data['subjectId'], $data['title'], $data['description'], $data['difficulty'], $data['durationMinutes'], Database::now(), $row['id'], $user['id']]);
        Response::ok(ExamRepository::full($this->pdo, $this->ownedExam((int) $row['id'], (int) $user['id'])));
    }

    public function destroy(Request $r, array $params): never
    {
        $user = $this->user($r);
        $row = $this->ownedExam((int) ($params['id'] ?? 0), (int) $user['id']);
        $attempts = (int) $this->scalar('SELECT COUNT(*) FROM exam_attempts WHERE exam_id = ?', [$row['id']]);
        if ($attempts > 0) {
            throw new ApiException(409, 'This examination has attempts linked to it. Delete it only if you accept that those attempts and results are removed.', [], 'EXAM_HAS_ATTEMPTS');
        }
        $stmt = $this->pdo->prepare('DELETE FROM exams WHERE id = ? AND user_id = ?');
        $stmt->execute([$row['id'], $user['id']]);
        $this->logActivity((int) $user['id'], 'exam_deleted', "Deleted examination \"{$row['title']}\"", $row['subject_id'] !== null ? (int) $row['subject_id'] : null);
        Response::ok(['message' => 'Examination deleted.']);
    }

    /** Delete an examination together with its attempts (explicit user confirmation required). */
    public function forceDestroy(Request $r, array $params): never
    {
        $user = $this->user($r);
        $row = $this->ownedExam((int) ($params['id'] ?? 0), (int) $user['id']);
        $stmt = $this->pdo->prepare('DELETE FROM exams WHERE id = ? AND user_id = ?');
        $stmt->execute([$row['id'], $user['id']]);
        $this->logActivity((int) $user['id'], 'exam_deleted', "Deleted examination \"{$row['title']}\" with its attempts", $row['subject_id'] !== null ? (int) $row['subject_id'] : null);
        Response::ok(['message' => 'Examination and its attempts were deleted.']);
    }

    public function publish(Request $r, array $params): never
    {
        $user = $this->user($r);
        $row = $this->ownedExam((int) ($params['id'] ?? 0), (int) $user['id']);
        if ($row['status'] === 'published') {
            throw new ApiException(422, 'This examination is already published.');
        }
        $questions = ExamRepository::questions($this->pdo, (int) $row['id']);
        if ($questions === []) {
            throw new ApiException(422, 'Add at least one question before publishing.', ['questions' => ['Add at least one question before publishing.']]);
        }
        $problems = [];
        foreach ($questions as $q) {
            foreach ($this->questionProblems($q) as $problem) {
                $problems[] = 'Q' . $q['position'] . ': ' . $problem;
            }
        }
        if ($problems !== []) {
            throw new ApiException(422, 'Fix these question problems before publishing.', ['questions' => $problems]);
        }
        $now = Database::now();
        $stmt = $this->pdo->prepare("UPDATE exams SET status = 'published', published_at = ?, updated_at = ? WHERE id = ? AND user_id = ?");
        $stmt->execute([$now, $now, $row['id'], $user['id']]);
        $this->logActivity((int) $user['id'], 'exam_published', "Published examination \"{$row['title']}\"", $row['subject_id'] !== null ? (int) $row['subject_id'] : null, (int) $row['id']);
        Response::ok(ExamRepository::full($this->pdo, $this->ownedExam((int) $row['id'], (int) $user['id'])));
    }

    public function unpublish(Request $r, array $params): never
    {
        $user = $this->user($r);
        $row = $this->ownedExam((int) ($params['id'] ?? 0), (int) $user['id']);
        if ($row['status'] !== 'published') {
            throw new ApiException(422, 'This examination is already a draft.');
        }
        $attempts = (int) $this->scalar('SELECT COUNT(*) FROM exam_attempts WHERE exam_id = ?', [$row['id']]);
        if ($attempts > 0) {
            throw new ApiException(409, 'Students have already started this examination, so it cannot return to draft.', [], 'EXAM_HAS_ATTEMPTS');
        }
        $stmt = $this->pdo->prepare("UPDATE exams SET status = 'draft', published_at = NULL, updated_at = ? WHERE id = ? AND user_id = ?");
        $stmt->execute([Database::now(), $row['id'], $user['id']]);
        Response::ok(ExamRepository::full($this->pdo, $this->ownedExam((int) $row['id'], (int) $user['id'])));
    }

    public function addQuestion(Request $r, array $params): never
    {
        $user = $this->user($r);
        $exam = $this->ownedExam((int) ($params['id'] ?? 0), (int) $user['id']);
        $this->requireDraft($exam);
        $q = $this->validatedQuestion($r->body);
        $position = (int) $this->scalar('SELECT COALESCE(MAX(position), 0) + 1 FROM exam_questions WHERE exam_id = ?', [$exam['id']]);
        $now = Database::now();
        $stmt = $this->pdo->prepare(
            'INSERT INTO exam_questions (exam_id, position, type, question_text, options_json, correct_answer, explanation, difficulty, marks, source_reference, grading_mode, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$exam['id'], $position, $q['type'], $q['questionText'], json_encode($q['options'], JSON_UNESCAPED_UNICODE), $q['correctAnswer'], $q['explanation'], $q['difficulty'], $q['marks'], $q['sourceReference'], $q['gradingMode'], $now, $now]);
        // Read the new id before any other query: MySQL resets LAST_INSERT_ID() after later statements.
        $qid = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('UPDATE exams SET updated_at = ? WHERE id = ?')->execute([$now, $exam['id']]);
        $row = $this->pdo->prepare('SELECT * FROM exam_questions WHERE id = ?');
        $row->execute([$qid]);
        Response::ok(Present::question($this->ensureOwned($row->fetch())), 201);
    }

    public function updateQuestion(Request $r, array $params): never
    {
        $user = $this->user($r);
        $exam = $this->ownedExam((int) ($params['id'] ?? 0), (int) $user['id']);
        $this->requireDraft($exam);
        $qid = (int) ($params['qid'] ?? 0);
        $question = $this->ownedQuestion((int) $exam['id'], $qid);
        $q = $this->validatedQuestion($r->body);
        $now = Database::now();
        $stmt = $this->pdo->prepare(
            'UPDATE exam_questions SET type = ?, question_text = ?, options_json = ?, correct_answer = ?, explanation = ?, difficulty = ?, marks = ?, source_reference = ?, grading_mode = ?, updated_at = ?
             WHERE id = ? AND exam_id = ?'
        );
        $stmt->execute([$q['type'], $q['questionText'], json_encode($q['options'], JSON_UNESCAPED_UNICODE), $q['correctAnswer'], $q['explanation'], $q['difficulty'], $q['marks'], $q['sourceReference'], $q['gradingMode'], $now, $question['id'], $exam['id']]);
        $this->pdo->prepare('UPDATE exams SET updated_at = ? WHERE id = ?')->execute([$now, $exam['id']]);
        $row = $this->pdo->prepare('SELECT * FROM exam_questions WHERE id = ?');
        $row->execute([$question['id']]);
        Response::ok(Present::question($this->ensureOwned($row->fetch())));
    }

    public function deleteQuestion(Request $r, array $params): never
    {
        $user = $this->user($r);
        $exam = $this->ownedExam((int) ($params['id'] ?? 0), (int) $user['id']);
        $this->requireDraft($exam);
        $question = $this->ownedQuestion((int) $exam['id'], (int) ($params['qid'] ?? 0));
        Database::transaction(function () use ($exam, $question): void {
            $this->pdo->prepare('DELETE FROM exam_questions WHERE id = ? AND exam_id = ?')->execute([$question['id'], $exam['id']]);
            $this->renumber((int) $exam['id']);
            $this->pdo->prepare('UPDATE exams SET updated_at = ? WHERE id = ?')->execute([Database::now(), $exam['id']]);
        });
        Response::ok(ExamRepository::full($this->pdo, $this->ownedExam((int) $exam['id'], (int) $user['id'])));
    }

    public function regenerateQuestion(Request $r, array $params): never
    {
        $user = $this->user($r);
        $this->rateLimit('ai', 'user:' . $user['id'], 'You have reached the AI generation limit for this hour.');
        $exam = $this->ownedExam((int) ($params['id'] ?? 0), (int) $user['id']);
        $this->requireDraft($exam);
        $target = $this->ownedQuestion((int) $exam['id'], (int) ($params['qid'] ?? 0));
        $docs = $this->sourceDocuments($exam);
        if ($docs === []) {
            throw new ApiException(422, 'No readable source documents are linked to this examination. Upload material to its subject first.', [], 'NO_SOURCE_DOCUMENTS');
        }
        $questions = ExamRepository::questions($this->pdo, (int) $exam['id']);
        $avoid = [];
        foreach ($questions as $q) {
            if ((int) $q['id'] !== (int) $target['id']) {
                $avoid[] = (string) $q['question_text'];
            }
        }
        $started = microtime(true);
        $generator = new ExaminationGenerator($this->gemini());
        try {
            $new = $generator->generateOne((string) $target['type'], (string) $target['difficulty'], (int) $target['marks'], $docs, $avoid);
        } catch (AiException $e) {
            $this->logAi((int) $user['id'], 'regenerate_question', 'error', $e->getMessage(), (int) ((microtime(true) - $started) * 1000));
            throw $e;
        }
        $this->logAi((int) $user['id'], 'regenerate_question', 'success', null, (int) ((microtime(true) - $started) * 1000));
        $now = Database::now();
        $stmt = $this->pdo->prepare(
            'UPDATE exam_questions SET question_text = ?, options_json = ?, correct_answer = ?, explanation = ?, difficulty = ?, source_reference = ?, grading_mode = ?, updated_at = ? WHERE id = ? AND exam_id = ?'
        );
        $stmt->execute([$new['questionText'], json_encode($new['options'], JSON_UNESCAPED_UNICODE), $new['correctAnswer'], $new['explanation'], $new['difficulty'], $new['sourceReference'], $new['gradingMode'], $now, $target['id'], $exam['id']]);
        $this->pdo->prepare('UPDATE exams SET updated_at = ? WHERE id = ?')->execute([$now, $exam['id']]);
        Response::ok(ExamRepository::full($this->pdo, $this->ownedExam((int) $exam['id'], (int) $user['id'])));
    }

    public function regenerateExam(Request $r, array $params): never
    {
        $user = $this->user($r);
        $this->rateLimit('ai', 'user:' . $user['id'], 'You have reached the AI generation limit for this hour.');
        $exam = $this->ownedExam((int) ($params['id'] ?? 0), (int) $user['id']);
        $this->requireDraft($exam);
        if ($exam['generation_mode'] !== 'ai') {
            throw new ApiException(422, 'Only AI-generated drafts can be regenerated. Add or edit questions manually for this examination.');
        }
        $settings = json_decode((string) ($exam['settings_json'] ?? ''), true);
        if (!is_array($settings) || empty($settings['types']) || empty($settings['questionCount']) || empty($settings['difficulty'])) {
            throw new ApiException(422, 'This draft has no saved generation settings to reuse. Create a new examination instead.');
        }
        $docs = $this->sourceDocuments($exam);
        if ($docs === []) {
            throw new ApiException(422, 'The source documents for this examination are no longer available. Create a new examination from current documents.', [], 'NO_SOURCE_DOCUMENTS');
        }
        $started = microtime(true);
        $generator = new ExaminationGenerator($this->gemini());
        try {
            $questions = $generator->generate([
                'types' => array_values((array) $settings['types']),
                'questionCount' => (int) $settings['questionCount'],
                'difficulty' => (string) $settings['difficulty'],
            ], $docs);
        } catch (AiException $e) {
            $this->logAi((int) $user['id'], 'regenerate_exam', 'error', $e->getMessage(), (int) ((microtime(true) - $started) * 1000));
            throw $e;
        }
        $this->logAi((int) $user['id'], 'regenerate_exam', 'success', null, (int) ((microtime(true) - $started) * 1000));
        Database::transaction(function () use ($exam, $questions): void {
            $this->pdo->prepare('DELETE FROM exam_questions WHERE exam_id = ?')->execute([$exam['id']]);
            ExamRepository::insertQuestions($this->pdo, (int) $exam['id'], $questions);
            $this->pdo->prepare('UPDATE exams SET updated_at = ? WHERE id = ?')->execute([Database::now(), $exam['id']]);
        });
        $this->logActivity((int) $user['id'], 'exam_regenerated', "Regenerated questions for \"{$exam['title']}\"", $exam['subject_id'] !== null ? (int) $exam['subject_id'] : null, (int) $exam['id']);
        Response::ok(ExamRepository::full($this->pdo, $this->ownedExam((int) $exam['id'], (int) $user['id'])));
    }

    /** @return list<array{title: string, text: string}> */
    public function sourceDocuments(array $exam): array
    {
        $settings = json_decode((string) ($exam['settings_json'] ?? ''), true);
        $ids = [];
        if (is_array($settings) && !empty($settings['sourceDocumentIds']) && is_array($settings['sourceDocumentIds'])) {
            $ids = array_values(array_filter(array_map('intval', $settings['sourceDocumentIds'])));
        }
        $docs = [];
        if ($ids !== []) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $this->pdo->prepare("SELECT title, extracted_text FROM documents WHERE user_id = ? AND id IN ({$placeholders}) AND status != 'failed' AND TRIM(extracted_text) != '' ORDER BY id ASC");
            $stmt->execute([(int) $exam['user_id'], ...$ids]);
            foreach ($stmt->fetchAll() as $row) {
                $docs[] = ['title' => (string) $row['title'], 'text' => (string) $row['extracted_text']];
            }
        }
        if ($docs === [] && $exam['subject_id'] !== null) {
            $stmt = $this->pdo->prepare("SELECT title, extracted_text FROM documents WHERE user_id = ? AND subject_id = ? AND status != 'failed' AND TRIM(extracted_text) != '' ORDER BY created_at DESC LIMIT 6");
            $stmt->execute([(int) $exam['user_id'], (int) $exam['subject_id']]);
            foreach ($stmt->fetchAll() as $row) {
                $docs[] = ['title' => (string) $row['title'], 'text' => (string) $row['extracted_text']];
            }
        }
        return $docs;
    }

    /**
     * @param array<string, mixed> $body
     * @return array{title: string, description: ?string, subjectId: ?int, difficulty: string, durationMinutes: int}
     */
    private function validatedExam(array $body): array
    {
        $data = Validator::validate($body, [
            'title' => 'required|string|min:2|max:160',
            'description' => 'nullable|string|max:1000',
            'subjectId' => 'nullable|integer|min:1',
            'difficulty' => 'required|in:easy,medium,hard,advanced',
            'durationMinutes' => 'required|integer|min:5|max:300',
        ]);
        $title = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $data['title'])) ?? (string) $data['title']);
        if (mb_strlen($title) < 2) {
            throw new ApiException(422, 'Please correct the highlighted fields.', ['title' => ['Enter an examination title.']]);
        }
        return [
            'title' => mb_substr($title, 0, 160),
            'description' => $data['description'] !== null ? trim(strip_tags((string) $data['description'])) : null,
            'subjectId' => $data['subjectId'] !== null ? (int) $data['subjectId'] : null,
            'difficulty' => (string) $data['difficulty'],
            'durationMinutes' => (int) $data['durationMinutes'],
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function validatedQuestion(array $body): array
    {
        $input = $body;
        if (isset($input['options']) && !is_array($input['options'])) {
            $input['options'] = [];
        }
        $data = Validator::validate($input, [
            'type' => 'required|in:mcq,true_false,short_answer',
            'questionText' => 'required|string|min:5|max:2000',
            'options' => 'nullable|array|max:8',
            'difficulty' => 'required|in:easy,medium,hard,advanced',
            'marks' => 'required|integer|min:1|max:10',
            'sourceReference' => 'nullable|string|max:200',
        ], ['questionText' => 'Question text']);

        $type = (string) $data['type'];
        $options = [];
        foreach (($data['options'] ?? []) as $opt) {
            if (is_scalar($opt) && trim((string) $opt) !== '') {
                $options[] = mb_substr(trim(strip_tags((string) $opt)), 0, 500);
            }
        }
        $options = array_values(array_unique($options));
        $gradingMode = 'deterministic';

        if ($type === 'mcq') {
            if (count($options) < 2) {
                throw new ApiException(422, 'Please correct the highlighted fields.', ['options' => ['Add at least two answer options.']]);
            }
        } elseif ($type === 'true_false') {
            $options = ['True', 'False'];
        } else {
            $options = [];
            $gradingMode = 'ai';
        }

        return [
            'type' => $type,
            'questionText' => trim($data['questionText']),
            'options' => $options,
            // Answers are generated after the student submits the examination.
            'correctAnswer' => '',
            'explanation' => '',
            'difficulty' => (string) $data['difficulty'],
            'marks' => (int) $data['marks'],
            'sourceReference' => $data['sourceReference'] !== null ? trim(strip_tags((string) $data['sourceReference'])) : null,
            'gradingMode' => $gradingMode,
        ];
    }

    /** @param array<string, mixed> $q @return list<string> */
    private function questionProblems(array $q): array
    {
        $problems = [];
        $text = trim((string) $q['question_text']);
        if (mb_strlen($text) < 5) {
            $problems[] = 'Question text is too short.';
        }
        $options = json_decode((string) $q['options_json'], true);
        $options = is_array($options) ? $options : [];
        if ($q['type'] === 'mcq' && count($options) < 2) {
            $problems[] = 'Multiple choice questions need at least two options.';
        }
        if ((int) $q['marks'] < 1) {
            $problems[] = 'Marks must be at least 1.';
        }
        return $problems;
    }

    private function renumber(int $examId): void
    {
        $questions = ExamRepository::questions($this->pdo, $examId);
        $stmt = $this->pdo->prepare('UPDATE exam_questions SET position = ? WHERE id = ?');
        foreach ($questions as $i => $q) {
            $stmt->execute([$i + 1, (int) $q['id']]);
        }
    }

    /** @return array<string, mixed> */
    private function ownedExam(int $examId, int $userId): array
    {
        if ($examId <= 0) {
            throw new ApiException(404, 'Examination not found.');
        }
        return $this->ensureOwned(ExamRepository::find($this->pdo, $examId, $userId), 'Examination not found.');
    }

    /** @return array<string, mixed> */
    private function ownedQuestion(int $examId, int $qid): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM exam_questions WHERE id = ? AND exam_id = ?');
        $stmt->execute([$qid, $examId]);
        return $this->ensureOwned($stmt->fetch(), 'Question not found.');
    }

    /** @param array<string, mixed> $exam */
    private function requireDraft(array $exam): void
    {
        if ($exam['status'] !== 'draft') {
            throw new ApiException(409, 'This examination is published. Return it to draft before you change its questions.', [], 'EXAM_PUBLISHED');
        }
    }

    private function assertSubjectOwned(?int $subjectId, int $userId): void
    {
        if ($subjectId === null) {
            return;
        }
        if ($this->scalar('SELECT id FROM subjects WHERE id = ? AND user_id = ?', [$subjectId, $userId]) === false) {
            throw new ApiException(422, 'Please correct the highlighted fields.', ['subjectId' => ['Choose one of your own subjects.']]);
        }
    }
}
