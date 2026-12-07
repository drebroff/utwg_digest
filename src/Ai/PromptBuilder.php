<?php

declare(strict_types=1);

namespace App\Ai;

use RuntimeException;

/**
 * Per-thread prompt builder for the split /twg/ & /utwg/ digest pipelines.
 *
 * Every prompt targets exactly ONE thread, so LLM analysis of /twg/ and
 * /utwg/ never mixes: each thread gets its own discussions pass and its
 * own mood pass.
 */
class PromptBuilder
{
    private const MAX_POSTS_PER_THREAD = 35;
    private const MAX_POST_CHARS = 450;

    /** Canonical mood scale the LLM must pick exactly one value from. */
    public const MOOD_SCALE = [
        'very highly negative',
        'highly negative',
        'negative',
        'slightly negative',
        'neutral',
        'slightly positive',
        'positive',
        'highly positive',
        'very highly positive',
    ];

    private const THREAD_META = [
        'twg' => [
            'title' => '/twg/ (Tech Workers General)',
            'about' => 'employed tech workers: workplaces, management, code, career progression, compensation, overemployment, layoffs',
        ],
        'utwg' => [
            'title' => '/utwg/ (Unemployable Tech Workers General)',
            'about' => 'unemployed tech workers and job seekers: hiring market conditions, interviews, resumes, leetcode, career pivots',
        ],
    ];

    /**
     * Prompts for the FIRST parser function: meaningful post detection from
     * yesterday + one short sentence of summary per discussion.
     *
     * @param string $threadKey 'twg'|'utwg'
     * @param string $targetDate YYYY-MM-DD
     * @param array<string, mixed> $threadData Thread data from ThreadParser
     * @return array{system: string, user: string}
     */
    public function buildDiscussionPrompts(string $threadKey, string $targetDate, array $threadData): array
    {
        $meta = $this->threadMeta($threadKey);

        $system = <<<SYSTEM
You are an objective tech analyst. Analyze yesterday's posts of a single 4chan /g/ thread:
{$meta['title']} — {$meta['about']}.

Your ONLY task: detect MEANINGFUL DISCUSSIONS in yesterday's posts below.
A meaningful discussion is a substantive exchange or a notable single-topic thread of thought
(several anons debating RTO mandates, salary tiers, layoffs, interview processes, tech stacks, etc.).
Ignore spam, one-word replies and flame bait that went nowhere — UNLESS such posts sparked a real discussion.

CRITICAL RULES:
1. Summarize EACH discussion in EXACTLY ONE short sentence: dry, factual, no sarcasm, no editorial bias.
2. NO POST NUMBERS OR POST IDs: never mention #109872859 or "post 123". Refer to participants neutrally:
   "one developer", "several commenters", "a job applicant".
3. OUTPUT FORMAT — STRICT JSON ONLY, no markdown fences, no text before or after:
   {"discussions": ["First discussion in one sentence.", "Second discussion in one sentence."]}
   If there are NO meaningful discussions at all, return exactly: {"discussions": []}
4. Typically 1-5 discussions; include only genuinely meaningful ones.
5. Write entirely in ENGLISH.
SYSTEM;

        $user = "Thread: {$meta['title']}\nDigest date: {$targetDate}\n\n";
        $user .= $this->formatThreadContent($threadData);
        $user .= "\n\nDetect the meaningful discussions of this thread and return STRICT JSON "
            . '{"discussions": [...]}' . " with exactly one sentence per discussion. English only.";

        return ['system' => $system, 'user' => $user];
    }

    /**
     * Prompts for the SECOND parser function: overall mood detection of ONE
     * thread from ALL yesterday's messages — even single stray posts carry
     * mood, so the mood must be gradable when discussions are absent too.
     *
     * @param string $threadKey 'twg'|'utwg'
     * @param string $targetDate YYYY-MM-DD
     * @param array<string, mixed> $threadData Thread data from ThreadParser
     * @return array{system: string, user: string}
     */
    public function buildMoodPrompts(string $threadKey, string $targetDate, array $threadData): array
    {
        $meta = $this->threadMeta($threadKey);

        $scale = implode("\n - ", self::MOOD_SCALE);

        $system = <<<SYSTEM
You are a sentiment analyst for a single 4chan /g/ thread:
{$meta['title']} — {$meta['about']}.

Your ONLY task: grade the OVERALL MOOD of yesterday's messages in this thread.
The mood reflects the general vibes of ALL messages — even single stray posts carry mood
(one bitter rant, one excited offer story, depressive NEETposting, calm neutral tech talk, etc.).
Do NOT summarize topics; grade ONLY the emotional tone of the thread as a whole.

GRADE THE MOOD ON THIS EXACT SCALE (pick EXACTLY ONE value, lowercased):
 - {$scale}

RULES:
1. OUTPUT FORMAT — STRICT JSON ONLY, no markdown fences, no text before or after:
   {"mood": "<one value from the scale>"}
2. Write entirely in ENGLISH. Output ONLY the JSON.
SYSTEM;

        $user = "Thread: {$meta['title']}\nDigest date: {$targetDate}\n\n";
        $user .= $this->formatThreadContent($threadData);
        $user .= "\n\nGrade the overall mood of these messages on the scale above and return STRICT JSON "
            . '{"mood": "..."}' . ". English only.";

        return ['system' => $system, 'user' => $user];
    }

    /**
     * @param array<string, mixed> $data Thread data (posts, context_posts)
     */
    private function formatThreadContent(array $data): string
    {
        $lines = [];

        if (!empty($data['context_posts'])) {
            $lines[] = "--- [Dialogue Context] ---";
            $slicedContext = array_slice($data['context_posts'], 0, 5);
            foreach ($slicedContext as $cp) {
                $lines[] = sprintf(
                    "[Anon reply]: %s",
                    $this->truncate($cp['text'], self::MAX_POST_CHARS)
                );
            }
            $lines[] = "--- [Yesterday's Posts] ---";
        }

        $posts = $data['posts'] ?? [];

        // Filter out spam / 1-word posts (< 10 chars)
        $meaningful = array_values(array_filter($posts, function ($p) {
            return mb_strlen(trim((string)$p['text'])) >= 10;
        }));

        // Sort by quote count (dialogue relevance)
        usort($meaningful, function ($a, $b) {
            return count($b['quotes'] ?? []) <=> count($a['quotes'] ?? []);
        });

        $topPosts = array_slice($meaningful, 0, self::MAX_POSTS_PER_THREAD);

        foreach ($topPosts as $post) {
            $lines[] = sprintf(
                "[Anon]: %s",
                $this->truncate((string)$post['text'], self::MAX_POST_CHARS)
            );
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, array{title: string, about: string}> $threadKey
     */
    private function threadMeta(string $threadKey): array
    {
        if (!isset(self::THREAD_META[$threadKey])) {
            throw new RuntimeException("Unknown thread key: '{$threadKey}'. Expected one of: twg, utwg.");
        }

        return self::THREAD_META[$threadKey];
    }

    private function truncate(string $text, int $maxChars): string
    {
        $clean = preg_replace('/\s+/', ' ', trim($text));
        if (mb_strlen($clean) <= $maxChars) {
            return $clean;
        }

        return mb_substr($clean, 0, $maxChars) . '...';
    }
}