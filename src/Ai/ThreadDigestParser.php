<?php

declare(strict_types=1);

namespace App\Ai;

use RuntimeException;

/**
 * Per-thread LLM analysis with TWO independent functions:
 *
 *  1. extractMeaningfulDiscussions() — meaningful post detection from
 *     yesterday + a short 1-sentence summary per discussion;
 *  2. detectOverallMood() — overall mood detection from ALL yesterday
 *     messages (single stray posts carry mood too, so the mood can be
 *     graded even when no meaningful discussions exist).
 *
 * Both functions run against exactly ONE thread ('twg'|'utwg'), so the
 * output for /twg/ and /utwg/ is fully separated.
 *
 * Response parsing is defensive: real-world models sometimes wrap JSON in
 * markdown fences, double-encode it (the whole JSON as a single quoted
 * string), or answer in plain prose — all of those are handled here.
 */
class ThreadDigestParser
{
    private const MAX_UNWRAP_DEPTH = 4;

    public function __construct(
        private AiClientInterface $aiClient,
        private PromptBuilder $promptBuilder,
    ) {
    }

    /**
     * 1) Meaningful post detection from yesterday + short 1-sentence summary.
     *
     * @param string $threadKey 'twg'|'utwg'
     * @param array<string, mixed> $threadData Thread data from ThreadParser
     * @return array<int, string> One-sentence discussion summaries (EN)
     * @throws RuntimeException When the LLM response cannot be parsed
     */
    public function extractMeaningfulDiscussions(string $threadKey, string $targetDate, array $threadData): array
    {
        $prompts = $this->promptBuilder->buildDiscussionPrompts($threadKey, $targetDate, $threadData);
        $raw = $this->aiClient->generateDigest($prompts['system'], $prompts['user']);

        return $this->parseDiscussionsResponse($raw);
    }

    /**
     * 2) Overall mood detection from ALL yesterday's messages (vibes grading).
     *
     * @param string $threadKey 'twg'|'utwg'
     * @param array<string, mixed> $threadData Thread data from ThreadParser
     * @return string Valid value from PromptBuilder::MOOD_SCALE (EN)
     * @throws RuntimeException When the LLM response cannot be parsed
     */
    public function detectOverallMood(string $threadKey, string $targetDate, array $threadData): string
    {
        $prompts = $this->promptBuilder->buildMoodPrompts($threadKey, $targetDate, $threadData);
        $raw = $this->aiClient->generateDigest($prompts['system'], $prompts['user']);

        return $this->parseMoodResponse($raw);
    }

    /**
     * @return array<int, string>
     */
    private function parseDiscussionsResponse(string $raw): array
    {
        $json = $this->stripFences($raw);
        $decoded = $this->jsonDecode($json);

        // JSON-shaped answer (object, list, or a double-encoded JSON string):
        // it is authoritative — unwrap it fully and return the result.
        if (is_array($decoded) || is_string($decoded)) {
            $list = is_array($decoded) && array_key_exists('discussions', $decoded) && is_array($decoded['discussions'])
                ? $decoded['discussions']
                : $decoded;

            $summaries = is_array($list)
                ? $this->flattenSummaries($list)
                : $this->unwrapSummaryItem($list);

            return $this->normalizeNoDiscussionsAnswer($summaries);
        }

        // Plain-prose fallback: one summary per non-empty line
        $lines = preg_split('/\r?\n/', $json) ?: [];
        $summaries = [];
        foreach ($lines as $line) {
            $line = trim((string)$line);
            if ($line === '' || $line === '{' || $line === '}') {
                continue;
            }
            $summaries[] = $line;
        }

        if ($summaries === []) {
            throw new RuntimeException('Could not parse discussion summaries from LLM response: ' . mb_substr($raw, 0, 300));
        }

        return $this->normalizeNoDiscussionsAnswer($summaries);
    }

