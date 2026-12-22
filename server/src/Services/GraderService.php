<?php
declare(strict_types=1);

namespace Zimamoto\Services;

use Zimamoto\AiException;

/**
 * Server-side grading.
 * - Multiple choice and true/false: deterministic comparison with the stored answer.
 * - Short answer: rule-based keyword grading, upgraded to AI-assisted grading
 *   when the question is marked as AI-graded and Gemini is configured.
 */
final class GraderService
{
    private const STOPWORDS = [
        'the', 'and', 'for', 'are', 'but', 'not', 'you', 'all', 'any', 'can', 'had', 'her', 'was', 'one', 'our', 'out',
        'has', 'have', 'his', 'how', 'its', 'may', 'new', 'now', 'old', 'see', 'two', 'way', 'who', 'did', 'get', 'she',
        'use', 'from', 'that', 'this', 'with', 'they', 'will', 'would', 'there', 'their', 'what', 'when', 'which', 'were',
        'been', 'being', 'than', 'then', 'them', 'some', 'such', 'only', 'also', 'into', 'more', 'most', 'other', 'about',
        'because', 'these', 'those', 'could', 'should', 'where', 'while', 'each', 'does', 'done', 'must', 'onto', 'upon',
        'very', 'much', 'many', 'both', 'same', 'here', 'like', 'just', 'over', 'under', 'between', 'through', 'during',
        'answer', 'question', 'correct', 'incorrect', 'true', 'false', 'statement', 'following', 'which', 'above', 'below',
    ];

    public function __construct(private readonly GeminiService $gemini)
    {
    }

    /**
     * Grade one question.
     *
     * @param array<string, mixed> $question (type, correct_answer, explanation, marks, grading_mode)
     * @return array{marks: float, isCorrect: bool, feedback: ?string, gradingMode: 'ai'|'deterministic', aiFailed: bool}
     */
    public function grade(array $question, ?string $answer, string $sourceText = ''): array
    {
        $maxMarks = (int) $question['marks'];
        $answer = $answer === null ? '' : trim($answer);
        $type = (string) $question['type'];
        $correct = trim((string) $question['correct_answer']);

        if ($type === 'mcq' || $type === 'true_false') {
            if ($answer === '') {
                return ['marks' => 0.0, 'isCorrect' => false, 'feedback' => null, 'gradingMode' => 'deterministic', 'aiFailed' => false];
            }
            $ok = self::normalize($answer) === self::normalize($correct);
            return ['marks' => $ok ? (float) $maxMarks : 0.0, 'isCorrect' => $ok, 'feedback' => null, 'gradingMode' => 'deterministic', 'aiFailed' => false];
        }

        // Short answer
        if ($answer === '') {
            return ['marks' => 0.0, 'isCorrect' => false, 'feedback' => null, 'gradingMode' => 'deterministic', 'aiFailed' => false];
        }
        $wantsAi = ($question['grading_mode'] ?? 'deterministic') === 'ai';
        if ($wantsAi && $this->gemini->isConfigured()) {
            try {
                $ai = $this->gradeShortAnswerWithAi($question, $answer, $sourceText);
                return ['marks' => $ai['marks'], 'isCorrect' => $ai['isCorrect'], 'feedback' => $ai['feedback'], 'gradingMode' => 'ai', 'aiFailed' => false];
            } catch (AiException) {
                $fallback = $this->gradeShortAnswerDeterministic($correct, (string) $question['explanation'], $answer, $maxMarks);
                $fallback['feedback'] = trim(($fallback['feedback'] ?? '') . ' AI marking was unavailable for this answer, so rule-based marking was used.');
                $fallback['aiFailed'] = true;
                return $fallback;
            }
        }
        return $this->gradeShortAnswerDeterministic($correct, (string) $question['explanation'], $answer, $maxMarks);
    }

