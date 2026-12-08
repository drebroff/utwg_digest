<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Ai\PromptBuilder;
use App\Chan\CatalogParser;
use App\Chan\ThreadParser;
use App\Telegram\TelegramPublisher;
use App\Translation\DeepLClient;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

echo "🧪 Запуск тестов компонентов...\n\n";

// Test 1: ThreadParser comment cleaning and quote extraction
echo "1. Тест очистки комментариев и цитат в ThreadParser... ";
$tp = new ThreadParser(null, 'UTC');
$rawHtml = "&gt;&gt;109848719<br>Hello anon!<br/>&gt;greentext line<br />Another line &#039;test&#039; &amp; &quot;quote&quot;";
$cleaned = $tp->cleanComment($rawHtml);
$quotes = $tp->extractQuotes($rawHtml);

assert($quotes === [109848719], "Quotes must contain 109848719");
assert(str_contains($cleaned, ">>109848719"), "Cleaned comment must have >>109848719");
assert(str_contains($cleaned, "Hello anon!"), "Cleaned comment must have text");
assert(str_contains($cleaned, ">greentext line"), "Cleaned comment must have greentext");
assert(str_contains($cleaned, "'test' & \"quote\""), "HTML entities must be decoded");
echo "OK!\n";

// Test 2: Per-thread PromptBuilder (discussions + mood prompts, /twg/ and /utwg/ separated)
echo "2. Тест раздельных промптов PromptBuilder (обсуждения + настроение)... ";
$builder = new PromptBuilder();
$twgMock = [
    'posts' => [
        ['no' => 101, 'time' => 1700000000 + 100, 'datetime' => '2026-09-21 00:15:00', 'quotes' => [100], 'text' => 'Same here bro.']
    ],
    'context_posts' => [
        ['no' => 100, 'time' => 1700000000 - 3600, 'datetime' => '2026-09-20 23:45:00', 'quotes' => [], 'text' => 'I got laid off yesterday.']
    ],
    'images' => [
        ['url' => 'https://i.4cdn.org/g/123.png', 'ext' => '.png']
    ]
];
$utwgMock = [
    'posts' => [
        ['no' => 201, 'time' => 1700000000 + 500, 'datetime' => '2026-09-21 01:00:00', 'quotes' => [], 'text' => 'Still no job. Sent 500 applications.']
    ],
    'context_posts' => [],
    'images' => []
];

$discussionPrompts = $builder->buildDiscussionPrompts('twg', '2026-09-21', $twgMock);
assert(str_contains($discussionPrompts['user'], 'I got laid off yesterday.'), "Discussion prompt must contain lookback parent context");
assert(str_contains($discussionPrompts['user'], 'Same here bro.'), "Discussion prompt must contain yesterday post");
assert(!str_contains($discussionPrompts['user'], 'Still no job.'), "Discussion prompt for /twg/ must NOT contain /utwg/ posts (separation)");
assert(str_contains($discussionPrompts['system'], '/twg/ (Tech Workers General)'), "Discussion system prompt must describe /twg/");
assert(str_contains($discussionPrompts['system'], 'STRICT JSON'), "Discussion system prompt must demand STRICT JSON");

$moodPrompts = $builder->buildMoodPrompts('utwg', '2026-09-21', $utwgMock);
assert(str_contains($moodPrompts['user'], 'Still no job.'), "Mood prompt must contain thread posts");
assert(str_contains($moodPrompts['system'], '/utwg/ (Unemployable Tech Workers General)'), "Mood system prompt must describe /utwg/");
assert(str_contains($moodPrompts['system'], 'slightly negative'), "Mood scale must be listed in system prompt");
assert(str_contains($moodPrompts['system'], 'very highly positive'), "Mood scale must include the top grade");

$unknownFailed = false;
try {
    $builder->buildDiscussionPrompts('unknown', '2026-09-21', $twgMock);
} catch (RuntimeException $e) {
    $unknownFailed = true;
}
assert($unknownFailed, "Unknown thread key must throw RuntimeException");
echo "OK!\n";

// Test 2b: ThreadDigestParser (2 functions: discussions + mood, separated per thread)
echo "2b. Тест ThreadDigestParser (обсуждения + настроение, раздельно по тредам)... ";

