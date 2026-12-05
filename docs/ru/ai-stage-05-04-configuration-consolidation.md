# 5.4-2D-2A-R · Консолидация конфигурации ассистента

База `a9bd6ea3f9358fd33fbe3cba027bca3cb5d7c6c8`, ветка `docker`. `grounded-v1` фиксирует воспроизводимую конфигурацию серверного ассистента. Пользовательские `search_profile` и `answer_mode` по-прежнему выбираются для одного хода через контракт 5.4-2D-2A. [Контракт профилей](ai-stage-05-04-assistant-profiles.md).

## Состав примеров окружения

Подсчитаны активные строки вида `NAME=value`. Комментарии и закомментированные строки исключены.

| Файл | Всего до → после | `AI_*` до → после | `AI_ASSISTANT_*` до → после |
| --- | ---: | ---: | ---: |
| `.env.example` | 142 → 104 | 58 → 20 | 36 → 8 |
| `docker/.env.example` | 107 → 69 | 56 → 18 | 36 → 8 |
| `ai-service/.env.example` | 34 → 31 | 10 → 9 | 5 → 5 |

Шаблоны оставляют явный выбор preset пустым и сохраняют прежние основные значения для новых установок. Docker по-прежнему берёт окружение из `docker/.env`. При отдельном запуске Laravel и FastAPI читают собственные файлы. Адреса, ключи, очереди, таймауты и политики доступа остаются параметрами развёртывания. Лимиты истории остаются доступными с прежними значениями по умолчанию.

## Серверный preset и порядок разрешения

Единственный версионированный манифест находится в `ai-service/app/assistant-presets.json`. Оба Docker-образа включают этот файл, а пакет Python включает его как ресурс. При ручной поставке Laravel сохраняйте путь манифеста относительно корня проекта. Laravel считывает манифест при построении `config/ai.php` и передаёт итог в штатный config cache. FastAPI проверяет версию и берёт из этого же файла значения для собственных полей. Поисковые стадии, упаковка доказательств и права на карточки остаются ответственностью Laravel. FastAPI управляет доступом к модельным эндпоинтам и их исполнением.

| Уровень | Правило |
| --- | --- |
| 1. Базовые значения | Отсутствующий или пустой `AI_ASSISTANT_PRESET` сохраняет legacy. Прежние флаги и значения действуют напрямую |
| 2. Версионированный preset | `grounded-v1` закрепляет управляемые значения. Явное старое значение, совпадающее с preset, допустимо. Иное значение, в том числе пустое, останавливает запуск с именами конфликтующих ключей. Неизвестный ID останавливает запуск |
| 3. Эксплуатационные ограничения | `AI_SERVICE_ENABLED`, включение ассистента, RAG, истории и контекста ограничивают доступ. `AI_ASSISTANT_NATURAL_ENABLED` разрешает планировщик. `AI_ASSISTANT_ATTRIBUTE_RRF_PROFILE_ENABLED` разрешает экспериментальный выбор второго RRF. Для управляемых булевых параметров принимаются `true`/`false`, `(true)`/`(false)`, `1`/`0`, без учёта регистра |
| 4. Ход пользователя | Сервер принимает только доступные ID и применяет их к этому ходу. Запрос без двух полей использует серверный выбор. Продолжение темы, повторная проверка источников и сохранение истории работают по прежнему контракту |

Для `grounded-v1` при включённом AI по умолчанию доступны ассистент, RAG, история и контекст. При явном `AI_SERVICE_ENABLED=false` или `AI_ASSISTANT_ENABLED=false` закрываются новые ходы и модельные операции ассистента. История остаётся доступна владельцу, пока отдельно разрешено её чтение. Явное отключение RAG, истории или контекста закрывает Dialogue V2 и убирает пользовательские профили из доступного списка. Отдельное отключение контекста допускает прежний неконтекстный маршрут. Ключ сервиса остаётся обязательным для защищённых модельных эндпоинтов. `AI_ASSISTANT_NATURAL_ENABLED=false` оставляет детерминированное формирование текста и закрывает `planned` и `adaptive`.

