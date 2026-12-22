<?php
declare(strict_types=1);

namespace Zimamoto;

use PDO;

/** Shared queries for examinations. Always scoped by owner where a user is given. */
final class ExamRepository
{
    public const SELECT = 'SELECT e.*, s.name AS subject_name,
        (SELECT COUNT(*) FROM exam_questions q WHERE q.exam_id = e.id) AS question_count,
        (SELECT COALESCE(SUM(q.marks), 0) FROM exam_questions q WHERE q.exam_id = e.id) AS total_marks,
        (SELECT COUNT(*) FROM exam_attempts a WHERE a.exam_id = e.id AND a.status = \'submitted\') AS attempt_count,
        (SELECT MAX(a.percentage) FROM exam_attempts a WHERE a.exam_id = e.id AND a.status = \'submitted\') AS best_percentage
        FROM exams e LEFT JOIN subjects s ON s.id = e.subject_id';

    /** @return array<string, mixed>|false */
    public static function find(PDO $pdo, int $examId, int $userId): array|false
    {
        $stmt = $pdo->prepare(self::SELECT . ' WHERE e.id = ? AND e.user_id = ?');
        $stmt->execute([$examId, $userId]);
        return $stmt->fetch();
    }

    /** @return list<array<string, mixed>> */
    public static function questions(PDO $pdo, int $examId): array
    {
        $stmt = $pdo->prepare('SELECT * FROM exam_questions WHERE exam_id = ? ORDER BY position ASC, id ASC');
        $stmt->execute([$examId]);
        return $stmt->fetchAll();
    }

    /**
     * @param array<string, mixed> $examRow
     * @return array<string, mixed>
     */
    public static function full(PDO $pdo, array $examRow): array
    {
        return Present::exam($examRow, self::questions($pdo, (int) $examRow['id']));
    }

    /**
     * Insert validated questions for an exam, in order.
     *
     * @param list<array<string, mixed>> $questions
     */
    public static function insertQuestions(PDO $pdo, int $examId, array $questions): void
    {
        $now = Database::now();
        $stmt = $pdo->prepare(
            'INSERT INTO exam_questions (exam_id, position, type, question_text, options_json, correct_answer, explanation, difficulty, marks, source_reference, grading_mode, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $position = 0;
        foreach ($questions as $q) {
            $position++;
            $mode = $q['gradingMode'] ?? ($q['type'] === 'short_answer' ? 'ai' : 'deterministic');
            $stmt->execute([
                $examId,
                $position,
                $q['type'],
                $q['questionText'],
                json_encode(array_values($q['options'] ?? []), JSON_UNESCAPED_UNICODE),
                $q['correctAnswer'],
                $q['explanation'] ?? '',
                $q['difficulty'],
                (int) $q['marks'],
                $q['sourceReference'] ?? null,
                $mode,
                $now,
                $now,
            ]);
        }
    }
}
