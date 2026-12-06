<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use App\Ai\AiFactory;
use App\Ai\PromptBuilder;
use App\Chan\CatalogParser;
use App\Chan\ThreadParser;
use App\Config;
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

    // 2. Парсинг постов и картинок за вчерашний день
    $threadParser = new ThreadParser(null, (string)$config->get('timezone'));

    $twgData = ['posts' => [], 'context_posts' => [], 'images' => [], 'thread_no' => 0];
    if (!empty($found['twg'])) {
        $twgThread = $found['twg'][0];
        echo "📥 Парсинг /twg/ (тред #{$twgThread['no']}) за {$targetDate}...\n";
        $twgData = $threadParser->parseThreadForDate($twgThread['no'], $targetDate);
        echo "   -> Найдено постов за вчера: " . count($twgData['posts']) . "\n";
        echo "   -> Подтянуто контекстных родительских постов: " . count($twgData['context_posts']) . "\n";
        echo "   -> Найдено картинок за вчера: " . count($twgData['images']) . "\n";
    }

    $utwgData = ['posts' => [], 'context_posts' => [], 'images' => [], 'thread_no' => 0];
    if (!empty($found['utwg'])) {
        $utwgThread = $found['utwg'][0];
        echo "📥 Парсинг /utwg/ (тред #{$utwgThread['no']}) за {$targetDate}...\n";
        $utwgData = $threadParser->parseThreadForDate($utwgThread['no'], $targetDate);
        echo "   -> Найдено постов за вчера: " . count($utwgData['posts']) . "\n";
        echo "   -> Подтянуто контекстных родительских постов: " . count($utwgData['context_posts']) . "\n";
        echo "   -> Найдено картинок за вчера: " . count($utwgData['images']) . "\n";
    }

    $totalPosts = count($twgData['posts']) + count($utwgData['posts']);
    if ($totalPosts === 0) {
        echo "⚠️ Суммарно 0 постов за вчерашний день во всех тредах. Выжимку делать не из чего.\n";
        exit(0);
    }

    // 3. Объединение изображений за вчерашний день
    $allImages = array_merge($twgData['images'], $utwgData['images']);
    echo "\n🖼 Всего картинок за вчерашний день по обоим тредам: " . count($allImages) . "\n";

    // 4. Генерация дайджеста через ИИ
    $digestText = '';
    if (!$skipAi) {
        echo "\n🧠 Генерация англоязычного дайджеста через AI (" . $config->get('ai_provider') . ")...\n";
        
        $promptBuilder = new PromptBuilder();
        $prompts = $promptBuilder->buildPrompts($targetDate, $twgData, $utwgData);

        $aiClient = AiFactory::create($config);
        $englishDigest = $aiClient->generateDigest($prompts['system'], $prompts['user']);
        echo "✅ Англоязычный дайджест успешно сгенерирован (" . mb_strlen($englishDigest) . " символов).\n";

        echo "\n------------------- [АНГЛОЯЗЫЧНЫЙ ДАЙДЖЕСТ (AI)] -------------------\n";
        echo $englishDigest . "\n";
        echo "--------------------------------------------------------------------\n\n";

        // 4.1 Перевод на русский язык через DeepL
        if ($config->has('deepl_api_key')) {
            echo "🌐 Перевод дайджеста на русский язык через DeepL API...\n";
            $deeplClient = new DeepLClient((string)$config->get('deepl_api_key'));
            $targetLang = (string)$config->get('deepl_target_lang', 'RU');
            $digestText = $deeplClient->translate($englishDigest, $targetLang, 'EN');
            echo "✅ Дайджест успешно переведен на {$targetLang} (" . mb_strlen($digestText) . " символов).\n";

            echo "\n------------------- [ИТОГОВЫЙ ДАЙДЖЕСТ (DeepL / RU)] -------------------\n";
            echo $digestText . "\n";
            echo "------------------------------------------------------------------------\n\n";
        } else {
            echo "⚠️ DEEPL_API_KEY не задан в .env. Публикуется оригинальный англоязычный дайджест.\n";
            $digestText = $englishDigest;
        }
    } else {
        $digestText = "🗓 **DAILY DIGEST for {$targetDate}**\n\n(AI generation skipped via --skip-ai flag)";
    }

    // 5. Публикация в Telegram
    if ($isDryRun) {
        echo "ℹ️ DRY RUN активен. Отправка в Telegram пропущена.\n";
        echo "Будет отправлено постов: 1 текст + " . ceil(count($allImages) / 10) . " медиагрупп(ы).\n";
    } else {
        echo "📤 Публикация дайджеста в Telegram-канал...\n";
        $botToken = (string)$config->get('telegram_bot_token');
        $chatId = (string)$config->get('telegram_chat_id');
        $disableNotif = (bool)$config->get('telegram_disable_notification');

        $publisher = new TelegramPublisher($botToken, $chatId, $disableNotif);
        $publisher->sendDigest($digestText);
        echo "✅ Текстовый дайджест опубликован!\n";

        if (!empty($allImages)) {
            echo "📤 Отправка " . count($allImages) . " картинок альбомами...\n";
            $sentImages = $publisher->sendMediaAlbums($allImages);
            echo "✅ Отправлено картинок: {$sentImages}!\n";
        }
    }

    echo "\n🎉 Успешно завершено!\n";
} catch (Throwable $e) {
    echo "\n❌ КРИТИЧЕСКАЯ ОШИБКА: " . $e->getMessage() . "\n";
    echo $e->getTraceAsString() . "\n";
    $alert->sendExecutionErrorAlert($e);
    exit(1);
}
