<?php
declare(strict_types=1);

namespace Zimamoto\Services;

/**
 * Extracts plain text from uploaded study documents.
 * Supports TXT/MD/CSV/JSON/HTML, DOCX (WordprocessingML) and text-based PDFs.
 * Scanned/image PDFs and OCR are NOT supported — those documents are flagged.
 */
final class DocumentTextExtractor
{
    /**
     * @return array{text: string, status: 'ready'|'partial'|'failed', message: ?string}
     */
    public function extract(string $path, string $extension): array
    {
        $ext = strtolower($extension);
        try {
            return match ($ext) {
                'txt', 'md', 'csv', 'json' => $this->fromPlainText($path),
                'html', 'htm' => $this->fromHtml($path),
                'docx' => $this->fromDocx($path),
                'pdf' => $this->fromPdf($path),
                default => ['text' => '', 'status' => 'failed', 'message' => "Files of type .{$ext} are not supported."],
            };
        } catch (\Throwable $e) {
            return ['text' => '', 'status' => 'failed', 'message' => 'The document could not be read: ' . $e->getMessage()];
        }
    }

    /** @return array{text: string, status: 'ready'|'partial'|'failed', message: ?string} */
    private function fromPlainText(string $path): array
    {
        $raw = (string) file_get_contents($path);
        $text = $this->toUtf8($raw);
        $text = $this->normalizeWhitespace($text);
        if (mb_strlen($text) < 10) {
            return ['text' => $text, 'status' => 'failed', 'message' => 'The file contains almost no readable text.'];
        }
        return ['text' => $text, 'status' => 'ready', 'message' => null];
    }

    /** @return array{text: string, status: 'ready'|'partial'|'failed', message: ?string} */
    private function fromHtml(string $path): array
    {
        $raw = $this->toUtf8((string) file_get_contents($path));
        $raw = preg_replace('#<(script|style|noscript)[^>]*>.*?</\1>#is', ' ', $raw) ?? $raw;
        $raw = preg_replace('#<(br|/p|/div|/li|/h[1-6]|/tr)[^>]*>#i', "\n", $raw) ?? $raw;
        $text = html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = $this->normalizeWhitespace($text);
        if (mb_strlen($text) < 10) {
            return ['text' => $text, 'status' => 'failed', 'message' => 'No readable text was found in this HTML file.'];
        }
        return ['text' => $text, 'status' => 'ready', 'message' => null];
    }

