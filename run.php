<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use App\Ai\AiFactory;
use App\Ai\PromptBuilder;
use App\Ai\ThreadDigestParser;
use App\Chan\CatalogParser;
use App\Chan\ThreadParser;
use App\Config;
use App\Digest\ThreadDigestComposer;
use App\Notifier\EmailAlert;
use App\Storage\StateStore;
use App\Telegram\TelegramPublisher;
use App\Translation\DeepLClient;

$options = getopt('', ['date:', 'dry-run', 'skip-ai', 'help']);

if (isset($options['help'])) {
    echo <<<HELP
4chan /twg/ & /utwg/ Daily Digest Bot

Использование:
  php run.php [опции]

Опции:
  --date=YYYY-MM-DD  Указать дату для анализа (по умолчанию: вчера)
  --dry-run          Тестовый запуск: без отправки сообщений и картинок в Telegram
  --skip-ai          Пропустить вызов ИИ (для проверки парсинга и картинок)
  --help             Показать эту справку

HELP;
    exit(0);
}

$isDryRun = isset($options['dry-run']);
$skipAi = isset($options['skip-ai']);

$config = Config::getInstance();
$alert = new EmailAlert($config);

// Состояние пропавших тредов (SQLite): email-алерт только после N дней подряд
$threadLabels = ['twg' => '/twg/', 'utwg' => '/utwg/'];
$stateDbPath = $config->get('state_db_path');
$stateStore = new StateStore(is_string($stateDbPath) && $stateDbPath !== '' ? $stateDbPath : null);
$alertThreshold = max(1, (int)$config->get('thread_missing_alert_days', 3));

$sendTelegramNotices = function (array $notices) use ($config, $isDryRun): void {
    if (empty($notices)) {
        return;
    }
    if ($isDryRun) {
        echo "ℹ️ DRY RUN активен. Уведомления в Telegram пропущены:\n- " . implode("\n- ", $notices) . "\n";
        return;
    }
    $publisher = new TelegramPublisher(
        (string)$config->get('telegram_bot_token'),
        (string)$config->get('telegram_chat_id'),
        (bool)$config->get('telegram_disable_notification')
    );
    foreach ($notices as $notice) {
        try {
            $publisher->sendNotice($notice);
            echo "✅ Уведомление отправлено в Telegram: {$notice}\n";
        } catch (Throwable $e) {
            echo "⚠️ Не удалось отправить уведомление в Telegram: " . $e->getMessage() . "\n";
        }
    }
};

$targetDate = $options['date'] ?? (new DateTimeImmutable('yesterday', new DateTimeZone((string)$config->get('timezone'))))->format('Y-m-d');

echo "====================================================\n";
echo "🚀 4chan /twg/ & /utwg/ Daily Digest Runner\n";
echo "📅 Целевая дата: {$targetDate}\n";
echo "🌍 Часовой пояс: " . $config->get('timezone') . "\n";
echo "🧠 AI Провайдер: " . $config->get('ai_provider') . "\n";
echo "🤖 Режим публикации: " . ($isDryRun ? "DRY RUN (без отправки в TG)" : "PRODUCTION") . "\n";
echo "====================================================\n\n";

