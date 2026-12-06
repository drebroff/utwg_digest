<?php

declare(strict_types=1);

namespace App\Storage;

use DateTimeImmutable;
use PDO;
use RuntimeException;

/**
 * Tracks "thread missing" streaks in SQLite.
 *
 * Used to suppress noisy daily alerts: an email alert is sent only after
 * a thread has been missing for N consecutive days (default 3).
 */
class StateStore
{
    private string $dbPath;
    private ?PDO $pdo = null;

    public function __construct(?string $dbPath = null)
    {
        $this->dbPath = $dbPath ?? dirname(__DIR__, 2) . '/data/state.sqlite';

        $dir = dirname($this->dbPath);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Не удалось создать каталог для базы состояния: {$dir}");
        }
    }

    /**
     * Record that the thread was missing on the given date.
     * Increments the streak if the previous miss was the day before,
     * resets to 1 after a gap, and is idempotent for the same date.
     *
     * @return int Current streak length (1-based)
     */
    public function recordMissing(string $threadCode, string $date): int
    {
        $row = $this->fetchRow($threadCode);
        $streak = 1;

        if ($row !== null && $row['last_missing_date'] !== null) {
            if ($row['last_missing_date'] === $date) {
                // Same day processed twice — keep the streak as is
                $streak = max(1, (int)$row['missing_streak']);
            } else {
                $diffDays = $this->daysBetween($row['last_missing_date'], $date);
                $streak = ($diffDays === 1) ? (int)$row['missing_streak'] + 1 : 1;
            }
        }

        $this->db()->prepare(
            'INSERT INTO thread_missing_streak (thread_code, missing_streak, last_missing_date)
             VALUES (:code, :streak, :date)
             ON CONFLICT(thread_code) DO UPDATE SET
                missing_streak = :streak,
                last_missing_date = :date'
        )->execute([':code' => $threadCode, ':streak' => $streak, ':date' => $date]);

        return $streak;
    }

    /**
     * Record that the thread was found — resets the streak episode.
     */
    public function recordFound(string $threadCode): void
    {
        $this->db()->prepare('DELETE FROM thread_missing_streak WHERE thread_code = :code')
            ->execute([':code' => $threadCode]);
    }

    public function getStreak(string $threadCode): int
    {
        $row = $this->fetchRow($threadCode);
        return $row !== null ? (int)$row['missing_streak'] : 0;
    }

    /**
     * Whether an email alert should be sent for the current streak episode.
     * Sends once per episode: repeated runs on later days do not re-alert
     * until the thread has been found again (which resets the episode).
     */
    public function shouldAlert(string $threadCode, int $threshold): bool
    {
        $row = $this->fetchRow($threadCode);
        if ($row === null) {
            return false;
        }

        $streak = (int)$row['missing_streak'];
        $alertedStreak = $row['alerted_streak'] !== null ? (int)$row['alerted_streak'] : null;

        return $streak >= $threshold && ($alertedStreak === null || $streak < $alertedStreak);
    }

    /**
     * Mark the thread as alerted today (email was sent for this episode).
     */
    public function markAlerted(string $threadCode, string $date): void
    {
        $this->db()->prepare(
            'UPDATE thread_missing_streak
             SET last_alert_date = :date, alerted_streak = missing_streak
             WHERE thread_code = :code'
        )->execute([':code' => $threadCode, ':date' => $date]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchRow(string $threadCode): ?array
    {
        $stmt = $this->db()->prepare('SELECT * FROM thread_missing_streak WHERE thread_code = :code');
        $stmt->execute([':code' => $threadCode]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? $row : null;
    }

    private function daysBetween(string $fromDate, string $toDate): int
    {
        $from = DateTimeImmutable::createFromFormat('!Y-m-d', $fromDate);
        $to = DateTimeImmutable::createFromFormat('!Y-m-d', $toDate);

        if ($from === false || $to === false) {
            throw new RuntimeException("Некорректный формат даты: {$fromDate} / {$toDate}");
        }

        return (int)$from->diff($to)->format('%a');
    }

    private function db(): PDO
    {
        if ($this->pdo === null) {
            $this->pdo = new PDO('sqlite:' . $this->dbPath);
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS thread_missing_streak (
                    thread_code       TEXT PRIMARY KEY,
                    missing_streak    INTEGER NOT NULL DEFAULT 0,
                    last_missing_date TEXT,
                    last_alert_date   TEXT,
                    alerted_streak    INTEGER
                )'
            );
        }

        return $this->pdo;
    }
}