`grounded-v1` запускает Dialogue V2, Query Understanding и Recovery. Результаты Hybrid дополняются через Attribute Reserve с коротким D1. Финальный отбор использует F2 `vision-summary-v2`, R3A, Strict и ranked. Текст формируется детерминированно. Метаданные Lexical, исследовательское ранжирование ассистента и полный summary в атрибутной ветке остаются вариантами legacy. Настройка `AI_RERANK_ENABLED` по-прежнему относится к обычному каталогу, а поиск ассистента с preset использует свой зафиксированный путь. Глубины Lexical и Dense и `k` читаются из общей конфигурации поиска. Значения, на которых проверен baseline, — 50, 50 и 60. Vision V2 и R4 сохраняются в изолированных исследованиях.

Реестр Inertia и новое поле `execution.server_preset` содержат только `id` и `version`. История и экспорт возвращают preset из записи исходного хода. В legacy поле в объяснении отсутствует.

## Переход существующей установки

Старый эквивалентный профиль задавался следующими строками. Эксплуатационные ключи и параметры ресурсов показаны отдельно.

```dotenv
AI_ASSISTANT_ENABLED=true
AI_ASSISTANT_RAG_ENABLED=true
AI_ASSISTANT_HISTORY_ENABLED=true
AI_ASSISTANT_CONTEXT_ENABLED=true
AI_ASSISTANT_DIALOGUE_V2_ENABLED=true
AI_ASSISTANT_QUERY_UNDERSTANDING_ENABLED=true
AI_ASSISTANT_QUERY_RECOVERY_ENABLED=true
AI_ASSISTANT_RAG_SELECTION_ENABLED=true
AI_ASSISTANT_RAG_SEMANTIC_QUALIFICATION_ENABLED=true
AI_ASSISTANT_RAG_PRESELECTION=ranked
AI_ASSISTANT_RAG_FULL_EVIDENCE=vision-summary-v2
AI_ASSISTANT_RAG_PARTIAL_POLICY=strict
AI_ASSISTANT_VISION_V1_MATCHING_ENABLED=true
AI_ASSISTANT_ATTRIBUTE_RETRIEVAL_ENABLED=true
AI_ASSISTANT_ATTRIBUTE_FUSION=reserve
AI_ASSISTANT_ATTRIBUTE_FULL_SUMMARY_ENABLED=false
AI_ASSISTANT_NATURAL_MODE=deterministic
```

Минимальный блок для подключённого сервиса выглядит так.

```dotenv
AI_SERVICE_ENABLED=true
AI_ASSISTANT_PRESET=grounded-v1
```

1. Сохраните копию прежних параметров в защищённом месте. Сверьте настройки с разделом `fixed` манифеста. Старые строки из `fixed` можно убрать. Это особенно важно для значений из прежних шаблонов вроде `AI_ASSISTANT_DIALOGUE_V2_ENABLED=false`, `AI_ASSISTANT_RAG_PRESELECTION=off` и `AI_ASSISTANT_NATURAL_MODE=off`.
2. Сохраните действующие ключи, URL, модели Ollama, коллекцию Qdrant, версии схемы и промпта, настройки очередей, таймаутов и лимитов. Сохраните нужные эксплуатационные ограничения. Если шаблон содержит `AI_ASSISTANT_ENABLED=false` или выключенные RAG, историю и контекст, для полного preset удалите эти строки либо явно задайте `true`.
3. В Compose задайте блок в `docker/.env` и примените его к Laravel и FastAPI. В раздельном запуске укажите блок в обоих файлах и согласуйте общие режимы и ключ. После изменения окружения пересоздайте те контейнеры, которым оно передаётся. При локальном запуске перезапустите процессы. Если Laravel использует кэш конфигурации, пересоберите его с новой средой через `php artisan config:cache`. Обычный рестарт с прежним кэшем сохранит старую конфигурацию.
4. Проверьте `php artisan ai:assistant-config` или `.\scripts\docker.ps1 artisan ai:assistant-config`. Команда выводит идентификатор preset, состояние выключателей и доступные ID. Конфликты выводятся при загрузке, до запуска команды. Профили Dense и планировщика объявляются по настройкам, а доступность конкретного вызова определяется при исполнении.
5. Для возврата восстановите прежние значения и удалите `AI_ASSISTANT_PRESET` или оставьте пустым, затем примените окружение и кэш тем же способом. Истории и индекс для такой миграции не требуется преобразование.

