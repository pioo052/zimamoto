<?php
declare(strict_types=1);

namespace Zimamoto\Controllers;

use PDOException;
use Zimamoto\ApiException;
use Zimamoto\Database;
use Zimamoto\ExamRepository;
use Zimamoto\Http\Request;
use Zimamoto\Http\Response;
use Zimamoto\Present;
use Zimamoto\Services\AnswerKeyService;
use Zimamoto\Services\GraderService;
use Zimamoto\Services\PerformanceAnalysisService;

final class AttemptController extends Controller
{
    private const ATTEMPT_SELECT = 'SELECT a.*, e.title AS exam_title, s.name AS subject_name
        FROM exam_attempts a JOIN exams e ON e.id = a.exam_id LEFT JOIN subjects s ON s.id = e.subject_id';

    /** Start a new attempt, or resume the active one. */
    public function start(Request $r, array $params): never
    {
        $user = $this->user($r);
        $exam = ExamRepository::find($this->pdo, (int) ($params['id'] ?? 0), (int) $user['id']);
        $exam = $this->ensureOwned($exam, 'Examination not found.');
        if ($exam['status'] !== 'published') {
            throw new ApiException(422, 'This examination is not published yet.');
        }
        $questions = ExamRepository::questions($this->pdo, (int) $exam['id']);
        if ($questions === []) {
            throw new ApiException(422, 'This examination has no questions.');
        }

        $active = $this->activeAttempt((int) $exam['id'], (int) $user['id']);
        if ($active !== null) {
            if ($this->expired($active)) {
                $this->finalize($active, null);
                $active = $this->findAttempt((int) $active['id'], (int) $user['id']);
            }
            Response::ok($this->attemptPayload($this->ensureOwned($active)));
        }

        $totalMarks = 0;
        foreach ($questions as $q) {
            $totalMarks += (int) $q['marks'];
        }
        $now = time();
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO exam_attempts (exam_id, user_id, status, started_at, expires_at, total_marks, current_index, flagged_json, draft_answers_json, created_at, updated_at)
                 VALUES (?, ?, \'in_progress\', ?, ?, ?, 0, \'[]\', \'{}\', ?, ?)'
            );
            $stmt->execute([
                $exam['id'],
                $user['id'],
                gmdate('Y-m-d H:i:s', $now),
                gmdate('Y-m-d H:i:s', $now + ((int) $exam['duration_minutes']) * 60),
                $totalMarks,
                gmdate('Y-m-d H:i:s', $now),
                gmdate('Y-m-d H:i:s', $now),
            ]);
        } catch (PDOException $e) {
            // Unique index guards against two active attempts (e.g. double click or two tabs).
            $existing = $this->activeAttempt((int) $exam['id'], (int) $user['id']);
            if ($existing === null) {
                throw $e;
            }
            Response::ok($this->attemptPayload($existing));
        }
        $id = (int) $this->pdo->lastInsertId();
        $this->logActivity((int) $user['id'], 'exam_started', "Started examination \"{$exam['title']}\"", $exam['subject_id'] !== null ? (int) $exam['subject_id'] : null, (int) $exam['id']);
        Response::ok($this->attemptPayload($this->ensureOwned($this->findAttempt($id, (int) $user['id']))), 201);
    }

    /** Get attempt state for refresh recovery. Expired attempts are submitted automatically. */
    public function show(Request $r, array $params): never
    {
        $user = $this->user($r);
        $attempt = $this->ownedAttempt((int) ($params['id'] ?? 0), (int) $user['id']);
        if ($attempt['status'] === 'in_progress' && $this->expired($attempt)) {
            $this->finalize($attempt, null);
            $attempt = $this->ensureOwned($this->findAttempt((int) $attempt['id'], (int) $user['id']));
        }
        Response::ok($this->attemptPayload($attempt));
    }

    /** Autosave a draft answer, current position and flagged questions. */
    public function saveAnswer(Request $r, array $params): never
    {
        $user = $this->user($r);
        $attempt = $this->ownedAttempt((int) ($params['id'] ?? 0), (int) $user['id']);
        if ($attempt['status'] === 'submitted') {
            throw new ApiException(409, 'This attempt was already submitted.', [], 'ATTEMPT_ALREADY_SUBMITTED');
        }
        if ($this->expired($attempt)) {
            $this->finalize($attempt, null);
            throw new ApiException(409, 'Time is up. Your examination was submitted automatically.', [], 'ATTEMPT_EXPIRED');
        }
        $questionId = (int) ($params['qid'] ?? 0);
        $belongs = $this->scalar('SELECT id FROM exam_questions WHERE id = ? AND exam_id = ?', [$questionId, (int) $attempt['exam_id']]);
        if ($belongs === false) {
            throw new ApiException(404, 'Question not found.');
        }

        $drafts = json_decode((string) $attempt['draft_answers_json'], true);
        $drafts = is_array($drafts) ? $drafts : [];
        if (array_key_exists('answer', $r->body)) {
            $value = $r->body['answer'];
            if ($value === null || (is_string($value) && trim($value) === '')) {
                unset($drafts[(string) $questionId]);
            } elseif (is_scalar($value)) {
                $text = trim((string) $value);
                if (mb_strlen($text) > 5000) {
                    throw new ApiException(422, 'Please correct the highlighted fields.', ['answer' => ['Your answer is too long (maximum 5000 characters).']]);
                }
                $drafts[(string) $questionId] = $text;
            } else {
                throw new ApiException(422, 'Please correct the highlighted fields.', ['answer' => ['The answer must be text.']]);
            }
        }

        $currentIndex = (int) $attempt['current_index'];
        if (array_key_exists('currentIndex', $r->body) && is_numeric($r->body['currentIndex'])) {
            $count = (int) $this->scalar('SELECT COUNT(*) FROM exam_questions WHERE exam_id = ?', [(int) $attempt['exam_id']]);
            $currentIndex = max(0, min(max(0, $count - 1), (int) $r->body['currentIndex']));
        }
        $flagged = json_decode((string) $attempt['flagged_json'], true);
        $flagged = is_array($flagged) ? array_values(array_map('intval', $flagged)) : [];
        if (array_key_exists('flagged', $r->body) && is_array($r->body['flagged'])) {
            $validIds = array_map('intval', array_column(ExamRepository::questions($this->pdo, (int) $attempt['exam_id']), 'id'));
            $flagged = array_values(array_unique(array_intersect(array_map('intval', $r->body['flagged']), $validIds)));
        }

        $now = Database::now();
        $stmt = $this->pdo->prepare('UPDATE exam_attempts SET draft_answers_json = ?, current_index = ?, flagged_json = ?, updated_at = ? WHERE id = ? AND status = \'in_progress\'');
        $stmt->execute([json_encode((object) $drafts, JSON_UNESCAPED_UNICODE), $currentIndex, json_encode($flagged), $now, $attempt['id']]);
        Response::ok([
            'savedAt' => $now,
            'currentIndex' => $currentIndex,
            'flagged' => $flagged,
            'draftAnswers' => (object) $drafts,
            'remainingSeconds' => max(0, $this->expiryTimestamp($attempt) - time()),
        ]);
    }

    /** Submit and grade an attempt. Calling submit again returns the stored result. */
    public function submit(Request $r, array $params): never
    {
        $user = $this->user($r);
        $attempt = $this->ownedAttempt((int) ($params['id'] ?? 0), (int) $user['id']);
        if ($attempt['status'] === 'submitted') {
            Response::ok($this->resultPayload($attempt));
        }
        $submitted = isset($r->body['answers']) && is_array($r->body['answers']) ? $r->body['answers'] : null;
        $this->finalize($attempt, $submitted);
        $fresh = $this->ensureOwned($this->findAttempt((int) $attempt['id'], (int) $user['id']));
        Response::ok($this->resultPayload($fresh));
    }

    public function result(Request $r, array $params): never
    {
        $user = $this->user($r);
        $attempt = $this->ownedAttempt((int) ($params['id'] ?? 0), (int) $user['id']);
        if ($attempt['status'] !== 'submitted') {
            throw new ApiException(409, 'This attempt has not been submitted yet.', [], 'ATTEMPT_IN_PROGRESS');
        }
        Response::ok($this->resultPayload($attempt));
    }

    public function indexForExam(Request $r, array $params): never
    {
        $user = $this->user($r);
        $exam = ExamRepository::find($this->pdo, (int) ($params['id'] ?? 0), (int) $user['id']);
        $exam = $this->ensureOwned($exam, 'Examination not found.');
        $p = $this->paginate($r, 10, 50);
        $total = (int) $this->scalar('SELECT COUNT(*) FROM exam_attempts WHERE exam_id = ? AND user_id = ?', [$exam['id'], $user['id']]);
        $stmt = $this->pdo->prepare(self::ATTEMPT_SELECT . ' WHERE a.exam_id = ? AND a.user_id = ? ORDER BY a.id DESC LIMIT ? OFFSET ?');
        $stmt->execute([$exam['id'], $user['id'], $p['perPage'], $p['offset']]);
        $items = array_map(static fn($row) => Present::attempt($row), $stmt->fetchAll());
        Response::paginated($items, $this->meta($p['page'], $p['perPage'], $total));
    }

    /**
     * Grade and store an attempt inside a transaction. Safe to call more than once:
     * the status guard makes sure answers are written only once.
     *
     * @param array<string, mixed> $attempt
     * @param array<int|string, mixed>|null $submittedAnswers
     */
    private function finalize(array $attempt, ?array $submittedAnswers): void
    {
        $examId = (int) $attempt['exam_id'];
        $attemptId = (int) $attempt['id'];
        $questions = ExamRepository::questions($this->pdo, $examId);

        $drafts = json_decode((string) $attempt['draft_answers_json'], true);
        $answers = [];
        if (is_array($drafts)) {
            foreach ($drafts as $key => $value) {
                if (is_string($value) || is_numeric($value)) {
                    $answers[(int) $key] = (string) $value;
                }
            }
        }
        if ($submittedAnswers !== null) {
            foreach ($questions as $q) {
                $qid = (int) $q['id'];
                $key = array_key_exists((string) $qid, $submittedAnswers) ? (string) $qid : $qid;
                if (!array_key_exists($key, $submittedAnswers)) {
                    continue;
                }
                $value = $submittedAnswers[$key];
                if ($value === null || (is_string($value) && trim($value) === '')) {
                    unset($answers[$qid]);
                } elseif (is_scalar($value)) {
                    $answers[$qid] = mb_substr(trim((string) $value), 0, 5000);
                }
            }
        }

        $gemini = $this->gemini();
        $geminiConfigured = $gemini->isConfigured();
        $sourceText = $this->sourceContext($attempt);
        // Answers do not exist before submission. Generate the official answer key now,
        // after the student has answered, from the study material.
        $answerKey = (new AnswerKeyService($gemini))->generate($questions, $sourceText);
        foreach ($questions as &$questionRow) {
            $generated = $answerKey[(int) $questionRow['id']];
            $questionRow['correct_answer'] = $generated['correctAnswer'];
            $questionRow['explanation'] = $generated['explanation'];
        }
        unset($questionRow);
        $grader = new GraderService($gemini);

        $rows = [];
        $totalMarks = 0;
        $score = 0.0;
        $correct = 0;
        $incorrect = 0;
        $unanswered = 0;
        $aiUsed = 0;
        $aiFailed = 0;
        $shortAnswered = 0;

        foreach ($questions as $q) {
            $qid = (int) $q['id'];
            $maxMarks = (int) $q['marks'];
            $value = $answers[$qid] ?? null;
            $result = $grader->grade($q, $value, $sourceText);
            $isBlank = $value === null || trim($value) === '';
            if ($isBlank) {
                $unanswered++;
            } elseif ($result['isCorrect']) {
                $correct++;
            } else {
                $incorrect++;
            }
            if ($q['type'] === 'short_answer' && !$isBlank) {
                $shortAnswered++;
            }
            if ($result['gradingMode'] === 'ai') {
                $aiUsed++;
            }
            if ($result['aiFailed']) {
                $aiFailed++;
            }
            $totalMarks += $maxMarks;
            $score += $result['marks'];
            $rows[] = [
                'question_id' => $qid,
                'user_answer' => $isBlank ? null : $value,
                'is_correct' => $isBlank ? null : ($result['isCorrect'] ? 1 : 0),
                'marks_awarded' => $result['marks'],
                'max_marks' => $maxMarks,
                'grading_mode' => $result['gradingMode'],
                'correct_answer' => (string) $q['correct_answer'],
                'explanation' => (string) $q['explanation'],
                'feedback' => $result['feedback'],
            ];
        }

        $percentage = $totalMarks > 0 ? round($score / $totalMarks * 100, 1) : 0.0;
        $now = time();
        $allowed = ((int) $this->scalar('SELECT duration_minutes FROM exams WHERE id = ?', [$examId])) * 60;
        $startedTs = strtotime((string) $attempt['started_at'] . ' UTC') ?: $now;
        $durationSeconds = max(0, min($allowed, $now - $startedTs));

        $note = 'Correct answers, explanations and marks were generated after you submitted, using the study material.';
        if ($aiUsed > 0) {
            $note .= ' ' . ($aiUsed === 1 ? '1 short-answer question was' : "{$aiUsed} short-answer questions were")
                . ' marked with AI assistance. All other answered questions were graded automatically against the generated answer key.';
            if ($aiFailed > 0) {
                $note .= ' AI marking was unavailable for ' . ($aiFailed === 1 ? '1 of them' : "{$aiFailed} of them")
                    . ', so rule-based keyword marking was used for ' . ($aiFailed === 1 ? 'that answer.' : 'those answers.');
            }
        } elseif ($aiFailed > 0) {
            $note .= ' AI marking was unavailable for ' . ($aiFailed === 1
                ? '1 short-answer question, so rule-based keyword marking was used for that answer.'
                : "{$aiFailed} short-answer questions, so rule-based keyword marking was used for those answers.");
        } elseif ($shortAnswered > 0) {
            $note .= ' Short-answer questions were graded with rule-based keyword marking against the generated model answer'
                . ($geminiConfigured ? '.' : ' (AI marking is not configured on the server).');
        }

        $submittedAt = gmdate('Y-m-d H:i:s', $now);
        $finalized = false;
        Database::transaction(function () use ($attemptId, $submittedAt, $durationSeconds, $totalMarks, $score, $percentage, $correct, $incorrect, $unanswered, $note, $rows, &$finalized): void {
            $upd = $this->pdo->prepare(
                'UPDATE exam_attempts SET status = \'submitted\', submitted_at = ?, duration_seconds = ?, total_marks = ?, score_marks = ?, percentage = ?,
                 correct_count = ?, incorrect_count = ?, unanswered_count = ?, grading_note = ?, updated_at = ? WHERE id = ? AND status = \'in_progress\''
            );
            $upd->execute([$submittedAt, $durationSeconds, $totalMarks, $score, $percentage, $correct, $incorrect, $unanswered, $note, $submittedAt, $attemptId]);
            if ($upd->rowCount() === 0) {
                return; // another request already submitted this attempt
            }
            $this->pdo->prepare('DELETE FROM attempt_answers WHERE attempt_id = ?')->execute([$attemptId]);
            $ins = $this->pdo->prepare(
                'INSERT INTO attempt_answers (attempt_id, question_id, user_answer, is_correct, marks_awarded, max_marks, grading_mode, correct_answer, explanation, feedback, answered_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($rows as $row) {
                $ins->execute([$attemptId, $row['question_id'], $row['user_answer'], $row['is_correct'], $row['marks_awarded'], $row['max_marks'], $row['grading_mode'], $row['correct_answer'], $row['explanation'], $row['feedback'], $submittedAt]);
            }
            $finalized = true;
        });

        if ($finalized) {
            $examTitle = (string) $this->scalar('SELECT title FROM exams WHERE id = ?', [$examId]);
            $this->logActivity((int) $attempt['user_id'], 'exam_submitted', "Submitted \"{$examTitle}\" — scored " . round($percentage, 1) . '%', null, $examId);
        }
    }

    /** @param array<string, mixed> $attempt */
    private function sourceContext(array $attempt): string
    {
        $stmt = $this->pdo->prepare(
            "SELECT d.title, d.extracted_text FROM documents d JOIN exams e ON e.subject_id = d.subject_id
             WHERE e.id = ? AND d.user_id = ? AND d.status != 'failed' AND TRIM(d.extracted_text) != ''
             ORDER BY d.created_at DESC LIMIT 6"
        );
        $stmt->execute([(int) $attempt['exam_id'], (int) $attempt['user_id']]);
        $parts = [];
        $budget = 8000;
        foreach ($stmt->fetchAll() as $row) {
            if ($budget <= 0) {
                break;
            }
            $chunk = mb_substr((string) $row['extracted_text'], 0, $budget);
            $budget -= mb_strlen($chunk);
            $parts[] = "--- {$row['title']} ---\n{$chunk}";
        }
        return implode("\n\n", $parts);
    }

    /**
     * @param array<string, mixed> $attempt
     * @return array<string, mixed>
     */
    private function resultPayload(array $attempt): array
    {
        $exam = ExamRepository::find($this->pdo, (int) $attempt['exam_id'], (int) $attempt['user_id']);
        $stmt = $this->pdo->prepare(
            'SELECT aa.*, aa.correct_answer AS attempt_correct_answer, q.position, q.type, q.question_text, q.options_json, q.correct_answer AS question_correct_answer, q.difficulty, q.source_reference, q.explanation AS question_explanation
             FROM attempt_answers aa JOIN exam_questions q ON q.id = aa.question_id
             WHERE aa.attempt_id = ? ORDER BY q.position ASC, q.id ASC'
        );
        $stmt->execute([$attempt['id']]);
        $answers = [];
        foreach ($stmt->fetchAll() as $row) {
            $options = json_decode((string) $row['options_json'], true);
            $answers[] = [
                'questionId' => (int) $row['question_id'],
                'position' => (int) $row['position'],
                'type' => (string) $row['type'],
                'questionText' => (string) $row['question_text'],
                'options' => is_array($options) ? array_values($options) : [],
                'userAnswer' => $row['user_answer'],
                'correctAnswer' => (string) (($row['attempt_correct_answer'] ?? '') !== '' ? $row['attempt_correct_answer'] : $row['question_correct_answer']),
                'isCorrect' => $row['is_correct'] !== null ? ((int) $row['is_correct'] === 1) : null,
                'marksAwarded' => (float) $row['marks_awarded'],
                'maxMarks' => (int) $row['max_marks'],
                'explanation' => $row['explanation'] !== '' ? (string) $row['explanation'] : (string) $row['question_explanation'],
                'feedback' => $row['feedback'],
                'gradingMode' => (string) $row['grading_mode'],
                'sourceReference' => $row['source_reference'],
                'difficulty' => (string) $row['difficulty'],
            ];
        }
        $percent = (float) ($attempt['percentage'] ?? 0);
        $presentAttempt = Present::attempt($attempt);
        return [
            'attempt' => $presentAttempt,
            'exam' => $exam ? [
                'id' => (int) $exam['id'],
                'title' => (string) $exam['title'],
                'subjectId' => $exam['subject_id'] !== null ? (int) $exam['subject_id'] : null,
                'subjectName' => $exam['subject_name'],
                'durationMinutes' => (int) $exam['duration_minutes'],
                'difficulty' => (string) $exam['difficulty'],
                'status' => (string) $exam['status'],
                'generationMode' => (string) $exam['generation_mode'],
            ] : null,
            'answers' => $answers,
            'totalMarks' => (int) $attempt['total_marks'],
            'scoreMarks' => round((float) ($attempt['score_marks'] ?? 0), 2),
            'percentage' => round($percent, 1),
            'correctCount' => (int) $attempt['correct_count'],
            'incorrectCount' => (int) $attempt['incorrect_count'],
            'unansweredCount' => (int) $attempt['unanswered_count'],
            'timeTakenSeconds' => $attempt['duration_seconds'] !== null ? (int) $attempt['duration_seconds'] : null,
            'gradingNote' => $attempt['grading_note'],
            'feedback' => PerformanceAnalysisService::attemptFeedback([
                'percentage' => $percent,
                'correctCount' => (int) $attempt['correct_count'],
                'incorrectCount' => (int) $attempt['incorrect_count'],
                'unansweredCount' => (int) $attempt['unanswered_count'],
                'questionCount' => count($answers),
            ]),
        ];
    }

    /** @param array<string, mixed> $attempt @return array<string, mixed> */
    private function attemptPayload(array $attempt): array
    {
        $payload = Present::attempt($attempt);
        $exam = ExamRepository::find($this->pdo, (int) $attempt['exam_id'], (int) $attempt['user_id']);
        $payload['exam'] = $exam ? [
            'id' => (int) $exam['id'],
            'title' => (string) $exam['title'],
            'subjectName' => $exam['subject_name'],
            'durationMinutes' => (int) $exam['duration_minutes'],
            'difficulty' => (string) $exam['difficulty'],
        ] : null;
        if ($attempt['status'] === 'in_progress') {
            $questions = ExamRepository::questions($this->pdo, (int) $attempt['exam_id']);
            $payload['questions'] = array_map([Present::class, 'attemptQuestion'], $questions);
            $payload['remainingSeconds'] = max(0, $this->expiryTimestamp($attempt) - time());
        } else {
            $payload['questions'] = null;
            $payload['remainingSeconds'] = 0;
        }
        return $payload;
    }

    /** @param array<string, mixed> $attempt */
    private function expiryTimestamp(array $attempt): int
    {
        return strtotime((string) $attempt['expires_at'] . ' UTC') ?: time();
    }

    /** @param array<string, mixed> $attempt */
    private function expired(array $attempt): bool
    {
        return $this->expiryTimestamp($attempt) <= time();
    }

    /** @return array<string, mixed>|null */
    private function activeAttempt(int $examId, int $userId): ?array
    {
        $stmt = $this->pdo->prepare(self::ATTEMPT_SELECT . ' WHERE a.exam_id = ? AND a.user_id = ? AND a.status = \'in_progress\' ORDER BY a.id DESC LIMIT 1');
        $stmt->execute([$examId, $userId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|false */
    private function findAttempt(int $attemptId, int $userId): array|false
    {
        $stmt = $this->pdo->prepare(self::ATTEMPT_SELECT . ' WHERE a.id = ? AND a.user_id = ?');
        $stmt->execute([$attemptId, $userId]);
        return $stmt->fetch();
    }

    /** @return array<string, mixed> */
    private function ownedAttempt(int $attemptId, int $userId): array
    {
        if ($attemptId <= 0) {
            throw new ApiException(404, 'Attempt not found.');
        }
        return $this->ensureOwned($this->findAttempt($attemptId, $userId), 'Attempt not found.');
    }
}
