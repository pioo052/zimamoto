<?php
declare(strict_types=1);

namespace Zimamoto\Services;

use Zimamoto\AiException;

/**
 * Writes the official answer key for an examination AFTER the student submits it:
 * correct answers, model answers, marking guides and explanations, grounded in the study material.
 */
final class AnswerKeyService
{
    public function __construct(private readonly GeminiService $gemini)
    {
    }

    /**
     * @param list<array<string, mixed>> $questions rows from exam_questions
     * @return array<int, array{correctAnswer: string, explanation: string}> keyed by question id
     */
    public function generate(array $questions, string $sourceText): array
    {
        $system = 'You are Zimamoto, an experienced university examiner. You write the official answer key for an examination after the student has submitted it. '
            . 'Use ONLY the supplied study material. Never add facts that are not in the material. '
            . 'Return ONLY a valid JSON object with the requested schema and nothing else.';

        $listed = [];
        foreach ($questions as $i => $q) {
            $options = json_decode((string) $q['options_json'], true);
            $listed[] = [
                'number' => $i + 1,
                'type' => (string) $q['type'],
                'question' => (string) $q['question_text'],
                'options' => is_array($options) ? array_values(array_map('strval', $options)) : [],
                'marks' => (int) $q['marks'],
            ];
        }
        $questionBlock = json_encode($listed, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $source = trim($sourceText) !== ''
            ? "<<<MATERIAL\n" . mb_substr($sourceText, 0, 24000) . "\nMATERIAL>>>"
            : '(No study material is stored for this subject. Base every answer strictly on the question and its options.)';

        $user = "After the student submitted the examination, write the official answer key for every question below.\n\n"
            . "Study material:\n{$source}\n\n"
            . "Questions:\n<<<QUESTIONS\n{$questionBlock}\nQUESTIONS>>>\n\n"
            . "Rules:\n"
            . "1. Return one answer object for every question, in the same order, with the same number.\n"
            . "2. For mcq, correctAnswer MUST be the exact text of one listed option.\n"
            . "3. For true_false, correctAnswer MUST be exactly \"True\" or \"False\".\n"
            . "4. For short_answer, correctAnswer is a concise model answer.\n"
            . "5. explanation is the marking guide or explanation shown to the student after marking: for short_answer list the key ideas a full-mark answer must include; for mcq say why the answer is correct and why the main distractor is wrong; for true_false say why the statement is true or false.\n"
            . "6. Return JSON with this exact shape:\n"
            . '{"answers": [{"number": 1, "correctAnswer": "...", "explanation": "..."}]}';

        $lastError = null;
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $raw = $this->gemini->generateJson($system, $user, 0.2);
            $list = $raw['answers'] ?? null;
            if (!is_array($list)) {
                $lastError = 'The AI answer key response did not contain an answer list.';
                continue;
            }
            try {
                return self::validateAnswers($list, $questions);
            } catch (AiException $e) {
                $lastError = $e->getMessage();
            }
        }
        throw new AiException($lastError ?? 'The AI answer key was invalid. Please try again.', 'GEMINI_ANSWER_KEY_FAILED', 502);
    }

    /**
     * Validate the raw AI answer key against the questions. Throws AiException when unusable.
     *
     * @param array<mixed> $rawAnswers
     * @param list<array<string, mixed>> $questions
     * @return array<int, array{correctAnswer: string, explanation: string}>
     */
    public static function validateAnswers(array $rawAnswers, array $questions): array
    {
        $byNumber = [];
        foreach ($rawAnswers as $raw) {
            if (is_array($raw) && isset($raw['number']) && is_numeric($raw['number'])) {
                $byNumber[(int) $raw['number']] = $raw;
            }
        }
        $key = [];
        $errors = [];
        foreach ($questions as $i => $q) {
            $n = $i + 1;
            $raw = $byNumber[$n] ?? null;
            if ($raw === null) {
                $errors[] = "Answer {$n} is missing.";
                continue;
            }
            $type = (string) $q['type'];
            $answer = trim((string) ($raw['correctAnswer'] ?? ''));
            $explanation = trim((string) ($raw['explanation'] ?? ''));
            if ($explanation === '') {
                $errors[] = "Answer {$n} has no explanation.";
                continue;
            }
            $options = json_decode((string) $q['options_json'], true);
            $options = is_array($options) ? array_values(array_map('strval', $options)) : [];
            if ($type === 'mcq') {
                $matched = null;
                if (preg_match('/^[A-Fa-f][\).\:\-]?$/', $answer) === 1) {
                    $pos = ord(strtoupper($answer[0])) - ord('A');
                    if (isset($options[$pos])) {
                        $matched = $options[$pos];
                    }
                }
                if ($matched === null) {
                    $needle = mb_strtolower(trim($answer));
                    foreach ($options as $opt) {
                        if (mb_strtolower(trim($opt)) === $needle) {
                            $matched = $opt;
                            break;
                        }
                    }
                }
                if ($matched === null) {
                    $errors[] = "Answer {$n} does not match any option.";
                    continue;
                }
                $answer = $matched;
            } elseif ($type === 'true_false') {
                $norm = mb_strtolower($answer);
                if (in_array($norm, ['true', 't', 'yes', 'correct', '1'], true)) {
                    $answer = 'True';
                } elseif (in_array($norm, ['false', 'f', 'no', 'incorrect', '0'], true)) {
                    $answer = 'False';
                } else {
                    $errors[] = "Answer {$n} must be True or False.";
                    continue;
                }
            } elseif ($answer === '') {
                $errors[] = "Answer {$n} has no model answer.";
                continue;
            }
            $key[(int) $q['id']] = [
                'correctAnswer' => mb_substr($answer, 0, 2000),
                'explanation' => mb_substr($explanation, 0, 3000),
            ];
        }
        if ($errors !== [] || count($key) !== count($questions)) {
            $detail = $errors !== [] ? ' (' . implode(' ', array_slice($errors, 0, 3)) . ')' : '';
            throw new AiException("The AI answer key was incomplete or invalid.{$detail} Please try again.", 'GEMINI_ANSWER_KEY_FAILED', 502);
        }
        return $key;
    }
}
