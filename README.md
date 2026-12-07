# 4chan /twg/ & /utwg/ Daily Digest Bot

Автоматический бот на **PHP 8.2+**, который ежедневно собирает обсуждения из двух главных тредов айтишников на имиджборде 4chan (`/g/`):
- **/twg/** — *Tech Workers General* (трудоустроенные айтишники, галеры, лейоффы, оверэмплоймент).
- **/utwg/** — *Unemployable Tech Workers General* (безработные вкатуны и сеньоры, вой об отсутствии работы, сычевание, литкод).

Бот выгружает посты за вчерашний день, восстанавливает контекст цепочек (если анон вчера отвечал на реплику позавчера) и обрабатывает каждый тред **раздельно**: определяет содержательные обсуждения (одна выжимка-предложение на обсуждение) и оценивает общее настроение треда по 9-балльной шкале через LLM API (Groq, xAI Grok или Google Gemini), переводит выжимки на русский через **DeepL**, публикует **по одному дайджесту на тред** (плюс картинки этого треда альбомами) в Telegram-канал, а также отправляет Email-оповещения через **Brevo** в случае сбоев.

---

## ⚡ Особенности реализации

- **Умное дерево контекста**: Если анон вчера в `00:15` ответил на пост от `23:45` позавчера, бот находит родительский пост и передает его в модель с пометкой `[Контекст]`, чтобы суть спора не терялась.
- **Раздельные дайджесты /twg/ и /utwg/**: Каждый тред проходит собственный пайплайн ИИ — поиск содержательных обсуждений (одна выжимка-предложение на обсуждение) и оценка общего настроения. Если один тред не найден или его генерация упала — второй всё равно публикуется.
- **Оценка настроения по 9-балльной шкале**: От `very highly negative` до `very highly positive`; шкала зашита в промпт и детерминированно мапится в PHP, поэтому градация стабильна между запусками. Даже если содержательных обсуждений нет, дайджест выходит с vibes-оценкой по отдельным сообщениям.
- **Перевод через DeepL**: Выжимки обсуждений переводятся на русский батчем за один запрос; скелет сообщения — захардкоженный русский, поэтому формат не ломается.
- **Строгий лимит Telegram**: Выжимка укладывается в одно сообщение Telegram (до 3500 символов), сохраняя ленту канала компактной.
- **Пакетная публикация картинок**: Картинки за вчерашний день пакуются в альбомы до 10 штук (`sendMediaGroup`) с паузами во избежание флуд-контроля; картинки конкретного треда идут сразу после его дайджеста.
- **Уведомления о пропавших тредах**: Ежедневное отсутствие треда → краткое уведомление в Telegram; email-алерт через Brevo отправляется только если тред отсутствует N дней подряд (SQLite-стрик, `THREAD_MISSING_ALERT_DAYS`), плюс алерты при критических ошибках.
- **Развертывание на Oracle Cloud Always Free VPS**: Готовый скрипт развертывания одной командой с настройкой `crontab` на ежедневный запуск.

---

## 📋 Структура проекта

```text
utwg_digest/
├── deploy/
│   └── oracle_setup.sh       # Скрипт авторазвертывания на Oracle Cloud VPS
├── src/
│   ├── Ai/
│   │   ├── AiClientInterface.php
│   │   ├── AiFactory.php        # Фабрика выбора Groq / Grok / Gemini
│   │   ├── GeminiClient.php     # Клиент Google AI Studio (Gemini 2.0 Flash)
│   │   ├── GrokClient.php       # Клиент xAI Grok
│   │   ├── GroqClient.php       # Клиент Groq Cloud (Llama 3.3 70B)
│   │   ├── PromptBuilder.php    # Раздельные промпты: обсуждения + настроение
│   │   └── ThreadDigestParser.php # Разбор ответов ИИ: выжимки обсуждений + настроение
│   ├── Chan/
│   │   ├── CatalogParser.php    # Поиск /twg/ и /utwg/ в catalog.json
│   │   └── ThreadParser.php     # Фильтрация постов за вчера, контекст цитат, медиа
│   ├── Digest/
│   │   └── ThreadDigestComposer.php # Шаблоны русских дайджестов + шкала настроений
│   ├── Drupal/
│   │   ├── DrupalChatFetcher.php       # MTProto клиент (MadelineProto) для @drupal_rus
│   │   ├── DrupalPromptBuilder.php     # Промпт для выявления тем работы и рынка труда
│   │   └── DrupalJobMarketAnalyzer.php # Анализ сообщений через Grok AI
│   ├── Jobs/
│   │   ├── ArbeitnowFetcher.php        # Парсинг вакансий Arbeitnow API и резолвинг ATS
│   │   ├── JobPromptBuilder.php        # Промпт для валидации PHP/Symfony/Drupal/Magento
│   │   └── JobAnalyzer.php             # LLM-фильтрация (English, Remote/Hybrid) и дайджест
│   ├── Notifier/
│   │   └── EmailAlert.php       # Отправка SMTP алертов через Brevo
│   ├── Storage/
│   │   └── StateStore.php       # SQLite: дни подряд отсутствующих тредов
│   ├── Telegram/
│   │   └── TelegramPublisher.php# Публикация дайджеста и медиагрупп
│   ├── Translation/
│   │   └── DeepLClient.php       # Перевод выжимок на русский (в т.ч. батчем)
│   └── Config.php               # Загрузка конфигурации окружения
├── tests/
│   ├── test_components.php      # Unit-тесты компонентов (4chan + Drupal + AI)
│   └── test_jobs.php            # Unit-тесты модуля Arbeitnow & Jobs
├── .env.example                 # Шаблон переменных окружения
├── composer.json
├── run.php                      # Основной процесс: ежедневный дайджест 4chan
├── run_drupal.php               # Независимый процесс: мониторинг чата Drupal RU
└── run_jobs.php                 # Независимый процесс: европейские PHP-вакансии (Arbeitnow)
```

---

## 🔑 Получение API ключей

### 1. Бесплатный AI API
- **Groq (Рекомендуется)**:
  1. Зарегистрируйтесь на [console.groq.com](https://console.groq.com/).
  2. Перейдите в **API Keys** и создайте новый ключ.
  3. Используется быстрая модель `llama-3.3-70b-versatile` (ответ за 1-2 секунды).
- **xAI Grok**:
  1. Получите ключ на [console.x.ai](https://console.x.ai/).
  2. Модель `grok-beta` или `grok-2-latest`.

### 2. Telegram Bot & Канал
1. Создайте бота через [@BotFather](https://t.me/BotFather) в Telegram и сохраните токен (`TELEGRAM_BOT_TOKEN`).
2. Создайте канал и добавьте созданного бота в **администраторы канала** с правом публикации сообщений.
3. Укажите `TELEGRAM_CHAT_ID` (например, `@my_digest_channel`).

### 3. Email-алерты через Brevo
1. Зарегистрируйтесь на [app.brevo.com](https://app.brevo.com/) (бесплатно 300 писем/день).
2. Перейдите в **Settings** -> **Senders, Domains & Dedicated IPs** -> **SMTP** и сгенерируйте ключ.
3. Укажите в `.env`:
   ```env
   ALERT_EMAIL_TO=your_email@gmail.com
   ALERT_EMAIL_FROM=alerts@your-domain-or-brevo.com
   SMTP_DSN=smtp://your_brevo_account@example.com:xsmtpsib-your_brevo_master_key@smtp-relay.brevo.com:587
   ```

---

## 🚀 Развертывание на Oracle Cloud Always Free VPS

1. Подключитесь к VPS по SSH:
   ```bash
   ssh ubuntu@<IP_АДРЕС_ORACLE_VPS>
   ```
2. Склонируйте репозиторий:
   ```bash
   sudo git clone https://github.com/ВАШ_АККАУНТ/utwg_digest.git /opt/utwg_digest
   sudo chown -R ubuntu:ubuntu /opt/utwg_digest
   cd /opt/utwg_digest
   ```
3. Запустите скрипт автоматической настройки:
   ```bash
   ./deploy/oracle_setup.sh
   ```
4. Создайте `.env` и внесите ваши ключи:
   ```bash
   cp .env.example .env
   nano .env
   ```
5. Протестируйте запуск:
   ```bash
   php run.php --dry-run
   ```

Скрипт настроил `crontab` на запуск каждый день в 04:00 UTC (07:00 по МСК) с выводом в `/var/log/chan_digest.log`.

### 🔍 Диагностика и проверка на сервере:
- **Проверка времени и часового пояса сервера** (должен быть `Time zone: UTC`):
  ```bash
  timedatectl
  ```
- **Просмотр задания cron**:
  ```bash
  crontab -l
  ```
- **Просмотр логов работы**:
  ```bash
  cat /var/log/chan_digest.log
  # или онлайн-мониторинг:
  tail -f /var/log/chan_digest.log
  ```
- **Ручной запуск** (если нужно опубликовать дайджест прямо сейчас):
  ```bash
  cd /opt/utwg_digest && php run.php
  ```

---

## 🐘 Мониторинг чата Drupal RU (`run_drupal.php`)

Отдельный, независимый процесс для ежедневного анализа русскоязычного сообщества Drupal ([@drupal_rus](https://t.me/drupal_rus)).

### Как это работает:
1. По протоколу **Telegram MTProto (MadelineProto)** выгружает все сообщения из супергруппы `@drupal_rus` за прошедшие сутки.
2. Передает сообщения в **Grok (xAI)** с промптом поиска тем:
   - Рынок труда (зарплаты, рейты, кризис найма, сокращения).
   - Поиск работы (резюме, запросы на проекты).
   - Предложения работы (вакансии, заказы, субподряд).
3. **Публикация в канал `utwg_digest`:**
   - **Если темы работы обсуждались** — формирует бонусный пост с никами участников и тезисами сути спора/предложения и публикует его в канал.
   - **Если тем работы не было** — ничего не публикует (тихий пропуск с информационным логом).

### Настройка MTProto:
1. Зайдите на [my.telegram.org](https://my.telegram.org) -> **API development tools**.
2. Создайте приложение (App title и Short name любые, например `DrupalDigest`) и скопируйте `api_id` и `api_hash`.
3. Укажите в `.env`:
   ```env
   TELEGRAM_API_ID=12345678
   TELEGRAM_API_HASH=your_api_hash_here
   TELEGRAM_MADELINE_SESSION=data/drupal_session.madeline
   TELEGRAM_DRUPAL_CHAT=drupal_rus
   ENABLE_DRUPAL_BONUS=true
   ```
4. Выполните разовую интерактивную авторизацию в консоли:
   ```bash
   php run_drupal.php --auth
   ```
   Введите номер телефона (с кодом страны) и код из Telegram. Сессия сохранится в файл.

### Запуск и тестирование:
```bash
# Справка по всем опциям
php run_drupal.php --help

# Тестовый прогон за вчера без отправки в канал
php run_drupal.php --dry-run

# Проверка загрузки сообщений без обращения к ИИ
php run_drupal.php --skip-ai

# Запуск за конкретную дату
php run_drupal.php --date=2026-09-22 --dry-run
```

### Управление отдельным процессом в cron:
В `crontab` процесс прописан отдельной строкой:
```cron
30 4 * * * cd /opt/utwg_digest && /usr/bin/php run_drupal.php >> /var/log/drupal_digest.log 2>&1
```
Чтобы временно отключить мониторинг Drupal, достаточно закомментировать эту строку символом `#` в `crontab -e` либо выставить `ENABLE_DRUPAL_BONUS=false` в `.env`.

---

## 💼 Мониторинг вакансий PHP / Symfony / Drupal / Magento (DOU.ua & Arbeitnow) (`run_jobs.php`)

Независимый процесс, который ежедневно собирает свежие IT-вакансии с площадок **DOU.ua** и **Arbeitnow** (включая Remote, Hybrid, европейский рынок, e-commerce и военные IT-позиции сил обороны), фильтрует их через ИИ и публикует единый форматированный пост в Telegram-канал.

### Как это работает:
1. **Сбор вакансий**:
   - [DouFetcher.php](file:///home/drebroff/Projects/utwg_digest/src/Jobs/DouFetcher.php) обращается к RSS-лентам DOU.ua (`category=PHP`, `search=Symfony`, `search=Drupal`, `search=Magento`).
   - [ArbeitnowFetcher.php](file:///home/drebroff/Projects/utwg_digest/src/Jobs/ArbeitnowFetcher.php) обращается к REST API Arbeitnow для европейских вакансий.
   - Фильтрует вакансии, опубликованные за целевую дату (`00:00:00 – 23:59:59`).
2. **Первичный отсев и категоризация**:
   - Ключевые слова стека: `PHP`, `Symfony`, `Drupal`, `Magento 2` / `Adobe Commerce`, `Laravel / PHP Core`.
   - Поддержка военных и оборонных IT-вакансий (*ЗСУ, НГУ, бригады «Хартія», «Азов», DefenseTech*).
   - Формат работы: `Remote` (віддалено / EU / Worldwide), `Hybrid` (гібрид) или служба/база для военных позиций.
3. **Обработка языков и зарплат**:
   - **DOU.ua**: поддерживаются описания на украинском (как исключение) и на английском языках.
   - **Arbeitnow**: отбираются **только** англоязычные описания (немецкие/французские вакансии отсеиваются).
   - Извлекается зарплатная вилка (если указана работодателем) и прямая ссылка на отклик.
4. **Умный AI-контроль (Groq / Gemini / Grok)**:
   - Отсекает нерелевантные позиции (где PHP упомянут вскользь или роли без бэкенда) и неподходящие по языку.
   - Формирует аккуратную карточку для Telegram с вилкой зарплаты, стеком, сутью задач, источником и ссылкой для отклика.
5. **Публикация в канал**:
   - **Если релевантные вакансии есть** — публикует аккуратный дайджест в канал.
   - **Если за день ничего подходящего нет** — ничего не публикует (тихий пропуск).

### Настройка в `.env`:
```env
# Включение/отключение сбора вакансий (true / false)
ENABLE_JOBS_DIGEST=true
```

### Запуск и тестирование:
```bash
# Справка по опциям
php run_jobs.php --help

# Тестовый прогон за вчера без отправки в канал (сухой запуск)
php run_jobs.php --dry-run

# Проверка парсинга вакансий с DOU и Arbeitnow без обращения к ИИ
php run_jobs.php --skip-ai

# Запуск за конкретную дату
php run_jobs.php --date=2026-10-19 --dry-run
```

### Управление процессом в cron:
В `crontab -e` добавляется отдельной строкой (например, запуск каждое утро в 08:30):
```cron
30 8 * * * cd /opt/utwg_digest && /usr/bin/php run_jobs.php >> /var/log/jobs_digest.log 2>&1
```

**Как отключить при необходимости:**
1. **Способ 1 (быстрый)**: в файле `.env` указать `ENABLE_JOBS_DIGEST=false` (скрипт будет штатно завершаться без действий).
2. **Способ 2 (через cron)**: закомментировать строку в `crontab -e` символом `#`.