Для пользовательских экспериментов в рамках grounded задайте `AI_ASSISTANT_ATTRIBUTE_RRF_PROFILE_ENABLED=true` и/или согласованный в PHP и FastAPI `AI_ASSISTANT_NATURAL_ENABLED=true`. Режимы `attribute_rrf`, `planned` и `adaptive` выбираются явно для хода. Для Metadata Hybrid, ColBERT, полного атрибутного summary, F1/F2/F2+, Mixed/Strict/Grouped и ranked/composer используйте legacy в изолированном стенде с существующими протоколами. Скрипты `run-assistant-*` сбрасывают preset в одноразовых контейнерах; остальные настройки задаются протоколом конкретного исследования. Dense, Lexical, Hybrid и Reserve доступны по прежнему контракту. [Исследование слияния](ai-stage-05-04-retrieval-fusion.md) · [ColBERT](ai-stage-05-04-colbert-reranking.md) · [Docker-запуск](docker.md).

## Инвентаризация AI-параметров

**A** — инфраструктура и секреты. **B** — возможности и аварийные выключатели. **C** — модели, ресурсы, таймауты. **D** — параметры устойчивого preset. **E** — настройки хода. **F** — экспериментальные или исторические параметры. **G** — параметры без подтверждённого потребителя. В колонке «По умолчанию» сначала указаны базовые значения кода, затем значения preset при отличии. «Общий env» означает передачу через `docker/.env`. В колонках тестов и исследований указаны прямые проверки и существенные сценарии. Прочерк означает, что отдельной проверки не обнаружено.

