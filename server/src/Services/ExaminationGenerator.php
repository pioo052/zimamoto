<?php
declare(strict_types=1);

namespace Zimamoto\Services;

use Zimamoto\AiException;

/**
 * Generates examination questions from study material through Gemini,
 * then validates every question on the server before it can be saved.
 */
final class ExaminationGenerator
{
    public const TYPES = ['mcq', 'true_false', 'short_answer'];
    public const DIFFICULTIES = ['easy', 'medium', 'hard', 'advanced'];

    public function __construct(private readonly GeminiService $gemini)
    {
    }

    /**
     * @param array{types: list<string>, questionCount: int, difficulty: string} $settings
     * @param list<array{title: string, text: string}> $documents
     * @return list<array<string, mixed>>
     */
    public function generate(array $settings, array $documents): array
    {
        $types = array_values(array_filter($settings['types'], fn($t) => in_array($t, self::TYPES, true)));
        $count = (int) $settings['questionCount'];
        $difficulty = $settings['difficulty'];
        $typeList = implode(', ', $types);

        $system = 'You are Zimamoto, an experienced university examiner. You write fair, unambiguous examination questions using ONLY the supplied study material. '
            . 'Never test facts that are not in the material. Never invent page numbers, statistics, or citations. '
            . 'Return ONLY a valid JSON object with the requested schema and nothing else.';

        $material = GeminiService::buildMaterial($documents);
        $marksGuide = ['mcq' => 1, 'true_false' => 1, 'short_answer' => 2];
        $user = "Create an examination from the study material below.\n\n"
            . "Settings:\n"
            . "- Number of questions: {$count}\n"
            . "- Difficulty: {$difficulty}\n"
            . "- Allowed question types: {$typeList}\n"
            . "- Distribute questions evenly across the allowed types.\n"
            . "- Suggested marks: multiple choice 1 mark, true/false 1 mark, short answer 2 marks (you may adjust between 1 and 5).\n\n"
            . "Study material:\n<<<MATERIAL\n{$material}\nMATERIAL>>>\n\n"
            . "Return JSON with this exact shape:\n"
            . "{\n"
            . '  "questions": [' . "\n"
            . '    {"type": "mcq", "question": "question text", "options": ["option A", "option B", "option C", "option D"], "difficulty": "' . $difficulty . '", "marks": 1, "sourceReference": "Document title or section"}' . "\n"
            . '    {"type": "true_false", "question": "statement to judge", "options": ["True", "False"], "difficulty": "' . $difficulty . '", "marks": 1, "sourceReference": "Document title"}' . "\n"
            . '    {"type": "short_answer", "question": "question text", "options": [], "difficulty": "' . $difficulty . '", "marks": 2, "sourceReference": "Document title"}' . "\n"
            . "  ]\n"
            . "}\n\n"
            . "Rules:\n"
            . "1. Produce exactly {$count} questions.\n"
            . "2. Every multiple choice question MUST have exactly 4 plausible, unique options with one clearly correct option.\n"
            . "3. For true_false questions, options MUST be exactly [\"True\", \"False\"].\n"
            . "4. Do NOT write a correct answer, a model answer, a marking guide or an explanation. The official answer key is written later, after the student submits the examination.\n"
            . "5. Do not repeat the same question or test the same fact twice.\n"
            . "6. Every question MUST be answerable from the supplied study material alone.";

        $lastError = null;
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $raw = $this->gemini->generateJson($system, $user, 0.5);
            $list = $raw['questions'] ?? null;
            if (!is_array($list)) {
                $lastError = 'The AI response did not contain a question list.';
                continue;
            }
            try {
                $questions = self::validateQuestions($list, $types, $count, $difficulty);
                return $questions;
            } catch (AiException $e) {
                $lastError = $e->getMessage();
            }
        }
        throw new AiException($lastError ?? 'The AI returned invalid questions. Please try again.', 'GEMINI_INVALID_OUTPUT', 502);
    }

    /**
     * Generate one replacement question with the same settings as an existing question.
     *
     * @param list<array{title: string, text: string}> $documents
     * @return array<string, mixed>
     */
    public function generateOne(string $type, string $difficulty, int $marks, array $documents, array $avoidQuestions = []): array
    {
        $system = 'You are Zimamoto, an experienced university examiner. You write fair, unambiguous examination questions using ONLY the supplied study material. '
            . 'Return ONLY a valid JSON object with the requested schema and nothing else.';
        $material = GeminiService::buildMaterial($documents);
        $avoid = '';
        if ($avoidQuestions !== []) {
            $avoid = "\nDo NOT repeat or closely paraphrase these existing questions:\n- " . implode("\n- ", array_map(
                static fn($q) => mb_substr((string) $q, 0, 200),
                array_slice($avoidQuestions, 0, 20)
            )) . "\n";
        }
        $shape = match ($type) {
            'mcq' => '{"question": {"type": "mcq", "question": "question text", "options": ["A", "B", "C", "D"], "difficulty": "' . $difficulty . '", "marks": ' . $marks . ', "sourceReference": "Document title"}}',
            'true_false' => '{"question": {"type": "true_false", "question": "statement to judge", "options": ["True", "False"], "difficulty": "' . $difficulty . '", "marks": ' . $marks . ', "sourceReference": "Document title"}}',
            default => '{"question": {"type": "short_answer", "question": "question text", "options": [], "difficulty": "' . $difficulty . '", "marks": ' . $marks . ', "sourceReference": "Document title"}}',
        };
        $markWord = $marks === 1 ? 'mark' : 'marks';
        $user = "Write ONE new {$difficulty} {$type} question worth {$marks} {$markWord} from this study material.\n\n"
            . "Study material:\n<<<MATERIAL\n{$material}\nMATERIAL>>>\n{$avoid}\n"
            . "For mcq: exactly 4 unique plausible options with one clearly correct option.\n"
            . "For true_false: options must be exactly \"True\" and \"False\".\n"
            . "Do NOT write a correct answer, model answer, marking guide or explanation.\n"
            . "Return JSON in this exact shape: {$shape}";

        $raw = $this->gemini->generateJson($system, $user, 0.6);
        $single = $raw['question'] ?? $raw;
        if (!is_array($single)) {
            throw new AiException('The AI returned an invalid question. Please try again.', 'GEMINI_INVALID_OUTPUT', 502);
        }
        $validated = self::validateQuestions([$single], [$type], 1, $difficulty, false);
        $q = $validated[0];
        $q['marks'] = max(1, min(10, $marks));
        return $q;
    }

    /**
     * Validate and normalise raw AI questions. Throws AiException when the output is unusable.
     *
     * @param array<mixed> $rawQuestions
     * @param list<string> $allowedTypes
     * @return list<array<string, mixed>>
     */
    public static function validateQuestions(array $rawQuestions, array $allowedTypes, int $expectedCount, string $defaultDifficulty, bool $strictCount = true): array
    {
        $valid = [];
        $seen = [];
        $errors = [];

        foreach ($rawQuestions as $index => $raw) {
            $n = $index + 1;
            if (!is_array($raw)) {
                $errors[] = "Question {$n} is not an object.";
                continue;
            }
            $type = (string) ($raw['type'] ?? '');
            if (!in_array($type, self::TYPES, true) || !in_array($type, $allowedTypes, true)) {
                $errors[] = "Question {$n} has an unsupported type.";
                continue;
            }
            $text = trim((string) ($raw['question'] ?? $raw['questionText'] ?? ''));
            if (mb_strlen($text) < 8 || mb_strlen($text) > 2000) {
                $errors[] = "Question {$n} has missing or invalid text.";
                continue;
            }
            $difficulty = in_array(($raw['difficulty'] ?? ''), self::DIFFICULTIES, true) ? (string) $raw['difficulty'] : $defaultDifficulty;
            $marks = isset($raw['marks']) && is_numeric($raw['marks']) ? (int) round((float) $raw['marks']) : match ($type) {
                'short_answer' => 2,
                default => 1,
            };
            $marks = max(1, min(10, $marks));
            $source = isset($raw['sourceReference']) && is_string($raw['sourceReference']) ? mb_substr(trim($raw['sourceReference']), 0, 200) : null;
            if ($source === '') {
                $source = null;
            }

            $options = [];
            $gradingMode = 'deterministic';

            if ($type === 'mcq') {
                $rawOptions = $raw['options'] ?? [];
                if (is_string($rawOptions)) {
                    $rawOptions = array_map('trim', explode("\n", $rawOptions));
                }
                if (!is_array($rawOptions)) {
                    $errors[] = "Question {$n} has no options.";
                    continue;
                }
                $options = [];
                foreach ($rawOptions as $opt) {
                    if (!is_string($opt)) {
                        $opt = is_scalar($opt) ? (string) $opt : '';
                    }
                    $opt = trim(preg_replace('/^[A-Da-d][\).\:\-]\s+/', '', trim($opt)) ?? trim($opt));
                    if ($opt !== '') {
                        $options[] = $opt;
                    }
                }
                $options = array_values(array_unique($options));
                if (count($options) < 2 || count($options) > 6) {
                    $errors[] = "Question {$n} (multiple choice) must have 2 to 6 options, found " . count($options) . '.';
                    continue;
                }
            } elseif ($type === 'true_false') {
                $options = ['True', 'False'];
            } else {
                $options = [];
                $gradingMode = 'ai';
            }

            $dedupeKey = mb_strtolower(preg_replace('/\W+/u', ' ', $text) ?? $text);
            $dedupeKey = trim($dedupeKey);
            if (isset($seen[$dedupeKey])) {
                continue; // drop duplicates silently
            }
            $seen[$dedupeKey] = true;

            $valid[] = [
                'type' => $type,
                'questionText' => mb_substr($text, 0, 2000),
                'options' => array_map(static fn($o) => mb_substr($o, 0, 500), $options),
                // Answers do not exist yet. They are generated after the student submits.
                'correctAnswer' => '',
                'explanation' => '',
                'difficulty' => $difficulty,
                'marks' => $marks,
                'sourceReference' => $source,
                'gradingMode' => $gradingMode,
            ];
        }

        if ($strictCount && count($valid) !== $expectedCount) {
            $detail = $errors !== [] ? ' (' . implode(' ', array_slice($errors, 0, 3)) . ')' : '';
            throw new AiException(
                'The AI returned ' . count($valid) . (count($valid) === 1 ? ' valid question' : ' valid questions') . " instead of {$expectedCount}.{$detail} Please try again.",
                'GEMINI_INCOMPLETE_OUTPUT',
                502
            );
        }
        if ($valid === []) {
            $detail = $errors !== [] ? ' (' . implode(' ', array_slice($errors, 0, 3)) . ')' : '';
            throw new AiException("The AI did not return any valid questions.{$detail} Please try again.", 'GEMINI_INVALID_OUTPUT', 502);
        }
        return $valid;
    }
}
