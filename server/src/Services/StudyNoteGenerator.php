<?php
declare(strict_types=1);

namespace Zimamoto\Services;

use Zimamoto\AiException;

/**
 * Builds simplified revision notes grounded in the student's uploaded material.
 */
final class StudyNoteGenerator
{
    public function __construct(private readonly GeminiService $gemini)
    {
    }

    /**
     * @param list<array{title: string, text: string}> $documents
     * @return array{title: string, summary: string, sections: list<array{heading: string, content: string}>, keyTerms: list<array{term: string, definition: string}>, revisionHighlights: list<string>, examples: list<array{concept: string, example: string}>}
     */
    public function generate(string $subjectName, array $documents): array
    {
        $system = 'You are Zimamoto, a careful university study assistant. You simplify lecture material for exam revision. '
            . 'Use ONLY facts stated in the supplied study material. Do not add outside facts, statistics, or citations. '
            . 'If the material is too thin for a section, say so briefly instead of inventing content. '
            . 'Return ONLY a valid JSON object matching the requested schema. Write in clear, simple English.';

        $material = GeminiService::buildMaterial($documents);
        $user = "Subject: {$subjectName}\n\n"
            . "Study material:\n<<<MATERIAL\n{$material}\nMATERIAL>>>\n\n"
            . "Create simplified study notes from this material. Return JSON with this exact shape:\n"
            . "{\n"
            . '  "title": "short note title",' . "\n"
            . '  "summary": "3-5 sentence overview in simple words",' . "\n"
            . '  "sections": [{"heading": "topic heading", "content": "clear explanation with short paragraphs or bullet lines"}],' . "\n"
            . '  "keyTerms": [{"term": "term from the material", "definition": "simple definition grounded in the material"}],' . "\n"
            . '  "revisionHighlights": ["short high-yield fact or rule to remember"],' . "\n"
            . '  "examples": [{"concept": "concept name", "example": "worked example using values or cases from the material; leave the list empty if the material has none"}]' . "\n"
            . "}\n"
            . 'Give 3 to 7 sections, 5 to 12 key terms, 4 to 10 revision highlights, and 0 to 4 examples.';

        $raw = $this->gemini->generateJson($system, $user, 0.3);
        return self::validate($raw, $subjectName);
    }

    /**
     * @param array<mixed> $raw
     * @return array{title: string, summary: string, sections: list<array{heading: string, content: string}>, keyTerms: list<array{term: string, definition: string}>, revisionHighlights: list<string>, examples: list<array{concept: string, example: string}>}
     */
    public static function validate(array $raw, string $subjectName): array
    {
        $summary = trim((string) ($raw['summary'] ?? ''));
        if ($summary === '') {
            throw new AiException('The AI response was incomplete: notes have no summary. Please try again.', 'GEMINI_INVALID_OUTPUT', 502);
        }
        $sections = [];
        foreach (($raw['sections'] ?? []) as $section) {
            if (!is_array($section)) {
                continue;
            }
            $heading = trim((string) ($section['heading'] ?? ''));
            $content = trim((string) ($section['content'] ?? ''));
            if ($heading !== '' && $content !== '') {
                $sections[] = ['heading' => mb_substr($heading, 0, 160), 'content' => mb_substr($content, 0, 6000)];
            }
        }
        if ($sections === []) {
            throw new AiException('The AI response was incomplete: notes have no usable sections. Please try again.', 'GEMINI_INVALID_OUTPUT', 502);
        }
        $keyTerms = [];
        foreach (($raw['keyTerms'] ?? []) as $item) {
            if (is_array($item) && trim((string) ($item['term'] ?? '')) !== '' && trim((string) ($item['definition'] ?? '')) !== '') {
                $keyTerms[] = ['term' => mb_substr(trim((string) $item['term']), 0, 120), 'definition' => mb_substr(trim((string) $item['definition']), 0, 800)];
            }
        }
        $highlights = [];
        foreach (($raw['revisionHighlights'] ?? []) as $item) {
            if (is_string($item) && trim($item) !== '') {
                $highlights[] = mb_substr(trim($item), 0, 500);
            }
        }
        $examples = [];
        foreach (($raw['examples'] ?? []) as $item) {
            if (is_array($item) && trim((string) ($item['example'] ?? '')) !== '') {
                $examples[] = ['concept' => mb_substr(trim((string) ($item['concept'] ?? 'Example')), 0, 160), 'example' => mb_substr(trim((string) $item['example']), 0, 1500)];
            }
        }
        $title = trim((string) ($raw['title'] ?? ''));
        if ($title === '') {
            $title = $subjectName . ' — Study Notes';
        }
        return [
            'title' => mb_substr($title, 0, 160),
            'summary' => mb_substr($summary, 0, 3000),
            'sections' => array_slice($sections, 0, 12),
            'keyTerms' => array_slice($keyTerms, 0, 20),
            'revisionHighlights' => array_slice($highlights, 0, 20),
            'examples' => array_slice($examples, 0, 8),
        ];
    }
}