| Имя | Класс | Назначение / потребитель | По умолчанию | Зависимости | Docker | Тесты | Исследования | Сохранение и место |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| `AI_API_PORT` | A | Внешний порт FastAPI / Compose | 8002 | Контейнерный 8001 | Loopback | Docker smoke | Локальные стенды | Да, Docker env |
| `AI_SERVICE_URL` | A | Laravel → FastAPI | loopback:8001 | AI API | `http://ai-api:8001` | AssistantSearch, HybridSearch | Sidecar для HTTP-прогонов | Да, env / Compose |
| `AI_SERVICE_API_KEY` | A | Ключ FastAPI и внутренней проверки видимости / Laravel, FastAPI | null / пустой | Согласованный ключ и доступная внутренняя сеть | Скрипт init, общий env | test_auth, AiArtworkVisibility | Изолированные sidecar | Да, секрет окружения |
| `AI_SERVICE_ENABLED` | B | AI-клиент, очередь и расписание / Laravel. Выключатель preset / оба сервиса | false | AI API и авторизация | Общий env, шаблон true | AssistantPreset, Settings, HybridSearch, jobs | Включён в прогонах | Да, env |
| `AI_SERVICE_TIMEOUT` | C | HTTP-бюджет фоновых вызовов / Laravel | 180 с | Бюджет анализа FastAPI, лимит worker | Compose 180 | AiServiceClient | Прогоны индексации | Да, env / Compose |
| `AI_SERVICE_CONNECT_TIMEOUT` | C | HTTP-соединение / Laravel | 10 с | Сеть | Общий env | AiServiceClient | Конфигурация стенда | Да, env |
| `AI_SERVICE_RETRY_TIMES` | C | Число попыток фонового HTTP / Laravel | 2 | Бюджет задания | Compose 2 | AiServiceClient | Прогоны индексации | Да, env / Compose |
| `AI_SERVICE_RETRY_SLEEP` | C | Пауза между попытками / Laravel | 500 мс | Retry | Общий env | AiServiceClient | Прогоны индексации | Да, env |
| `AI_SERVICE_HOST` | G | Поле Settings, текущая команда Uvicorn адрес из него не читает | 127.0.0.1 | Конкретный launcher | Uvicorn `--host 0.0.0.0` | test_settings | Probe задаёт адрес сам | Поле совместимости, адрес в команде запуска |
| `AI_SERVICE_PORT` | G | Поле Settings, текущая команда Uvicorn порт из него не читает | 8001 | Конкретный launcher | Uvicorn `--port 8001` | test_settings | Probe задаёт порт сам | Поле совместимости, порт в команде запуска |
| `AI_PROCESSING_QUEUE` | A | Имя фоновой очереди / Laravel и worker | ai | Redis, очередь воркера | Читает команда worker-ai | Тесты фоновых заданий | Прогоны индексации | Да, env |
| `AI_METADATA_SCHEMA_VERSION` | A | Версия данных анализа / оба сервиса | 1 | Общая схема, индекс и сохранённые факты | Общий env | test_settings, индексация | Проверка замороженных метаданных | Да, согласованный env |
| `AI_PROMPT_VERSION` | A | Версия промпта анализа / оба сервиса | 1 | Анализ, индекс и ревизии | Общий env | test_settings, индексация | Проверка ревизий | Да, согласованный env |
| `AI_AUTO_ANALYZE_ON_PUBLISH` | B | Автоанализ при публикации / Laravel | true | AI, публичность, разрешение индексации | Общий env | Тесты публикации | Аудит автоиндексации | Да, env |
| `AI_AUTO_REINDEX_ON_UPDATE` | B | Автоиндексация при обновлении / Laravel | true | AI, изменённый контент | Общий env | Тесты индексации | Vision recovery | Да, env |
| `AI_ASSISTANT_PRESET` | D | ID набора настроек / оба сервиса | пусто | Манифест v1 | Общий env | AssistantPreset, test_settings | Сравнение 2A-R | Да, env выбирает манифест |
| `AI_ASSISTANT_ENABLED` | B | Доступ к ассистенту и его модельным эндпоинтам / оба сервиса | false → true при включённом AI | Сессия Laravel, ключ FastAPI | Общий env | AssistantPage, AssistantPreset, test_settings | HTTP-стенды | Да, env |
| `AI_ASSISTANT_RAG_ENABLED` | B | Ходы и RAG-эндпоинты / оба сервиса | false → true | Ассистент, политика доступа | Общий env | AssistantTurn, test_assistant_composition | RAG quality, Recovery | Да, env |
| `AI_ASSISTANT_HISTORY_ENABLED` | B | Хранение и чтение истории / Laravel. Ограничение Dialogue/Planner / FastAPI с preset | false → true | Владелец, зашифрованное хранилище | Общий env | AssistantConversationHistory, AssistantPreset | Dialogue, Natural | Да, env |
| `AI_ASSISTANT_CONTEXT_ENABLED` | B | Контекст и эндпоинт разрешения ссылок / оба сервиса | false → true | RAG, история для Dialogue V2 | Общий env | AssistantTurn, test_assistant_followup | Dialogue | Да, env |
| `AI_ASSISTANT_NATURAL_ENABLED` | B | Право запросить план текста / оба сервиса | false | Ключ и активный контекстный preset либо legacy-контракт | Общий env | AssistantPreset, test_natural_answer | Natural HTTP sidecar | Да, env |
| `AI_ASSISTANT_ATTRIBUTE_RRF_PROFILE_ENABLED` | B | Разрешение пользовательского Attribute RRF / Laravel | false | Attributes и ranked qualification | Общий env | AssistantTurn, AssistantPreset | R2C, 2A replay | Да, отдельный opt-in env |
| `AI_ASSISTANT_DEBUG_ENABLED` | B | Подробная диагностика / Laravel | false | Local, пользователь и явный debug-запрос | Общий env | AssistantSearchDiagnostics | Исследовательские трассы | Да, env |
| `AI_ASSISTANT_LLM_TIMEOUT` | C | Бюджет HTTP к ассистенту / Laravel | 15 с | Модельные эндпоинты | Общий env | — | Парсеры и RAG | Да, env |
| `AI_ASSISTANT_HISTORY_MAX_CONVERSATIONS` | B | Диалогов на владельца / Laravel | 20 | Диалоги, зажим 1–200 | Общий env | AssistantConversationHistory | — | Да, расширенный env |
| `AI_ASSISTANT_HISTORY_MAX_TURNS` | B | Ходов на диалог / Laravel | 100 | Диалоги, зажим 1–1000 | Общий env | AssistantConversationHistory, AssistantPreset | — | Да, расширенный env |
| `AI_ASSISTANT_HISTORY_MAX_QUERY_CHARS` | B | Символов строки / Laravel | 500 | Запись хода, зажим 1–500 | Общий env | AssistantPage, AssistantTurn | — | Да, расширенный env |
| `AI_ASSISTANT_HISTORY_MAX_REFERENCE_BYTES` | B | Бюджет ссылок / Laravel | 2048 | Запись хода, зажим 2–8192 | Общий env | AssistantConversationHistory | — | Да, расширенный env |
| `AI_ASSISTANT_HISTORY_PAGE_SIZE` | B | Размер порции истории / Laravel | 20 | Пагинация, зажим 1–50 | Общий env | AssistantConversationHistory, AssistantTurn | — | Да, расширенный env |
| `AI_ASSISTANT_DIALOGUE_V2_ENABLED` | D | Оркестрация диалога / Laravel. Классификация намерения / FastAPI | false → true с доступным диалогом | AI, ассистент, RAG, контекст, история в preset | Общий env | AssistantTurn, test_settings | Dialogue, Natural | Да, манифест / legacy |
| `AI_ASSISTANT_QUERY_UNDERSTANDING_ENABLED` | D | Структура запроса / оба сервиса | false → true | Модель либо правила, RAG | Общий env | AssistantQueryUnderstanding, test_query_understanding | Query recovery, Attribute | Да, манифест / legacy |
| `AI_ASSISTANT_QUERY_RECOVERY_ENABLED` | D | Восстановление запроса / оба сервиса | false → true | Разбор и квалификация | Общий env | AssistantQueryRecovery, test_query_understanding | R2B | Да, манифест / legacy |
| `AI_ASSISTANT_RAG_SELECTION_ENABLED` | D | Отбор фактов из компактного окна / Laravel | false → true | RAG, семантическая квалификация | Общий env | AssistantAnswer, AssistantTurn | Preselection, Fusion | Да, манифест / legacy |
| `AI_ASSISTANT_RAG_SEMANTIC_QUALIFICATION_ENABLED` | D | Семантическая квалификация / Laravel. Доступ к разбору / FastAPI | false → true | Структура, RAG | Общий env | AssistantSemanticQualification, test_settings | Preselection, R3A | Да, манифест / legacy |
| `AI_ASSISTANT_RAG_PRESELECTION` | D | Режим отбора `off`/`ranked`/`composer` / Laravel | off → ranked | Qualification и compact selection | Общий env | AssistantTurn | Preselection, Fusion | Да, манифест / legacy |
| `AI_ASSISTANT_RAG_FULL_EVIDENCE` | D | Версия канонических доказательств / Laravel | off → vision-summary-v2 | Preselection, ревизии | Общий env | AssistantTurn | F1/F2/F2+, R3A | Да, манифест / legacy |
| `AI_ASSISTANT_RAG_PARTIAL_POLICY` | D | Допуск частичных совпадений / Laravel | mixed → strict | Preselection | Общий env | AssistantTurn | Mixed/Strict/Grouped | Да, манифест / legacy |
| `AI_ASSISTANT_VISION_V1_MATCHING_ENABLED` | D | Сопоставитель R3A / Laravel | false → true | F2 | Общий env | AssistantSemanticQualification, AssistantPreset | R3A | Да, манифест / legacy |
| `AI_ASSISTANT_ATTRIBUTE_RETRIEVAL_ENABLED` | D | Атрибутная ветка / Laravel | false → true | Preselection, действующий Vision V1 | Общий env | AssistantTurn | R2C, Fusion | Да, манифест / legacy |
| `AI_ASSISTANT_ATTRIBUTE_FUSION` | D | Reserve или второй RRF / Laravel | reserve | Attributes, ранги | Общий env | AssistantTurn | Fusion | Да, манифест / legacy |
| `AI_ASSISTANT_NATURAL_MODE` | D | Режим текста по умолчанию / Laravel | off → deterministic | Dialogue, проверенные утверждения | Общий env | AssistantTurn, AssistantPreset | Natural | Да, манифест / legacy |
| `AI_ASSISTANT_RAG_EVIDENCE_ENABLED` | F | Прежняя упаковка доказательств / Laravel | false | RAG, приоритет Selection | Общий env | AssistantAnswer | RAG quality | Да, legacy / фиксировано false |
| `AI_ASSISTANT_LLM_ENABLED` | F | Нормализация свободного запроса / оба сервиса | false | Ассистент и ключ | Общий env | AssistantSearch, test_assistant_normalization | RAG quality | Да, legacy / фиксировано false |
| `AI_ASSISTANT_INTENT_ROUTING_ENABLED` | F | Прежний роутинг намерений / Laravel. Допуск классификатора / FastAPI | false | RAG, Dialogue V2 может отдельно открыть классификатор | Общий env | AssistantIntentRouting, test_assistant_intent | Dialogue, Query understanding | Да, legacy / фиксировано false |
| `AI_ASSISTANT_ATTRIBUTE_FULL_SUMMARY_ENABLED` | F | Полный summary в Attributes / Laravel | false | Attributes, F2 | Общий env | AssistantTurn | F2+, Fusion | Да, legacy / фиксировано false |
| `AI_ASSISTANT_CONSTRAINT_RERANKING_ENABLED` | F | Отдельная перестановка кандидатов по признакам / Laravel | false | Набор кандидатов | Общий env | AssistantConstraintReranking | Constraint benchmark | Да, legacy / фиксировано false |
| `AI_ASSISTANT_CONSTRAINT_DEPTH` | F | Глубина прежнего ранжирования / Laravel | 20 | Constraint reranker | Общий env | — | assistant-constraint-smoke | Да, протокол / legacy |
| `AI_ASSISTANT_CONSTRAINT_STRENGTH` | F | Вес прежнего ранжирования / Laravel | 0,5 | Constraint reranker | Общий env | — | assistant-constraint-smoke | Да, протокол / legacy |
| `AI_ASSISTANT_LEXICAL_METADATA_ENABLED` | F | Lexical по метаданным / Laravel | false | Актуальные метаданные | Общий env | AssistantMetadataLexicalSearch | Metadata Hybrid | Да, legacy / фиксировано false |
| `AI_RERANK_ENABLED` | F | ColBERT по Dense для каталога и legacy / Laravel | false | ColBERT URL и валидная перестановка | Общий env | HybridSearch | ColBERT | Да, исследовательский env |
| `AI_COLBERT_URL` | F | Адрес прежнего сервиса ранжирования / Laravel | null | Rerank | Общий env | HybridSearch | ColBERT Dense | Да, исследовательский env |
| `AI_ASSISTANT_COLBERT_POST_RRF_ENABLED` | F | Перестановка после RRF / Laravel | false | Metadata Lexical, отдельный URL | Общий env | AssistantColbertReranking | ColBERT after RRF | Да, legacy / фиксировано false |
| `AI_ASSISTANT_COLBERT_URL` | F | Отдельный адрес rerank ассистента / Laravel | null | Post-RRF | Общий env | AssistantColbertReranking | ColBERT after RRF | Да, исследовательский env |
| `AI_ASSISTANT_COLBERT_DEPTH` | F | Глубина Post-RRF / Laravel | 20 | Допустимы 20, 30, 50 | Общий env | AssistantColbertReranking | ColBERT after RRF | Да, протокол / legacy |
| `AI_COLBERT_TIMEOUT` | C | Бюджет вызова rerank / Laravel | 0,5 с | Rerank | Общий env | HybridSearch, AssistantColbertReranking | ColBERT | Да, исследовательский env |
| `AI_COLBERT_SYNC_ENABLED` | B | Разрешение синхронизации документов / Laravel | false | Внутренний сервис и ключ | Research overlay true | ColbertDocumentClient, jobs | 4.7 ColBERT Sync | Да, overlay / env |
| `AI_COLBERT_AUTO_SYNC_ENABLED` | B | Автоматическая фоновая синхронизация / Laravel | false | Sync enabled | Research overlay, опционально | Колберт jobs, индексация | 4.7 ColBERT Sync | Да, overlay / env |
| `AI_COLBERT_SYNC_URL` | A | Адрес синхронизации / Laravel | null | Внутренняя сеть ColBERT | Overlay `http://colbert:8001` | ColbertDocumentClient | ColBERT Sync | Да, overlay / env |
| `AI_COLBERT_SYNC_API_KEY` | A | Ключ синхронизации / Laravel | null | Sync, альтернатива файлу | Общий env | ColbertDocumentClient | ColBERT Sync | Да, секрет окружения |
| `AI_COLBERT_SYNC_API_KEY_FILE` | A | Файл ключа / Laravel и research sidecar | null | Файл секрета | Overlay `/run/secrets/colbert_sync_key` | ColbertDocumentClient | colbert_http.py | Да, путь к секрету |
| `AI_COLBERT_SYNC_CONNECT_TIMEOUT` | C | Бюджет соединения Sync / Laravel | 0,25 с | Sync | Общий env | ColbertDocumentClient | ColBERT Sync | Да, расширенный env |
| `AI_COLBERT_SYNC_TIMEOUT` | C | Бюджет запроса Sync / Laravel | 2 с | Sync | Общий env | ColbertDocumentClient | ColBERT Sync | Да, расширенный env |
| `AI_SEARCH_LEXICAL_LIMIT` | C | Глубина Lexical / Laravel | 50 | Hybrid и ассистент | Общий env | — | Параметр протоколов Hybrid | Да, config/ai.php и расширенный env |
| `AI_SEARCH_SEMANTIC_LIMIT` | C | Глубина Dense / Laravel | 50 | FastAPI и Hybrid | Общий env | HybridSearch, AssistantTurn | Параметр протоколов Hybrid | Да, config/ai.php и расширенный env |
| `AI_SEARCH_RRF_K` | C | Константа RRF / Laravel | 60 | Hybrid и Attribute RRF | Общий env | ReciprocalRankFusion, AssistantTurn | Fusion, ColBERT | Да, config/ai.php и расширенный env |
| `AI_SEARCH_FINAL_LIMIT` | G | Ранее считывался в конфиг, чтение потребителем отсутствовало | 20 исторически | Размер страницы задаёт вызывающий код | — | — | Старое упоминание в справке | Чтение удалено |
| `AI_QUEUE` | G | Старое ошибочное имя очереди из справки | — | Актуальный ключ `AI_PROCESSING_QUEUE` | — | — | — | Не поддерживается |
| `search_profile` | E | Выбор метода поиска для хода / Laravel | серверный выбор | Реестр доступности | JSON API | AssistantTurn | 2A replay | Да, API |
| `answer_mode` | E | Выбор формирования текста для хода / Laravel | серверный выбор | Реестр доступности | JSON API | AssistantTurn | Natural | Да, API |