    private function parseMoodResponse(string $raw): string
    {
        $json = $this->stripFences($raw);
        $decoded = $this->jsonDecode($json);

        // Unwrap double-encoded JSON strings ('"{\"mood\": ...}"')
        $depth = 0;
        while (is_string($decoded) && $depth++ < self::MAX_UNWRAP_DEPTH && preg_match('/^[\{\["\']/', trim($decoded))) {
            $decoded = $this->jsonDecode(trim($decoded));
        }

        $mood = null;
        if (is_array($decoded)) {
            if (isset($decoded['mood']) && (is_string($decoded['mood']) || is_numeric($decoded['mood']))) {
                $mood = trim((string)$decoded['mood']);
            }
        } elseif (is_string($decoded)) {
            $mood = trim($decoded, " \t\n\r\"'");
        }

        if ($mood === null && preg_match('/(?:mood|tone|настроение)\s*[:=]\s*"?([a-zA-Z][a-zA-Z\s\-]+)"?/i', $json, $matches)) {
            $mood = $matches[1];
        }

        if ($mood === null) {
            throw new RuntimeException('Could not parse overall mood from LLM response: ' . mb_substr($raw, 0, 300));
        }

        $normalized = $this->normalizeMood($mood);
        if ($normalized === null) {
            echo "⚠️ ИИ вернул настроение вне шкалы ('" . trim($mood) . "'), использую 'neutral'.\n";
            return 'neutral';
        }

        return $normalized;
    }

    /**
     * Recursively flatten raw LLM items into plain summary strings.
     *
     * Handles nested arrays, {"discussions": [...]} blobs and
     * double-encoded JSON strings.
     *
     * @param array<int|string, mixed> $items
     * @return array<int, string>
     */
    private function flattenSummaries(array $items): array
    {
        $summaries = [];
        foreach ($items as $item) {
            foreach ($this->unwrapSummaryItem($item) as $text) {
                if ($text !== '') {
                    $summaries[] = $text;
                }
            }
        }

        return $summaries;
    }

    /**
     * Unwrap a single raw LLM item into plain summary strings.
     *
     * @return array<int, string>
     */
    private function unwrapSummaryItem(mixed $item): array
    {
        if (is_array($item)) {
            if (array_key_exists('discussions', $item) && is_array($item['discussions'])) {
                return $this->flattenSummaries($item['discussions']);
            }
            if (array_key_exists('summary', $item) && is_string($item['summary'])) {
                return $this->unwrapSummaryItem($item['summary']);
            }
            if (array_key_exists('discussion', $item) && is_string($item['discussion'])) {
                return $this->unwrapSummaryItem($item['discussion']);
            }
            if (array_is_list($item)) {
                return $this->flattenSummaries($item);
            }

            return [];
        }

        if (!is_string($item)) {
            return [];
        }

        $trimmed = trim($item);
        if ($trimmed === '') {
            return [];
        }

        // Double-encoded JSON string — unwrap one level deeper
        if (preg_match('/^[\{\["\']/', $trimmed)) {
            $decoded = $this->jsonDecode($trimmed);
            if (is_array($decoded) || is_string($decoded)) {
                return $this->unwrapSummaryItem($decoded);
            }
        }

        return [trim($trimmed, " \t\n\r\"'")];
    }

    /**
     * Some models answer in prose instead of the required JSON — recognize
     * the explicit "no discussions" answer and normalize it to an empty list.
     *
     * @param array<int, string> $summaries
     * @return array<int, string>
     */
    private function normalizeNoDiscussionsAnswer(array $summaries): array
    {
        if (count($summaries) !== 1) {
            return $summaries;
        }

        if (preg_match('/\b(no|none|zero)\b[^\n]{0,60}\bdiscussions?\b/i', $summaries[0])) {
            return [];
        }

        return $summaries;
    }

    /**
     * Map a raw mood string to a valid scale value; null when hopeless.
     */
    private function normalizeMood(string $value): ?string
    {
        $clean = strtolower(trim($value));
        $clean = (string)preg_replace('/[^a-z\s\-]/', '', $clean);
        $clean = (string)preg_replace('/\s+/', ' ', trim($clean));

        if (in_array($clean, PromptBuilder::MOOD_SCALE, true)) {
            return $clean;
        }

        // Tolerate common off-scale variants of the same idea
        $aliases = [
            'very negative' => 'highly negative',
            'extremely negative' => 'very highly negative',
            'mildly negative' => 'slightly negative',
            'mixed' => 'neutral',
            'ambivalent' => 'neutral',
            'mildly positive' => 'slightly positive',
            'very positive' => 'highly positive',
            'extremely positive' => 'very highly positive',
        ];

        return $aliases[$clean] ?? null;
    }

    private function stripFences(string $raw): string
    {
        $trimmed = trim($raw);

        if (!str_contains($trimmed, '```')) {
            return $trimmed;
        }

        $inner = (string)preg_replace('/^\s*```(?:json)?\s*/i', '', $trimmed);
        $inner = (string)preg_replace('/```\s*$/', '', $inner);

        return trim($inner);
    }

    private function jsonDecode(string $json): mixed
    {
        try {
            return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }
}