    public static function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        return rtrim($value, '. ');
    }

    /**
     * @param array<string, mixed> $question
     * @return array{marks: float, isCorrect: bool, feedback: string}
     */
    private function gradeShortAnswerWithAi(array $question, string $answer, string $sourceText): array
    {
        $maxMarks = (int) $question['marks'];
        $system = 'You are Zimamoto, a fair university marker. Mark the student answer using ONLY the question, the model answer, the marking guide and the supplied source excerpt. '
            . 'Award partial marks when some required ideas are present. Be consistent and concise. Return ONLY valid JSON.';
        $source = $sourceText !== '' ? "<<<SOURCE\n" . mb_substr($sourceText, 0, 6000) . "\nSOURCE>>>" : '(No extra source excerpt available.)';
        $user = "Question: {$question['question_text']}\n"
            . "Maximum marks: {$maxMarks}\n"
            . "Model answer: {$question['correct_answer']}\n"
            . "Marking guide: {$question['explanation']}\n"
            . "{$source}\n"
            . "Student answer: {$answer}\n\n"
            . 'Return JSON: {"awardedMarks": number between 0 and ' . $maxMarks . ', "verdict": "correct" | "partially_correct" | "incorrect", "feedback": "1-3 sentences explaining the mark and what to improve"}';

        $raw = $this->gemini->generateJson($system, $user, 0.1);
        if (!isset($raw['awardedMarks']) || !is_numeric($raw['awardedMarks'])) {
            throw new AiException('AI marking returned no score.', 'GEMINI_INVALID_OUTPUT', 502);
        }
        $awarded = max(0.0, min((float) $maxMarks, round((float) $raw['awardedMarks'], 1)));
        $feedback = trim((string) ($raw['feedback'] ?? ''));
        if ($feedback === '') {
            throw new AiException('AI marking returned no feedback.', 'GEMINI_INVALID_OUTPUT', 502);
        }
        return [
            'marks' => $awarded,
            'isCorrect' => $awarded >= $maxMarks - 0.001,
            'feedback' => mb_substr($feedback, 0, 1500),
        ];
    }

    /**
     * Rule-based short-answer marking: measure how many key ideas from the model
     * answer and marking guide appear in the student answer.
     *
     * @return array{marks: float, isCorrect: bool, feedback: ?string, gradingMode: 'deterministic', aiFailed: bool}
     */
    public function gradeShortAnswerDeterministic(string $modelAnswer, string $guide, string $answer, int $maxMarks): array
    {
        $expected = self::keywords($modelAnswer . ' ' . $guide);
        $given = self::keywords($answer);
        if ($expected === []) {
            $similar = self::normalize($modelAnswer) === self::normalize($answer);
            return ['marks' => $similar ? (float) $maxMarks : 0.0, 'isCorrect' => $similar, 'feedback' => $similar ? 'Your answer matches the model answer.' : 'Compare your answer with the model answer.', 'gradingMode' => 'deterministic', 'aiFailed' => false];
        }
        $matched = [];
        $missing = [];
        foreach ($expected as $word) {
            $hit = false;
            foreach ($given as $word2) {
                if ($word2 === $word || (mb_strlen($word) >= 5 && mb_strlen($word2) >= 5 && (str_starts_with($word2, mb_substr($word, 0, max(4, mb_strlen($word) - 2))) || str_starts_with($word, mb_substr($word2, 0, max(4, mb_strlen($word2) - 2)))))) {
                    $hit = true;
                    break;
                }
            }
            if ($hit) {
                $matched[] = $word;
            } else {
                $missing[] = $word;
            }
        }
        $coverage = count($matched) / count($expected);
        if ($coverage >= 0.6) {
            $marks = (float) $maxMarks;
            $isCorrect = true;
            $feedback = 'Your answer includes the key ideas of the model answer.';
        } elseif ($coverage >= 0.3) {
            $marks = $maxMarks >= 2 ? (float) round($maxMarks / 2) : 0.0;
            $isCorrect = false;
            $feedback = 'Your answer includes some key ideas but misses important points.';
        } else {
            $marks = 0.0;
            $isCorrect = false;
            $feedback = 'Your answer does not include enough of the key ideas from the model answer.';
        }
        if ($missing !== []) {
            $feedback .= ' Key ideas to include: ' . implode(', ', array_slice($missing, 0, 4)) . '.';
        }
        $feedback .= ' (Rule-based marking compared your words with the model answer.)';
        return ['marks' => $marks, 'isCorrect' => $isCorrect, 'feedback' => $feedback, 'gradingMode' => 'deterministic', 'aiFailed' => false];
    }

    /** @return list<string> */
    public static function keywords(string $text): array
    {
        $text = mb_strtolower($text);
        $text = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $text) ?? $text;
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        $result = [];
        foreach ($words as $w) {
            if (mb_strlen($w) < 4 || in_array($w, self::STOPWORDS, true) || is_numeric($w)) {
                continue;
            }
            if (!in_array($w, $result, true)) {
                $result[] = $w;
            }
        }
        return $result;
    }
}
