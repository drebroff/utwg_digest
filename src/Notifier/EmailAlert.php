<?php

declare(strict_types=1);

namespace App\Notifier;

use App\Config;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Email;
use Throwable;

class EmailAlert
{
    private ?Mailer $mailer = null;
    private string $toEmail;
    private string $fromEmail;
    private bool $isEnabled = false;

    public function __construct(?Config $config = null)
    {
        $config = $config ?? Config::getInstance();
        $dsn = (string)$config->get('smtp_dsn', '');
        $this->toEmail = (string)$config->get('alert_email_to', '');
        $this->fromEmail = (string)$config->get('alert_email_from', 'noreply@utwg-digest.local');

        if (!empty($dsn) && !empty($this->toEmail)) {
            try {
                $transport = Transport::fromDsn($dsn);
                $this->mailer = new Mailer($transport);
                $this->isEnabled = true;
            } catch (Throwable $e) {
                error_log("EmailAlert: Failed to initialize SMTP transport: " . $e->getMessage());
            }
        }
    }

    public function isConfigured(): bool
    {
        return $this->isEnabled;
    }

    /**
     * Send alert about threads missing for several days in a row.
     */
    public function sendThreadNotFoundAlert(array $missingTags, string $catalogUrl, int $daysInRow = 3): void
    {
        $tagsList = implode(', ', $missingTags);
        $subject = "🚨 [4chan Digest Alert] Тред не найден {$daysInRow} дня подряд: {$tagsList}";

        $body = "Здравствуйте!\n\n"
            . "Бот дайджестов 4chan обнаружил, что следующие целевые треды отсутствуют в каталоге /g/ "
            . "уже {$daysInRow} дня подряд:\n"
            . "- " . implode("\n- ", $missingTags) . "\n\n"
            . "URL каталога: {$catalogUrl}\n"
            . "Время проверки: " . date('Y-m-d H:i:s T') . "\n\n"
            . "Возможно, тред умер от бамплимита и не был перекатан, либо изменился формат заголовка.\n"
            . "Обратите внимание: ежедневные уведомления о пропаже треда на один день отправляются в Telegram-канал, а не на почту.\n";

        $this->send($subject, $body);
    }


    /**
     * Send alert about an unhandled execution error.
     */
    public function sendExecutionErrorAlert(Throwable $e, string $serviceName = '4chan Digest'): void
    {
        $subject = "💥 [{$serviceName} Alert] Критическая ошибка выполнения скрипта";

        $body = "Здравствуйте!\n\n"
            . "Во время работы сервиса \"{$serviceName}\" произошла критическая ошибка:\n\n"
            . "Исключение: " . get_class($e) . "\n"
            . "Сообщение: " . $e->getMessage() . "\n"
            . "Файл: " . $e->getFile() . ":" . $e->getLine() . "\n\n"
            . "Стек вызовов:\n" . $e->getTraceAsString() . "\n";

        $this->send($subject, $body);
    }

    private function send(string $subject, string $textBody): void
    {
        if (!$this->isEnabled || $this->mailer === null) {
            echo "[EmailAlert] SMTP не настроен. Алерт в консоль: {$subject}\n{$textBody}\n";
            return;
        }

        try {
            $email = (new Email())
                ->from($this->fromEmail)
                ->to($this->toEmail)
                ->subject($subject)
                ->text($textBody);

            $this->mailer->send($email);
            echo "[EmailAlert] Алерт успешно отправлен на {$this->toEmail}: {$subject}\n";
        } catch (Throwable $e) {
            error_log("[EmailAlert] Ошибка отправки email: " . $e->getMessage());
        }
    }
}
