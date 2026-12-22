<?php
declare(strict_types=1);

/**
 * Local mock of the Gemini generateContent endpoint, used only by server/tests/run.php.
 * It returns deterministic structured answers that follow the prompts used by the app.
 */

$raw = file_get_contents('php://input');
$payload = json_decode((string) $raw, true) ?: [];
$user = (string) ($payload['contents'][0]['parts'][0]['text'] ?? '');
$system = (string) ($payload['systemInstruction']['parts'][0]['text'] ?? '');

function respondText(string $text, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => $text]]]]]]);
    exit;
}

if (str_contains($user, 'FORCE_QUOTA') && str_contains($user, 'Create an examination')) {
    http_response_code(429);
    header('Content-Type: application/json');
    echo json_encode(['error' => ['message' => 'Quota exceeded']]);
    exit;
}
if (str_contains($user, 'FORCE_GRADING_FAIL') && str_contains($user, 'Student answer:')) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => ['message' => 'Internal error']]);
    exit;
}
if (str_contains($user, 'FORCE_BAD_JSON') && str_contains($user, 'Create an examination')) {
    respondText('Sorry, I cannot produce JSON right now.');
}
if (str_contains($system . $user, 'Mark the student answer')) {
    $max = preg_match('/Maximum marks: (\d+)/', $user, $mm) ? (int) $mm[1] : 1;
    respondText(json_encode([
        'awardedMarks' => $max,
        'verdict' => 'correct',
        'feedback' => 'Your answer includes the key ideas of the model answer.',
    ]));
}

// Answer key written after the student submits the examination.
if (str_contains($user, 'official answer key') && preg_match('/<<<QUESTIONS\s*(.*?)\s*QUESTIONS>>>/s', $user, $qm)) {
    if (str_contains($user, 'FORCE_ANSWER_KEY_FAIL')) {
        // Simulates an unusable answer key: the server must reject it and allow a retry.
        respondText(json_encode(['answers' => []]));
    }
    $list = json_decode($qm[1], true) ?: [];
    $answers = [];
    foreach ($list as $item) {
        $number = (int) ($item['number'] ?? 0);
        $type = (string) ($item['type'] ?? '');
        $options = is_array($item['options'] ?? null) ? $item['options'] : [];
        if ($type === 'mcq') {
            // Deterministic mock key: the second option is always correct.
            $answer = (string) ($options[1] ?? $options[0] ?? 'Option B');
        } elseif ($type === 'true_false') {
            $answer = 'True';
        } else {
            $answer = 'The model answer for question ' . $number . ' comes from the study notes.';
        }
        $answers[] = [
            'number' => $number,
            'correctAnswer' => $answer,
            'explanation' => 'The study material supports this answer for question ' . $number . '.',
        ];
    }
    respondText(json_encode(['answers' => $answers]));
}

if (!preg_match('/<<<MATERIAL\s*(.*?)\s*MATERIAL>>>/s', $user, $m)) {
    respondText('{"error":"no material"}');
}
$material = $m[1];
$material = preg_replace('/^--- Source:.*?---\s*/m', '', $material) ?? $material;
$clean = trim(preg_replace('/\s+/', ' ', strip_tags($material)) ?? '');
$words = array_slice(preg_split('/\s+/', $clean) ?: [], 0, 6);
$topic = $clean === '' ? 'the study material' : implode(' ', $words);

$buildQuestion = static function (string $type, string $difficulty, int $marks, int $i, string $topic): array {
    if ($type === 'mcq') {
        $options = [
            "Option A about {$topic}",
            "Option B about {$topic}",
            "Option C about {$topic}",
            "Option D about {$topic}",
        ];
        return [
            'type' => 'mcq',
            'question' => "Practice question {$i}: which statement about {$topic} is supported by the notes?",
            'options' => $options,
            'difficulty' => $difficulty,
            'marks' => $marks,
            'sourceReference' => 'Mock Source',
        ];
    }
    if ($type === 'true_false') {
        return [
            'type' => 'true_false',
            'question' => "Practice statement {$i}: {$topic} is described in the study notes.",
            'options' => ['True', 'False'],
            'difficulty' => $difficulty,
            'marks' => $marks,
            'sourceReference' => 'Mock Source',
        ];
    }
    return [
        'type' => 'short_answer',
        'question' => "Practice short answer {$i}: explain the main idea about {$topic}.",
        'options' => [],
        'difficulty' => $difficulty,
        'marks' => $marks,
        'sourceReference' => 'Mock Source',
    ];
};

if (str_contains($user, 'Create an examination')) {
    $count = preg_match('/Number of questions: (\d+)/', $user, $c) ? (int) $c[1] : 5;
    $difficulty = preg_match('/Difficulty: (\w+)/', $user, $d) ? $d[1] : 'medium';
    $types = [];
    if (preg_match('/Allowed question types: ([a-z_, ]+)/', $user, $t)) {
        $types = array_values(array_filter(array_map('trim', explode(',', $t[1]))));
    }
    if ($types === []) {
        $types = ['mcq'];
    }
    $questions = [];
    for ($i = 1; $i <= $count; $i++) {
        $type = $types[($i - 1) % count($types)];
        $marks = $type === 'short_answer' ? 2 : 1;
        $questions[] = $buildQuestion($type, $difficulty, $marks, $i, $topic);
    }
    respondText(json_encode(['questions' => $questions]));
}

if (preg_match('/Write ONE new (\w+) (\w+) question worth (\d+)/', $user, $one)) {
    $difficulty = $one[1];
    $type = $one[2];
    $marks = (int) $one[3];
    respondText(json_encode(['question' => $buildQuestion($type, $difficulty, $marks, 99, $topic)]));
}

if (str_contains($user, 'Create simplified study notes')) {
    respondText(json_encode([
        'title' => 'Mock Study Notes',
        'summary' => "These notes summarise {$topic} in simple words for revision.",
        'sections' => [
            ['heading' => 'Overview', 'content' => "The material explains {$topic} step by step."],
            ['heading' => 'Key points', 'content' => 'Remember the definitions and the main rule from the notes.'],
        ],
        'keyTerms' => [
            ['term' => 'Core concept', 'definition' => "The central idea of {$topic}."],
        ],
        'revisionHighlights' => ['Review the main definition before the exam.', 'Connect each rule to its example.'],
        'examples' => [],
    ]));
}

respondText('{"unexpected":"prompt"}');