Проверка конфигурации также охватила параметры без префикса `AI_`. `OLLAMA_*` и `ARTWORK_ANALYSIS_TIMEOUT` остаются в примерах FastAPI/Docker. Compose задаёт `OLLAMA_THINK=false` и `OLLAMA_NUM_PREDICT=768`, а CPU/GPU overlays меняют размещение Ollama. `QDRANT_URL`, `QDRANT_API_KEY`, `QDRANT_COLLECTION` и `QDRANT_TIMEOUT` остаются у FastAPI. `LARAVEL_INTERNAL_URL` направляет проверку видимости в Laravel и в Compose задаётся внутренним адресом. Отдельный Python по-прежнему принимает `METADATA_SCHEMA_VERSION` и `PROMPT_VERSION` как прежние имена, общие `AI_*` имеют приоритет. `AI_VISIBILITY_INTERNAL` — серверный параметр FastCGI, формируемый Nginx для внутреннего маршрута. `AI_FACTS` — константа PHP. Эти два имени не являются настройками окружения развёртывания.

## Проверка

- Сравнение `assistant-profiles-replay.php <архив> --compare-preset` использует 20 development-запросов, сохранённые структуры и Dense-ранги, штатное исполнение Laravel и MySQL в read-only сессии. Порядок и состав карточек, серверные статусы, решения квалификации, опоры и детерминированные планы совпали во всех 20 случаях. Сохранено **21/21** прежних полных совпадений. У N16 и N18 прежний компонентный архив отмечал `no_confirmed_matches`. Оба серверных прогона дали одинаковый `insufficient_evidence`, как в 5.4-2D-2A.
- Обычный режим этого же replay выполнил Dense, Lexical и Hybrid на тех же 20 запросах. Reserve и Attribute RRF применили атрибутный список в 7 случаях, в остальных 13 остался базовый Hybrid. Все изменённые PowerShell-сценарии прошли синтаксическую проверку.
- Проверены пустой и отсутствующий preset, неизвестный ID, конфликты, явные выключатели, отсутствие вызова отключённого Python-планировщика, условия доступности и сохранение preset в истории и экспорте. Изолированный `config:cache` сохранил preset после изменения окружения процесса. `config:clear` восстановил чтение env. Конфликтующий `config:cache` завершился отказом.
- Полный Laravel-прогон — 765 тестов, 8 пропущены, ошибок нет. После добавления проверки независимого ранжирования каталога на собранном образе прошли ещё 23 профильных теста. Набор FastAPI — 251 тест прошёл, 2 пропущены.
- Базовый Compose, CPU, GPU и ColBERT overlays прошли проверку конфигурации без вывода переменных. Собраны отдельные образы Laravel и FastAPI. В PHP-образе проверена команда аудита, в Python-образе подтверждена загрузка манифеста из установленного пакета и повторён полный тестовый набор. Рекомендуемый preset использует тот же ключ и сетевые ограничения, что legacy. Состояние внешних сервисов определяется при исполнении. Финальный holdout и пользовательская приёмка остаются открытыми.

## Правило дальнейших изменений

Новый флаг окружения нужен для возможности, которую оператор должен включать или отключать независимо на уровне развёртывания. Обычные параметры алгоритма задаёт централизованная конфигурация. Пользовательские предпочтения передаются через разрешённые профили. Исследовательские варианты фиксируются в протоколах. Новый этап дорожной карты сам по себе не требует новой переменной окружения.