    /** @return array{text: string, status: 'ready'|'partial'|'failed', message: ?string} */
    private function fromDocx(string $path): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return ['text' => '', 'status' => 'failed', 'message' => 'This DOCX file is damaged or is not a real Word document.'];
        }
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        if (!is_string($xml) || $xml === '') {
            return ['text' => '', 'status' => 'failed', 'message' => 'This DOCX file has no readable document body.'];
        }
        $xml = preg_replace('#</w:p>#', "\n", $xml) ?? $xml;
        $xml = preg_replace('#<w:tab[^>]*/>#', "\t", $xml) ?? $xml;
        $xml = preg_replace('#<w:br[^>]*/>#', "\n", $xml) ?? $xml;
        $text = html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = $this->normalizeWhitespace($text);
        if (mb_strlen($text) < 10) {
            return ['text' => $text, 'status' => 'failed', 'message' => 'No readable text was found in this DOCX file.'];
        }
        return ['text' => $text, 'status' => 'ready', 'message' => null];
    }

    /**
     * Text extraction for simple, text-based PDFs. Image-only (scanned) PDFs are
     * reported as failed/partial instead of pretending they were read.
     *
     * @return array{text: string, status: 'ready'|'partial'|'failed', message: ?string}
     */
    private function fromPdf(string $path): array
    {
        $raw = (string) file_get_contents($path);
        if (!str_starts_with(ltrim(substr($raw, 0, 16)), '%PDF')) {
            return ['text' => '', 'status' => 'failed', 'message' => 'This file is not a valid PDF document.'];
        }
        $chunks = [];
        if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $raw, $matches) > 0) {
            foreach ($matches[1] as $stream) {
                $data = $stream;
                if (str_starts_with($stream, "\x78\x9C") || str_starts_with($stream, "\x78\x01") || str_starts_with($stream, "\x78\xDA")) {
                    $inflated = @gzuncompress($stream);
                    if ($inflated === false) {
                        $inflated = @gzinflate(substr($stream, 2));
                    }
                    if ($inflated === false) {
                        continue;
                    }
                    $data = $inflated;
                }
                if (!preg_match('/\b(Tj|TJ|BT|ET)\b/', $data)) {
                    continue;
                }
                $chunks[] = $this->textFromPdfStream($data);
            }
        }
        $text = $this->normalizeWhitespace(implode("\n", array_filter($chunks)));
        // Strip stray binary/non-printable characters.
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? $text;
        $text = trim($text);
        $length = mb_strlen($text);
        $letters = preg_match_all('/[\p{L}\p{N}]/u', $text);

        if ($length === 0 || $letters < 20) {
            return [
                'text' => $text,
                'status' => 'failed',
                'message' => 'No readable text could be extracted from this PDF. It may be scanned or image-based. OCR is not supported — paste the text manually or upload a text-based file.',
            ];
        }
        if ($letters / max(1, $length) < 0.45) {
            return [
                'text' => $text,
                'status' => 'partial',
                'message' => 'Only part of this PDF could be read. It may contain images or unusual encoding. Check the preview before generating questions.',
            ];
        }
        return ['text' => $text, 'status' => 'ready', 'message' => null];
    }

    private function textFromPdfStream(string $data): string
    {
        $out = [];
        // Literal strings inside Tj / TJ / ' / " operators.
        if (preg_match_all('/\(((?:\\\\.|[^\\\\()])*)\)\s*(?:Tj|TJ|\'|")/s', $data, $m) > 0) {
            foreach ($m[1] as $str) {
                $out[] = $this->unescapePdfString($str);
            }
        }
        // Arrays: [(Hel) 10 (lo)] TJ
        if (preg_match_all('/\[((?:[^\[\]]|\([^)]*\))*)\]\s*TJ/s', $data, $arr) > 0) {
            foreach ($arr[1] as $group) {
                if (preg_match_all('/\(((?:\\\\.|[^\\\\()])*)\)/s', $group, $parts) > 0) {
                    $out[] = implode('', array_map(fn($s) => $this->unescapePdfString($s), $parts[1]));
                }
            }
        }
        // Hex strings <00480065...> Tj
        if (preg_match_all('/<([0-9A-Fa-f\s]+)>\s*Tj/s', $data, $hex) > 0) {
            foreach ($hex[1] as $h) {
                $clean = preg_replace('/\s+/', '', $h) ?? '';
                if (strlen($clean) % 2 !== 0) {
                    $clean .= '0';
                }
                $bytes = (string) hex2bin($clean);
                $decoded = mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE');
                if (preg_match('/[\p{L}\p{N}]/u', $decoded) === 1) {
                    $out[] = $decoded;
                }
            }
        }
        // Add line breaks between text blocks of different BT..ET sections.
        $result = implode(' ', $out);
        return $result;
    }

    private function unescapePdfString(string $s): string
    {
        $s = preg_replace_callback('/\\\\([nrtbf()\\\\])/', static function (array $m): string {
            return match ($m[1]) {
                'n' => "\n",
                'r' => "\r",
                't' => "\t",
                'b', 'f' => ' ',
                '(', ')', '\\' => $m[1],
                default => $m[1],
            };
        }, $s) ?? $s;
        $s = preg_replace('/\\\\([0-7]{1,3})/', '', $s) ?? $s; // drop octal escapes rather than guess
        return $s;
    }

    private function toUtf8(string $raw): string
    {
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        if (mb_check_encoding($raw, 'UTF-8')) {
            return $raw;
        }
        return mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    }

    private function normalizeWhitespace(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $text);
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? $text;
        return trim($text);
    }
}
