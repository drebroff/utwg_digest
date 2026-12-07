<?php

declare(strict_types=1);

namespace App\Digest;

/**
 * Composes the final Russian Telegram message for a SINGLE thread digest.
 *
 * The message skeleton is hardcoded Russian (no translation), so the output
 * format never breaks. Only the discussion summaries arrive pre-translated
 * (via DeepL). Mood values come from the LLM in English (one of
 * PromptBuilder::MOOD_SCALE) and are deterministically mapped to Russian,
 * so the grading stays consistent between runs.
 */
class ThreadDigestComposer
{
    /** @var array<string, string> EN mood value (PromptBuilder::MOOD_SCALE) => Russian label */
    private const MOOD_RU = [
        'very highly negative' => 'крайне негативное',
        'highly negative' => 'сильно негативное',
        'negative' => 'негативное',
        'slightly negative' => 'слегка негативное',
        'neutral' => 'нейтральное',
        'slightly positive' => 'слегка позитивное',
        'positive' => 'позитивное',
        'highly positive' => 'сильно позитивное',
        'very highly positive' => 'крайне позитивное',
    ];

    private const FALLBACK_MOOD_RU = 'нейтральное';

    /**
     * Deterministic EN -> RU mood mapping (no DeepL involved).
     */
    public function moodToRussian(string $mood): string
    {
        $key = strtolower(trim((string)preg_replace('/\s+/', ' ', $mood)));

        return self::MOOD_RU[$key] ?? self::FALLBACK_MOOD_RU;
    }

    /**
     * Full digest: header + numbered one-sentence discussion summaries + mood line.
     *
     * @param string $threadLabel '/twg/'|'/utwg/'
     * @param array<int, string> $discussionSummaries Pre-translated summaries (RU)
     * @param string $mood EN mood value from PromptBuilder::MOOD_SCALE
     */
    public function composeDigest(string $threadLabel, string $targetDate, array $discussionSummaries, string $mood): string
    {
        $moodRu = $this->moodToRussian($mood);

        $lines = [
            "🗓 Дайджест {$threadLabel} за {$targetDate}",
            '',
            "Вчера в {$threadLabel} прошли содержательные обсуждения:",
        ];

        foreach (array_values($discussionSummaries) as $index => $summary) {
            $lines[] = ($index + 1) . '. ' . trim((string)$summary);
        }

        $lines[] = '';
        $lines[] = "Общее настроение треда: {$moodRu}.";

        return implode("\n", $lines);
    }

    /**
     * Vibes-only message: no meaningful discussions detected yesterday,
     * but the overall mood is still gradable from single stray messages.
     *
     * @param string $threadLabel '/twg/'|'/utwg/'
     * @param string $mood EN mood value from PromptBuilder::MOOD_SCALE
     */
    public function composeVibesOnly(string $threadLabel, string $targetDate, string $mood): string
    {
        $moodRu = $this->moodToRussian($mood);

        return "🗓 Дайджест {$threadLabel} за {$targetDate}\n\n"
            . "Содержательных обсуждений вчера в {$threadLabel} не обнаружено, "
            . "но общий вайб сообщений: {$moodRu}.";
    }
}