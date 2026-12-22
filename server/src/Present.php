<?php
declare(strict_types=1);

namespace Zimamoto;

/** Turns database rows into consistent API shapes (camelCase). */
final class Present
{
    /** @param array<string, mixed> $row @return array<string, mixed> */
    public static function subject(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'code' => $row['code'],
            'description' => $row['description'],
            'academicYear' => $row['academic_year'],
            'archived' => ($row['archived_at'] ?? null) !== null,
            'documentCount' => (int) ($row['document_count'] ?? 0),
            'examCount' => (int) ($row['exam_count'] ?? 0),
            'publishedExamCount' => (int) ($row['published_exam_count'] ?? 0),
            'attemptCount' => (int) ($row['attempt_count'] ?? 0),
            'averagePercentage' => isset($row['average_percentage']) && $row['average_percentage'] !== null ? round((float) $row['average_percentage'], 1) : null,
            'createdAt' => (string) $row['created_at'],
            'updatedAt' => (string) $row['updated_at'],
        ];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public static function document(array $row, bool $withText = false): array
    {
        $text = (string) ($row['extracted_text'] ?? '');
        $preview = trim(preg_replace('/\s+/u', ' ', mb_substr($text, 0, 260)) ?? '');
        $doc = [
            'id' => (int) $row['id'],
            'subjectId' => (int) $row['subject_id'],
            'subjectName' => $row['subject_name'] ?? null,
            'title' => (string) $row['title'],
            'originalName' => $row['original_name'],
            'mimeType' => $row['mime_type'],
            'sizeBytes' => (int) $row['size_bytes'],
            'source' => (string) $row['source'],
            'status' => (string) $row['status'],
            'errorMessage' => $row['error_message'],
            'charCount' => (int) $row['char_count'],
            'preview' => $preview,
            'createdAt' => (string) $row['created_at'],
            'updatedAt' => (string) $row['updated_at'],
        ];
        if ($withText) {
            $doc['extractedText'] = $text;
        }
        return $doc;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public static function question(array $row): array
    {
        $options = json_decode((string) ($row['options_json'] ?? '[]'), true);
        return [
            'id' => (int) $row['id'],
            'examId' => (int) $row['exam_id'],
            'position' => (int) $row['position'],
            'type' => (string) $row['type'],
            'questionText' => (string) $row['question_text'],
            'options' => is_array($options) ? array_values(array_map('strval', $options)) : [],
            // Answers are never sent to the client before the student submits.
            'correctAnswer' => '',
            'explanation' => '',
            'difficulty' => (string) $row['difficulty'],
            'marks' => (int) $row['marks'],
            'sourceReference' => $row['source_reference'],
            'gradingMode' => (string) $row['grading_mode'],
        ];
    }

    /** Question shape shown while a student is taking the exam (no answers). */
    public static function attemptQuestion(array $row): array
    {
        $options = json_decode((string) ($row['options_json'] ?? '[]'), true);
        return [
            'id' => (int) $row['id'],
            'position' => (int) $row['position'],
            'type' => (string) $row['type'],
            'questionText' => (string) $row['question_text'],
            'options' => is_array($options) ? array_values(array_map('strval', $options)) : [],
            'marks' => (int) $row['marks'],
            'difficulty' => (string) $row['difficulty'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>>|null $questions
     * @return array<string, mixed>
     */
    public static function exam(array $row, ?array $questions = null): array
    {
        $settings = isset($row['settings_json']) && $row['settings_json'] !== null ? json_decode((string) $row['settings_json'], true) : null;
        $exam = [
            'id' => (int) $row['id'],
            'subjectId' => $row['subject_id'] !== null ? (int) $row['subject_id'] : null,
            'subjectName' => $row['subject_name'] ?? null,
            'title' => (string) $row['title'],
            'description' => $row['description'],
            'status' => (string) $row['status'],
            'difficulty' => (string) $row['difficulty'],
            'durationMinutes' => (int) $row['duration_minutes'],
            'generationMode' => (string) $row['generation_mode'],
            'settings' => is_array($settings) ? $settings : null,
            'publishedAt' => $row['published_at'],
            'questionCount' => (int) ($row['question_count'] ?? 0),
            'totalMarks' => (int) ($row['total_marks'] ?? 0),
            'attemptCount' => (int) ($row['attempt_count'] ?? 0),
            'bestPercentage' => isset($row['best_percentage']) && $row['best_percentage'] !== null ? round((float) $row['best_percentage'], 1) : null,
            'createdAt' => (string) $row['created_at'],
            'updatedAt' => (string) $row['updated_at'],
        ];
        if ($questions !== null) {
            $exam['questions'] = array_map([self::class, 'question'], $questions);
        }
        return $exam;
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public static function attempt(array $row): array
    {
        $flagged = json_decode((string) ($row['flagged_json'] ?? '[]'), true);
        $drafts = json_decode((string) ($row['draft_answers_json'] ?? '{}'), true);
        return [
            'id' => (int) $row['id'],
            'examId' => (int) $row['exam_id'],
            'examTitle' => $row['exam_title'] ?? null,
            'subjectName' => $row['subject_name'] ?? null,
            'status' => (string) $row['status'],
            'startedAt' => (string) $row['started_at'],
            'expiresAt' => (string) $row['expires_at'],
            'submittedAt' => $row['submitted_at'],
            'durationSeconds' => $row['duration_seconds'] !== null ? (int) $row['duration_seconds'] : null,
            'totalMarks' => (int) $row['total_marks'],
            'scoreMarks' => $row['score_marks'] !== null ? (float) $row['score_marks'] : null,
            'percentage' => $row['percentage'] !== null ? round((float) $row['percentage'], 1) : null,
            'correctCount' => (int) $row['correct_count'],
            'incorrectCount' => (int) $row['incorrect_count'],
            'unansweredCount' => (int) $row['unanswered_count'],
            'currentIndex' => (int) $row['current_index'],
            'flagged' => is_array($flagged) ? array_values(array_map('intval', $flagged)) : [],
            'draftAnswers' => is_array($drafts) ? (object) $drafts : new \stdClass(),
            'gradingNote' => $row['grading_note'] ?? null,
            'createdAt' => (string) $row['created_at'],
            'updatedAt' => (string) $row['updated_at'],
        ];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public static function note(array $row): array
    {
        $content = json_decode((string) $row['content_json'], true) ?: [];
        $sourceIds = json_decode((string) ($row['source_document_ids_json'] ?? '[]'), true) ?: [];
        return [
            'id' => (int) $row['id'],
            'subjectId' => (int) $row['subject_id'],
            'subjectName' => $row['subject_name'] ?? null,
            'title' => (string) $row['title'],
            'summary' => (string) ($content['summary'] ?? ''),
            'sections' => $content['sections'] ?? [],
            'keyTerms' => $content['keyTerms'] ?? [],
            'revisionHighlights' => $content['revisionHighlights'] ?? [],
            'examples' => $content['examples'] ?? [],
            'sourceDocumentIds' => array_values(array_map('intval', $sourceIds)),
            'generationMode' => (string) $row['generation_mode'],
            'createdAt' => (string) $row['created_at'],
        ];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    public static function activity(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'type' => (string) $row['type'],
            'description' => (string) $row['description'],
            'createdAt' => (string) $row['created_at'],
        ];
    }
}