$mockAi = new class implements \App\Ai\AiClientInterface {
    public function generateDigest(string $systemPrompt, string $userPrompt): string {
        if (stripos($systemPrompt, 'sentiment analyst') !== false) {
            return "```json\n{\"mood\": \"slightly negative\"}\n```";
        }
        return "```json\n{\"discussions\": [\"Anons debated return-to-office mandates and hybrid policy tradeoffs.\", \"Several devs compared remote salary tiers versus local market rates.\"]}\n```";
    }
};
$parser = new \App\Ai\ThreadDigestParser($mockAi, new PromptBuilder());

$discussions = $parser->extractMeaningfulDiscussions('twg', '2026-09-21', $twgMock);
assert(count($discussions) === 2, "Must parse 2 discussions from fenced JSON");
assert(str_contains($discussions[0], 'return-to-office'), "First discussion summary must match");
assert(str_contains($discussions[1], 'salary tiers'), "Second discussion summary must match");

$mood = $parser->detectOverallMood('utwg', '2026-09-21', $utwgMock);
assert($mood === 'slightly negative', "Must parse mood from fenced JSON");

// Empty discussions list is a valid answer
$mockEmpty = new class implements \App\Ai\AiClientInterface {
    public function generateDigest(string $systemPrompt, string $userPrompt): string {
        return '{"discussions": []}';
    }
};
$parserEmpty = new \App\Ai\ThreadDigestParser($mockEmpty, new PromptBuilder());
assert($parserEmpty->extractMeaningfulDiscussions('utwg', '2026-09-21', $utwgMock) === [], "Empty discussions JSON must yield empty list");

// Off-scale mood degrades to neutral
$mockOffScale = new class implements \App\Ai\AiClientInterface {
    public function generateDigest(string $systemPrompt, string $userPrompt): string {
        return '{"mood": "quantum uncertain"}';
    }
};
$parserOffScale = new \App\Ai\ThreadDigestParser($mockOffScale, new PromptBuilder());
assert($parserOffScale->detectOverallMood('twg', '2026-09-21', $twgMock) === 'neutral', "Off-scale mood must degrade to neutral");

