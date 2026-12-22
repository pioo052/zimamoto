<?php
declare(strict_types=1);

namespace Zimamoto\Services;

use Zimamoto\AiException;

/**
 * Server-side Google Gemini client. The API key never leaves the server.
 */
final class GeminiService
{
    public const MAX_SOURCE_CHARS = 60000;

    public function __construct(
        private readonly string $apiKey,
        private readonly string $model,
        private readonly string $baseUrl,
        private readonly int $timeoutSeconds = 90,
        private readonly string $envFile = '',
    ) {
    }

    public function isConfigured(): bool
    {
        return trim($this->apiKey) !== '';
    }

    public function model(): string
    {
        return $this->model;
    }

    /**
     * Ask Gemini for a JSON object/array and return the decoded value.
     *
     * @return array<mixed>
     */
    public function generateJson(string $systemPrompt, string $userPrompt, float $temperature = 0.4): array
    {
        if (!$this->isConfigured()) {
            $hint = '';
            if ($this->envFile !== '') {
                $hint = is_file($this->envFile)
                    ? " The API found {$this->envFile}, but GEMINI_API_KEY is empty in it."
                    : " The API did not find {$this->envFile}.";
            }
            throw new AiException(
                'AI features are not configured on the server. Add GEMINI_API_KEY to server/.env and try again.' . $hint,
                'GEMINI_NOT_CONFIGURED',
                503
            );
        }
        $url = rtrim($this->baseUrl, '/') . '/models/' . rawurlencode($this->model) . ':generateContent';
        $payload = [
            'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $userPrompt]]]],
            'generationConfig' => [
                'temperature' => $temperature,
                'responseMimeType' => 'application/json',
                'maxOutputTokens' => 8192,
            ],
        ];

        $raw = false;
        $curlErr = '';
        $status = 0;
        $body = null;
        // Google can answer 5xx for a short time (overload). Wait and try once more.
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'x-goog-api-key: ' . $this->apiKey,
                ],
                CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                CURLOPT_TIMEOUT => $this->timeoutSeconds,
                CURLOPT_CONNECTTIMEOUT => 15,
            ]);
            $raw = curl_exec($ch);
            $curlErr = curl_error($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $body = is_string($raw) ? json_decode($raw, true) : null;
            if ($raw === false || $status < 500) {
                break;
            }
            if ($attempt === 0) {
                usleep(1500000);
            }
        }

        if ($raw === false) {
            if (str_contains($curlErr, 'timed out') || str_contains($curlErr, 'Operation timed out')) {
                throw new AiException('The AI service took too long to respond. Please try again.', 'GEMINI_TIMEOUT', 504);
            }
            throw new AiException('Could not reach the AI service. Check the server network connection.', 'GEMINI_UNAVAILABLE', 502);
        }
        if (!is_array($body)) {
            throw new AiException('The AI service returned an unreadable response.', 'GEMINI_BAD_RESPONSE', 502);
        }
        if ($status < 200 || $status >= 300) {
            $detail = self::upstreamDetail($body, $status);
            error_log('Gemini API error: ' . $detail);
            $suffix = " (Google said: {$detail})";
            if ($status === 429) {
                throw new AiException('The AI quota or rate limit was reached. Wait a moment and try again.' . $suffix, 'GEMINI_RATE_LIMITED', 429);
            }
            if ($status === 404) {
                throw new AiException("The AI model \"{$this->model}\" was not found. Set GEMINI_MODEL in server/.env to an available model (for example gemini-3.5-flash-lite) and restart the API." . $suffix, 'GEMINI_MODEL_NOT_FOUND', 502);
            }
            if ($status === 400 || $status === 401 || $status === 403) {
                throw new AiException('The AI service rejected the request. Check the Gemini API key and model in server/.env.' . $suffix, 'GEMINI_REQUEST_REJECTED', 502);
            }
            if ($status >= 500) {
                throw new AiException('The AI service is temporarily unavailable. Please try again.' . $suffix, 'GEMINI_UNAVAILABLE', 502);
            }
            throw new AiException('The AI request failed.' . $suffix, 'GEMINI_ERROR', 502);
        }
        $finishReason = $body['candidates'][0]['finishReason'] ?? null;
        $text = '';
        foreach (($body['candidates'][0]['content']['parts'] ?? []) as $part) {
            if (isset($part['text']) && is_string($part['text'])) {
                $text .= $part['text'];
            }
        }
        if (trim($text) === '') {
            if (in_array($finishReason, ['SAFETY', 'RECITATION', 'BLOCKLIST', 'PROHIBITED_CONTENT'], true)) {
                throw new AiException('The AI refused to answer this request. Try other study material.', 'GEMINI_BLOCKED', 502);
            }
            throw new AiException('The AI returned an empty response. Please try again.', 'GEMINI_EMPTY', 502);
        }
        return self::decodeJson($text);
    }

    /**
     * Short text of a Google error response, for error messages and logs.
     *
     * @param array<mixed> $body
     */
    private static function upstreamDetail(array $body, int $status): string
    {
        $error = is_array($body['error'] ?? null) ? $body['error'] : [];
        $state = is_string($error['status'] ?? null) ? $error['status'] : '';
        $message = is_string($error['message'] ?? null) ? $error['message'] : '';
        $text = "HTTP {$status}";
        if ($state !== '') {
            $text .= " {$state}";
        }
        if ($message !== '') {
            $text .= ": {$message}";
        }
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
        return mb_substr($text, 0, 240);
    }

    /**
     * Join document texts into one prompt block, limited to a character budget.
     *
     * @param list<array{title: string, text: string}> $documents
     */
    public static function buildMaterial(array $documents, int $maxChars = self::MAX_SOURCE_CHARS): string
    {
        $parts = [];
        $budget = $maxChars;
        foreach ($documents as $doc) {
            if ($budget <= 0) {
                break;
            }
            $chunk = mb_substr($doc['text'], 0, $budget);
            $budget -= mb_strlen($chunk);
            $parts[] = "--- Source: {$doc['title']} ---\n{$chunk}";
        }
        return implode("\n\n", $parts);
    }

    /**
     * Extract JSON from a model reply that may include code fences or extra text.
     *
     * @return array<mixed>
     */
    public static function decodeJson(string $text): array
    {
        $clean = trim($text);
        $clean = preg_replace('/^```(?:json)?\s*/i', '', $clean) ?? $clean;
        $clean = preg_replace('/\s*```$/i', '', $clean) ?? $clean;

        $decoded = json_decode($clean, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        $start = null;
        $open = null;
        $len = strlen($clean);
        for ($i = 0; $i < $len; $i++) {
            if ($clean[$i] === '{' || $clean[$i] === '[') {
                $start = $i;
                $open = $clean[$i];
                break;
            }
        }
        if ($start === null) {
            throw new AiException('The AI returned an unreadable response. Please try again.', 'GEMINI_INVALID_JSON', 502);
        }
        $close = $open === '{' ? '}' : ']';
        $end = strrpos($clean, $close);
        if ($end === false || $end <= $start) {
            throw new AiException('The AI returned an incomplete response. Please try again.', 'GEMINI_INVALID_JSON', 502);
        }
        $decoded = json_decode(substr($clean, $start, $end - $start + 1), true);
        if (!is_array($decoded)) {
            throw new AiException('The AI returned an unreadable response. Please try again.', 'GEMINI_INVALID_JSON', 502);
        }
        return $decoded;
    }
}
