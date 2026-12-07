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
 */
class ThreadDigestParser
{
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

        if (is_array($decoded)) {
            $list = isset($decoded['discussions']) && is_array($decoded['discussions'])
                ? $decoded['discussions']
                : $decoded;

            $summaries = [];
            foreach ($list as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $summaries[] = trim($item);
                }
            }

            // {"discussions": []} is a valid "no discussions" answer
            if (array_key_exists('discussions', $decoded) || $summaries !== []) {
                return $summaries;
            }
        }

        // Fallback for weaker models: one summary per non-empty line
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

        return $summaries;
    }

    private function parseMoodResponse(string $raw): string
    {
        $json = $this->stripFences($raw);

        $mood = null;
        $decoded = $this->jsonDecode($json);

        if (is_array($decoded)) {
            if (isset($decoded['mood']) && is_string($decoded['mood'])) {
                $mood = $decoded['mood'];
            }
        } elseif (is_string($decoded)) {
            $mood = $decoded;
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