try {
    // 1. Поиск тредов в каталоге 4chan /g/
    echo "🔍 Сканирование каталога 4chan /g/ на наличие /twg/ и /utwg/...\n";
    $catalogParser = new CatalogParser();
    $found = $catalogParser->findTargetThreads();

    // Отслеживание дней подряд, когда тред не найден (SQLite)
    $missingCodes = [];
    foreach (['twg', 'utwg'] as $code) {
        if (empty($found[$code])) {
            $missingCodes[] = $code;
        } else {
            $stateStore->recordFound($code);
        }
    }

    $tgNotices = [];
    $alertSent = false;

    if (!empty($missingCodes)) {
        $alertMissing = [];
        foreach ($missingCodes as $code) {
            $streak = $stateStore->recordMissing($code, $targetDate);
            echo "⚠️ Тред {$threadLabels[$code]} не найден в каталоге (день {$streak} подряд).\n";
            $tgNotices[] = "Тред {$threadLabels[$code]} сегодня был не найден.";

            if ($streak >= $alertThreshold && $stateStore->shouldAlert($code, $alertThreshold)) {
                $alertMissing[] = $threadLabels[$code];
                $stateStore->markAlerted($code, $targetDate);
            }
        }

        if (!empty($alertMissing)) {
            echo "🚨 Треды отсутствуют {$alertThreshold} дня подряд, отправляю email-алерт: " . implode(', ', $alertMissing) . "\n";
            $alert->sendThreadNotFoundAlert($alertMissing, 'https://boards.4chan.org/g/catalog', $alertThreshold);
            $alertSent = true;
        }
    }

    // Ежедневное уведомление о пропавших тредах — в Telegram, а не на почту
    $sendTelegramNotices($tgNotices);

    if (empty($found['twg']) && empty($found['utwg'])) {
        echo "❌ Ни один целевой тред не найден в каталоге. Дайджест сегодня не выпускается.\n";
        // Код ошибки (1) — только если отправлен email-алерт, иначе успешное завершение
        exit($alertSent ? 1 : 0);
    }

    // 2. Общие зависимости раздельных пайплайнов
    $threadParser = new ThreadParser(null, (string)$config->get('timezone'));
    $composer = new ThreadDigestComposer();

    $deeplClient = null;
    if ($config->has('deepl_api_key')) {
        $deeplClient = new DeepLClient((string)$config->get('deepl_api_key'));
    }
    $deeplTargetLang = (string)$config->get('deepl_target_lang', 'RU');

    $threadDigestParser = null;
    if (!$skipAi) {
        $threadDigestParser = new ThreadDigestParser(AiFactory::create($config), new PromptBuilder());
    }

    $publisher = null;
    if (!$isDryRun) {
        $publisher = new TelegramPublisher(
            (string)$config->get('telegram_bot_token'),
            (string)$config->get('telegram_chat_id'),
            (bool)$config->get('telegram_disable_notification')
        );
    }

    // 3. Раздельная обработка тредов: /twg/ и /utwg/ никак не смешиваются
    $published = 0;
    foreach (['twg', 'utwg'] as $code) {
        if (empty($found[$code])) {
            continue; // Отсутствующий тред уже обработан уведомлениями выше
        }
        $thread = $found[$code][0];
        $label = $threadLabels[$code];

        echo "\n" . str_repeat('=', 60) . "\n";
        echo "📦 Тред {$label} (№{$thread['no']})\n";

        echo "📥 Парсинг {$label} за {$targetDate}...\n";
        $data = $threadParser->parseThreadForDate((int)$thread['no'], $targetDate);
        echo "   -> Постов за вчера: " . count($data['posts'])
            . " | контекстных: " . count($data['context_posts'])
            . " | картинок: " . count($data['images']) . "\n";

        if (count($data['posts']) === 0) {
            echo "⚠️ Вчера в {$label} не было постов — данных для дайджеста нет.\n";
            $sendTelegramNotices(["Вчера в треде {$label} не было ни одного поста ({$targetDate})."]);
            continue;
        }

        // 3.1 Генерация дайджеста треда через ИИ (раздельно)
        if ($skipAi) {
            echo "⏭️ [--skip-ai] Вызов ИИ для {$label} пропущен.\n";
            $digestText = "🗓 Дайджест {$label} за {$targetDate}\n\n(Генерация ИИ пропущена через --skip-ai)";
        } else {
            try {
                echo "🧠 [{$label}] Поиск содержательных обсуждений за {$targetDate}...\n";
                $discussions = $threadDigestParser->extractMeaningfulDiscussions($code, $targetDate, $data);
                echo "   -> Обсуждений найдено: " . count($discussions) . "\n";

                echo "🧠 [{$label}] Оценка общего настроения треда...\n";
                $mood = $threadDigestParser->detectOverallMood($code, $targetDate, $data);
                echo "   -> Настроение: {$mood}\n";

                if ($deeplClient !== null && $discussions !== []) {
                    echo "🌐 [{$label}] Перевод " . count($discussions) . " выжимок через DeepL...\n";
                    try {
                        $discussions = $deeplClient->translateBatch($discussions, $deeplTargetLang, 'EN');
                    } catch (Throwable $e) {
                        echo "⚠️ [{$label}] DeepL недоступен, выжимки останутся на английском: " . $e->getMessage() . "\n";
                    }
                }

                if ($discussions === []) {
                    $digestText = $composer->composeVibesOnly($label, $targetDate, $mood);
                } else {
                    $digestText = $composer->composeDigest($label, $targetDate, $discussions, $mood);
                }

                echo "\n------------------- [ДАЙДЖЕСТ {$label}] -------------------\n";
                echo $digestText . "\n";
                echo "-------------------------------------------------------------\n\n";
            } catch (Throwable $e) {
                echo "❌ [{$label}] Не удалось сгенерировать дайджест: " . $e->getMessage() . "\n";
                $sendTelegramNotices(["Не удалось сгенерировать дайджест для {$label} за {$targetDate}."]);
                continue;
            }
        }

        // 3.2 Публикация дайджеста треда + картинок именно этого треда
        if ($isDryRun) {
            echo "ℹ️ [{$label}] DRY RUN: публикация пропущена (1 текст + "
                . ceil(count($data['images']) / 10) . " медиагрупп(ы)).\n";
        } else {
            echo "📤 [{$label}] Публикация дайджеста в Telegram...\n";
            $publisher->sendDigest($digestText);
            echo "✅ [{$label}] Дайджест опубликован!\n";

            if (!empty($data['images'])) {
                echo "📤 [{$label}] Отправка " . count($data['images']) . " картинок альбомами...\n";
                $sentImages = $publisher->sendMediaAlbums($data['images']);
                echo "✅ [{$label}] Отправлено картинок: {$sentImages}\n";
            }
        }
        $published++;
    }

    echo "\n🎉 Успешно завершено! Дайджестов опубликовано: {$published}.\n";
} catch (Throwable $e) {
    echo "\n❌ КРИТИЧЕСКАЯ ОШИБКА: " . $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
    $alert->sendExecutionErrorAlert($e);
    exit(1);
}