// Unparseable mood must throw
$mockGarbage = new class implements \App\Ai\AiClientInterface {
    public function generateDigest(string $systemPrompt, string $userPrompt): string {
        return 'I refuse to answer, sorry!';
    }
};
$parserGarbage = new \App\Ai\ThreadDigestParser($mockGarbage, new PromptBuilder());
$garbageFailed = false;
try {
    $parserGarbage->detectOverallMood('twg', '2026-09-21', $twgMock);
} catch (RuntimeException $e) {
    $garbageFailed = true;
}
assert($garbageFailed, "Unparseable mood must throw RuntimeException");
// Модель вернула ВЕСЬ JSON одной строкой (двойное кодирование)
$mockDoubleEncoded = new class implements \App\Ai\AiClientInterface {
    public function generateDigest(string $systemPrompt, string $userPrompt): string {
        $inner = json_encode(['discussions' => ['Anons debated RTO mandates.', 'Devs compared remote salary tiers.']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return json_encode($inner); // "{\"discussions\": [...]}"
    }
};
$parserDouble = new \App\Ai\ThreadDigestParser($mockDoubleEncoded, new PromptBuilder());
$double = $parserDouble->extractMeaningfulDiscussions('twg', '2026-09-21', $twgMock);
assert(count($double) === 2, "Double-encoded JSON must unwrap to 2 discussions, got " . count($double));
assert($double[0] === 'Anons debated RTO mandates.', "First unwrapped discussion must match");
assert($double[1] === 'Devs compared remote salary tiers.', "Second unwrapped discussion must match");

// Элемент списка сам оказался JSON-блобом
$mockNestedBlob = new class implements \App\Ai\AiClientInterface {
    public function generateDigest(string $systemPrompt, string $userPrompt): string {
        if (stripos($systemPrompt, 'sentiment analyst') !== false) {
            return json_encode(json_encode(['mood' => 'highly positive']));
        }
        $blob = json_encode(['discussions' => ['A.', 'B.']], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return json_encode(['discussions' => [$blob]]);
    }
};
$parserNested = new \App\Ai\ThreadDigestParser($mockNestedBlob, new PromptBuilder());
$nested = $parserNested->extractMeaningfulDiscussions('utwg', '2026-09-21', $utwgMock);
assert($nested === ['A.', 'B.'], "JSON blob inside discussions list must be flattened, got: " . json_encode($nested));

// Настроение тоже пришло двойным кодированием
$nestedMood = $parserNested->detectOverallMood('twg', '2026-09-21', $twgMock);
assert($nestedMood === 'highly positive', "Double-encoded mood JSON must unwrap, got '{$nestedMood}'");

// Прозаический ответ "нет обсуждений" должен нормализоваться в пустой список
$mockProseNone = new class implements \App\Ai\AiClientInterface {
    public function generateDigest(string $systemPrompt, string $userPrompt): string {
        return 'No meaningful discussions found yesterday.';
    }
};
$parserProse = new \App\Ai\ThreadDigestParser($mockProseNone, new PromptBuilder());
assert($parserProse->extractMeaningfulDiscussions('twg', '2026-09-21', $twgMock) === [], "Prose 'no discussions' answer must yield empty list");
echo "OK!\n";

// Test 2c: ThreadDigestComposer (Russian templates + deterministic mood mapping)
echo "2c. Тест ThreadDigestComposer (шаблоны сообщений + шкала настроений)... ";
$composer = new \App\Digest\ThreadDigestComposer();

assert($composer->moodToRussian('highly positive') === 'сильно позитивное', "highly positive must map correctly");
assert($composer->moodToRussian('slightly negative') === 'слегка негативное', "slightly negative must map correctly");
assert($composer->moodToRussian('VERY HIGHLY NEGATIVE') === 'крайне негативное', "Mood mapping must be case-insensitive");
assert($composer->moodToRussian('nonsense') === 'нейтральное', "Unknown mood must fall back to neutral");

$digest = $composer->composeDigest('/twg/', '2026-09-21', ['Первое обсуждение.', 'Второе обсуждение.'], 'positive');
assert(str_contains($digest, '🗓 Дайджест /twg/ за 2026-09-21'), "Digest must have header");
assert(str_contains($digest, 'Вчера в /twg/ прошли содержательные обсуждения:'), "Digest must have intro line");
assert(str_contains($digest, '1. Первое обсуждение.'), "Digest must have numbered discussions");
assert(str_contains($digest, 'Общее настроение треда: позитивное.'), "Digest must end with mood line");

$vibes = $composer->composeVibesOnly('/utwg/', '2026-09-21', 'slightly negative');
assert(str_contains($vibes, 'Содержательных обсуждений вчера в /utwg/ не обнаружено'), "Vibes message must state no discussions");
assert(str_contains($vibes, 'слегка негативное'), "Vibes message must carry the mood");
echo "OK!\n";

// Test 3: Telegram Publisher splitting logic
echo "3. Тест разбивки сообщений Telegram при превышении лимита 4096 символов... ";
$reflector = new ReflectionClass(TelegramPublisher::class);
$splitMethod = $reflector->getMethod('splitMessage');
$splitMethod->setAccessible(true);
$publisher = new TelegramPublisher('dummy_token', '@dummy_chat');

$longText = str_repeat("Анон пошел на собеседование в галеру.\n", 150);
$chunks = $splitMethod->invoke($publisher, $longText);

assert(count($chunks) > 1, "Should split into multiple chunks");
foreach ($chunks as $chunk) {
    assert(mb_strlen($chunk) <= 4096, "Each chunk must not exceed 4096 chars");
}
echo "OK!\n";

// Test 4: DeepLClient endpoint auto-detection and translation parsing
echo "4. Тест DeepLClient (автоопределение эндпоинта Free/Pro и парсинг перевода)... ";
$freeClient = new DeepLClient('sample-key-1234:fx');
assert($freeClient->getEndpoint() === 'https://api-free.deepl.com/v2/translate', "Free key ending with :fx must resolve to Free endpoint");

$proClient = new DeepLClient('sample-pro-key-5678');
assert($proClient->getEndpoint() === 'https://api.deepl.com/v2/translate', "Pro key without :fx must resolve to Pro endpoint");

$mock = new MockHandler([
    new Response(200, [], json_encode([
        'translations' => [
            ['detected_source_language' => 'EN', 'text' => 'Доброе утро, погромисты!']
        ]
    ]))
]);
$handlerStack = HandlerStack::create($mock);
$mockGuzzle = new Client(['handler' => $handlerStack]);
$clientWithMock = new DeepLClient('test-key:fx', null, $mockGuzzle);
$translated = $clientWithMock->translate('Good morning, code monkeys!', 'RU', 'EN');
assert($translated === 'Доброе утро, погромисты!', "Translated text must match mock response");
echo "OK!\n";

// Test 4b: DeepLClient::translateBatch (один запрос на список текстов)
echo "4b. Тест DeepLClient::translateBatch (батч с сохранением позиций)... ";
$batchMock = new MockHandler([
    new Response(200, [], json_encode([
        'translations' => [
            ['detected_source_language' => 'EN', 'text' => 'Аноны спорили о возврате в офис.'],
            ['detected_source_language' => 'EN', 'text' => 'Несколько девов сравнивали зарплаты.'],
        ]
    ]))
]);
$batchClient = new DeepLClient('test-key:fx', null, new Client(['handler' => HandlerStack::create($batchMock)]));
$batch = $batchClient->translateBatch(['Anons debated RTO.', '', 'Several devs compared salaries.'], 'RU', 'EN');
assert($batch[0] === 'Аноны спорили о возврате в офис.', "First text must be translated");
assert($batch[1] === '', "Empty text must stay empty and keep its position");
assert($batch[2] === 'Несколько девов сравнивали зарплаты.', "Third text must keep its position");
echo "OK!\n";

// Test 5: DrupalPromptBuilder formatting & prompts
echo "5. Тест DrupalPromptBuilder (форматирование сообщений и промпта)... ";
$dpBuilder = new \App\Drupal\DrupalPromptBuilder();
$sampleMessages = [
    [
        'id' => 10,
        'date' => '14:20:00',
        'sender_username' => '@drupal_dev',
        'sender_name' => 'Иван Иванов',
        'text' => 'Ребята, кто сейчас ищет Drupal 10 разработчика на парт-тайм?',
        'reply_to_msg_id' => null,
    ],
    [
        'id' => 11,
        'date' => '14:22:15',
        'sender_username' => null,
        'sender_name' => 'Алексей',
        'text' => 'Мы ищем мидла на Symfony/Drupal, ставка от 2000$.',
        'reply_to_msg_id' => 10,
    ],
];
$prompts = $dpBuilder->buildPrompts('2026-09-22', 'drupal_rus', $sampleMessages);
assert(str_contains($prompts['system'], 'аналитик русскоязычных IT-сообществ'), "System prompt must have analyst persona");
assert(str_contains($prompts['user'], '@drupal_dev'), "User prompt must contain username @drupal_dev");
assert(str_contains($prompts['user'], 'Алексей (ответ на #10)'), "User prompt must contain sender name without username and reply id");
assert(str_contains($prompts['user'], '2000$'), "User prompt must contain message text");
echo "OK!\n";

// Test 6: DrupalJobMarketAnalyzer (парсинг ответа ИИ: позитивный, негативный и в markdown-блоке)
echo "6. Тест DrupalJobMarketAnalyzer (парсинг вердиктов ИИ)... ";

// 6.1 Позитивный сценарий с markdown-оберткой ```json ... ```
$mockAiPositive = new class implements \App\Ai\AiClientInterface {
    public function generateDigest(string $systemPrompt, string $userPrompt): string {
        return "```json\n" . json_encode([
            'has_job_discussion' => true,
            'topics' => ['поиск работы', 'вакансия'],
            'participants' => ['@drupal_dev', 'Алексей'],
            'summary' => 'Обсуждали поиск разработчика на проект со ставкой от 2000$',
            'post_text' => "🔥 **Бонус: сегодня в Drupal-сообществе (@drupal_rus)** искали работу и предлагали вакансии...",
        ]) . "\n```";
    }
};

$analyzerPositive = new \App\Drupal\DrupalJobMarketAnalyzer($mockAiPositive, $dpBuilder);
$resultPositive = $analyzerPositive->analyze('2026-09-22', 'drupal_rus', $sampleMessages);

assert($resultPositive['has_job_discussion'] === true, "Must detect job discussion");
assert($resultPositive['topics'] === ['поиск работы', 'вакансия'], "Topics must match");
assert($resultPositive['participants'] === ['@drupal_dev', 'Алексей'], "Participants must match");
assert(str_contains($resultPositive['post_text'], 'Бонус: сегодня в Drupal-сообществе'), "Post text must be populated");

// 6.2 Негативный сценарий (только технические обсуждения)
$mockAiNegative = new class implements \App\Ai\AiClientInterface {
    public function generateDigest(string $systemPrompt, string $userPrompt): string {
        return json_encode([
            'has_job_discussion' => false,
            'reason' => 'Участники обсуждали исключительно кэширование и views в Drupal 10.',
        ]);
    }
};

$analyzerNegative = new \App\Drupal\DrupalJobMarketAnalyzer($mockAiNegative, $dpBuilder);
$resultNegative = $analyzerNegative->analyze('2026-09-22', 'drupal_rus', $sampleMessages);

assert($resultNegative['has_job_discussion'] === false, "Must detect NO job discussion");
assert(str_contains($resultNegative['reason'], 'кэширование'), "Reason must be preserved");

// 6.3 Пустой список сообщений (без вызова ИИ)
$resultEmpty = $analyzerNegative->analyze('2026-09-22', 'drupal_rus', []);
assert($resultEmpty['has_job_discussion'] === false, "Empty messages must immediately return false");
echo "OK!\n";

// Test 7: GroqClient empty response diagnostics
echo "7. Тест GroqClient (подробности при пустом ответе API)... ";
$groqMock = new MockHandler([
    new Response(200, [], json_encode([
        'id' => 'chatcmpl-test',
        'model' => 'openai/gpt-oss-20b',
        'choices' => [
            [
                'index' => 0,
                'message' => [
                    'role' => 'assistant',
                    'content' => '',
                    'reasoning' => 'Some long reasoning trace',
                ],
                'finish_reason' => 'length',
            ],
        ],
        'usage' => [
            'prompt_tokens' => 120,
            'completion_tokens' => 4096,
            'total_tokens' => 4216,
        ],
    ])),
]);
$groqHttpClient = new Client(['handler' => HandlerStack::create($groqMock)]);
$groqClient = new \App\Ai\GroqClient('test-groq-key', 'openai/gpt-oss-20b', $groqHttpClient);

$caughtMessage = null;
try {
    $groqClient->generateDigest('system', 'user');
} catch (RuntimeException $e) {
    $caughtMessage = $e->getMessage();
}

assert($caughtMessage !== null, "GroqClient must throw RuntimeException on empty content");
assert(str_contains($caughtMessage, 'status=200'), "Error must include HTTP status");
assert(str_contains($caughtMessage, 'model=openai/gpt-oss-20b'), "Error must include model");
assert(str_contains($caughtMessage, 'finish_reason=length'), "Error must include finish_reason");
assert(str_contains($caughtMessage, 'reasoning_length=25'), "Error must include reasoning_length");
assert(str_contains($caughtMessage, '"completion_tokens":4096'), "Error must include usage");
assert(str_contains($caughtMessage, 'Raw response:'), "Error must include raw response");
echo "OK!\n";

// Test 8: CatalogParser subject priority (/twg/ OP mentioning /utwg/ in body)
echo "8. Тест CatalogParser (разделение /twg/ и /utwg/)... ";
$catalogMock = new MockHandler([
    new Response(200, [], json_encode([
        [
            'page' => 1,
            'threads' => [
                [
                    'no' => 110522952,
                    'sub' => '/twg/ - Tech Workers General',
                    'com' => 'Career Advice<br>People who will be going to /utwg/ shortly - https://layoffs.fyi',
                    'replies' => 120,
                ],
                [
                    'no' => 110515848,
                    'sub' => '/utwg/ - Unemployable Tech Workers General',
                    'com' => 'previous &gt;&gt;110463997',
                    'replies' => 80,
                ],
                [
                    'no' => 999999001,
                    'sub' => '',
                    'com' => 'Welcome to /utwg/ - Unemployable Tech Workers General',
                    'replies' => 10,
                ],
                [
                    'no' => 999999002,
                    'sub' => 'General thread',
                    'com' => 'Welcome to /twg/ - Tech Workers General',
                    'replies' => 15,
                ],
            ],
        ],
    ])),
]);
$catalogHttpClient = new Client(['handler' => HandlerStack::create($catalogMock)]);
$catalogParser = new CatalogParser($catalogHttpClient);
$foundThreads = $catalogParser->findTargetThreads();

assert(count($foundThreads['twg']) === 2, 'Expected 2 /twg/ threads');
assert($foundThreads['twg'][0]['no'] === 110522952, '/twg/ thread mentioning /utwg/ in OP body must be classified as twg');
assert($foundThreads['twg'][1]['no'] === 999999002, 'Comment-only /twg/ thread must be classified as twg');
assert(count($foundThreads['utwg']) === 2, 'Expected 2 /utwg/ threads');
assert($foundThreads['utwg'][0]['no'] === 110515848, '/utwg/ subject must be classified as utwg');
assert($foundThreads['utwg'][1]['no'] === 999999001, 'Comment-only /utwg/ thread must be classified as utwg');
echo "OK!\n";

echo "\n🎉 Все тесты компонентов успешно пройдены!\n";

