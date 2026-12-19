<?php

namespace App\Services\Search;

final class AssistantGuideContent
{
    private const SECTIONS = [
        ['start', 'Начало работы', 'Getting started', 'ai-stage-05-00-assistant.md', [
            ['Что такое LibraryStroll AI?', 'What is LibraryStroll AI?', 'Ассистент ищет работы в каталоге, показывает источники и помогает продолжить поиск.', 'The assistant finds works in the catalog, shows sources, and helps you continue a search.'],
            ['Что умеет ассистент?', 'What can the assistant do?', 'Ищет по содержанию, визуальным условиям и названиям. В контекстном режиме уточняет поиск, описывает и сравнивает показанные работы.', 'It searches by content, visual conditions, and titles. In conversation it can refine queries, describe works, and compare them.'],
            ['Как составить запрос?', 'How do I write a query?', 'Укажите объект и важные условия. Например, «птица на жёлтом фоне» задаёт объект и цвет фона.', 'Name the subject and key conditions. For example, “a bird on a yellow background” specifies both subject and background.'],
            ['Какой режим выбрать?', 'Which mode should I choose?', 'Авто выбирает доступный рекомендуемый поиск. Для сравнения выдачи вручную выберите метод в настройках.', 'Auto selects the available recommended search. To compare rankings, choose a method in settings.'],
            ['Можно ли искать на русском и английском?', 'Can I search in Russian and English?', 'Да. Используйте естественные формулировки на обоих языках. Возможны различия в разборе и выдаче.', 'Yes. Use natural phrasing in either language. Parsing and results may vary.'],
            ['Как уточнять результаты?', 'How do I refine results?', 'После поиска нажмите «Уточнить поиск» и допишите условие, например «Только на зелёном фоне».', 'After searching, choose Refine search and add a condition, such as “Only on a green background.”'],
            ['Как описать или сравнить работы?', 'How do I describe or compare works?', 'Укажите номера карточек из последнего ответа. Например, «Сравни работы #1 и #2».', 'Use card numbers from the latest answer, for example “Compare images #1 and #2.”'],
            ['Как найти похожие изображения?', 'How do I find similar works?', 'Нажмите «Похожие по метаданным» на карточке при доступном расширенном разборе. Сходство рассчитывается по вектору поискового текста выбранной работы.', 'Choose Similar by metadata on a card when open understanding is available. Similarity uses the selected work’s search-text vector.'],
        ]],
        ['search', 'Методы поиска', 'Search methods', 'ai-stage-05-04-assistant-profiles.md', [
            ['Что такое лексический поиск?', 'What is lexical search?', '@lexical'],
            ['Что такое семантический поиск?', 'What is Dense search?', '@dense'],
            ['Чем отличаются Lexical и Dense?', 'How do Lexical and Dense differ?', 'Lexical сопоставляет запрос с текстом каталога. Dense ищет близкие векторные представления и может подобрать работу по перефразированному запросу.', 'Lexical search matches catalog text. Dense retrieves nearby embeddings and can find a work for a paraphrased query.'],
            ['Что такое гибридный поиск?', 'What is hybrid search?', '@hybrid'],
            ['Что такое интеллектуальный поиск?', 'What is Intelligent Search?', 'Профиль Intelligent добавляет поиск по подтверждённым признакам к гибридному списку и использует Reserve для объединения кандидатов.', 'Intelligent Search adds attribute retrieval to Hybrid and merges candidates using Reserve.'],
            ['Почему Intelligent использует Dense?', 'Why does Intelligent use Dense?', 'Dense добавляет кандидатов по смыслу запроса. Lexical и поиск по признакам привносят точные текстовые совпадения и свидетельства о нужных деталях.', 'Dense adds candidates based on meaning. Lexical and attribute retrieval add text matches and evidence for requested details.'],
            ['Что такое атрибутный поиск?', 'What is attribute retrieval?', '@attribute'],
            ['Зачем нужны дополнительные ветки?', 'Why use multiple branches?', 'Ветки покрывают разные сигналы. Их объединение помогает проверить кандидатов, которых одна ветка могла пропустить.', 'Branches capture different signals. Combining them can surface candidates a single branch missed.'],
            ['Чем ранжирование отличается от квалификации?', 'How do ranking and qualification differ?', 'Ранжирование упорядочивает кандидатов. Квалификация определяет, для каких условий найдено доказательство.', 'Ranking orders candidates. Qualification determines which conditions are supported by evidence.'],
            ['Что означает Auto?', 'What does Auto mean?', 'Интерфейс выбирает рекомендованный метод из серверного реестра, быстрый ответ по умолчанию и расширенный разбор при его доступности.', 'The interface uses the recommended method from the server registry, defaults to a fast answer, and enables open understanding when available.'],
        ]],
        ['ai', 'Искусственный интеллект', 'Artificial intelligence', 'ai-indexing-setup.md', [
            ['Что такое LLM?', 'What is an LLM?', 'Большая языковая модель обрабатывает текст. В проекте она используется в некоторых сценариях разбора запроса и планирования ответа.', 'A large language model processes text. The project uses it on some paths for query understanding and answer planning.'],
            ['Что такое мультимодальная модель?', 'What is a multimodal model?', 'Модель принимает несколько типов данных. Vision получает изображение и возвращает текстовые сведения о нём.', 'A multimodal model receives more than one type of data. Vision receives an image and returns textual observations.'],
            ['Какие модели используются?', 'Which models does LibraryStroll use?', 'В стандартной конфигурации используются Qwen3 8B, Qwen3-VL 4B Instruct и Qwen3 Embedding 0.6B. Фактические модели задаются на стенде.', 'The standard configuration uses Qwen3 8B, Qwen3-VL 4B Instruct, and Qwen3 Embedding 0.6B. Models are configured per deployment.'],
            ['За что отвечает каждая модель?', 'What does each model do?', 'Qwen3 разбирает текст и может планировать ответ. Qwen3-VL описывает изображение. Qwen3 Embedding кодирует запросы и поисковые тексты в векторы.', 'Qwen3 handles text and can plan answers. Qwen3-VL describes images. Qwen3 Embedding encodes queries and search texts as vectors.'],
            ['Что такое embedding?', 'What is an embedding?', 'Числовое представление входных данных. Близость векторов позволяет найти по запросу похожие по смыслу поисковые тексты.', 'An embedding is a numeric representation of input. Vector proximity helps retrieve search texts with similar meaning.'],
            ['Почему в векторе 1024 измерения?', 'Why does the vector have 1,024 dimensions?', 'Это размер выходного вектора стандартной embedding-модели на исследовательском стенде. Векторы запросов и индексируемых текстов должны соответствовать размеру коллекции Qdrant.', 'That is the standard embedding model’s output size on the research deployment. Query and indexed vectors must match the Qdrant collection’s dimension.'],
            ['Как анализируется изображение?', 'How is an image analyzed?', 'Индексатор отправляет допустимое изображение в Vision. Проверенный ответ модели сохраняется как метаданные работы, если ревизия всё ещё актуальна.', 'The indexer sends an eligible image to Vision. The validated response is stored as artwork metadata if the revision is still current.'],
            ['Что такое структурированные метаданные?', 'What is structured metadata?', 'Это сведения, разнесённые по полям. Например, краткое описание, объекты, стили и теги. Структура помогает поиску и проверке условий.', 'These are separate fields such as a summary, objects, styles, and tags. Their structure helps retrieval and qualification.'],
            ['Что такое Qdrant?', 'What is Qdrant?', 'Хранилище поисковых векторов. Оно возвращает ближайшие векторы по мере сходства и применяет фильтры.', 'A vector store. It retrieves nearby vectors using a similarity measure and applies filters.'],
            ['Что такое Ollama?', 'What is Ollama?', 'Сервис запуска настроенных моделей. FastAPI обращается к нему для анализа изображения, работы с текстом и расчёта векторов.', 'A runtime for configured models. FastAPI uses it for image analysis, text processing, and embedding computation.'],
            ['Что такое RAG?', 'What is RAG?', 'Ассистент сначала находит доступные источники, затем использует их факты для ответа. Ссылки позволяют открыть работу и проверить контекст.', 'The assistant retrieves accessible sources and uses their facts to answer. Source links let you open a work and check the context.'],
            ['Как сохраняется контекст диалога?', 'How is conversation context saved?', 'История хранит ходы, тему поиска и ссылки на прежние карточки. При обращении к работе Laravel повторно проверяет доступ и ревизию.', 'History keeps turns, the search topic, and references to earlier cards. Laravel checks access and revisions again when using them.'],
            ['Видит ли модель оригинал в каждом запросе?', 'Does the model see the original on every search?', 'Обычный поиск использует сохранённые поисковые векторы и метаданные. Графический вход Vision используется при индексации.', 'Ordinary search uses stored vectors and metadata. Vision receives image input during indexing.'],
        ]],
        ['math', 'Математические методы', 'Mathematical methods', 'ai-stage-05-04-retrieval-fusion.md', [
            ['Что такое косинусное сходство?', 'What is cosine similarity?', '@cosine_similarity'],
            ['Как рассчитывается Dense Score?', 'How is Dense Score calculated?', 'В Qdrant используется косинусное сходство между вектором запроса и вектором поискового текста работы.', 'Qdrant uses cosine similarity between the query vector and the work’s search-text vector.'],
            ['Что означает Dense Rank?', 'What does Dense Rank mean?', 'Это позиция работы в списке семантической ветки для текущего запроса. Ранг 1 соответствует первому кандидату списка.', 'It is the work’s position in the Dense list for this query. Rank 1 is the first candidate.'],
            ['Что означает Lexical Rank?', 'What does Lexical Rank mean?', 'Это позиция работы в списке текстовой ветки. Она зависит от активной стратегии лексического поиска.', 'It is the work’s position in the text branch. It depends on the active lexical search strategy.'],
            ['Как работает RRF?', 'How does RRF work?', '@rrf'],
            ['Зачем в RRF используется k = 60?', 'Why is k = 60 used in RRF?', 'k уменьшает преимущество самых первых позиций. 60 — значение по умолчанию на стенде, а оптимальность конкретного значения зависит от коллекции и измерений.', 'k dampens the advantage of the very top positions. 60 is the default on the research deployment. Its suitability depends on the corpus and measurements.'],
            ['Как работает Reserve?', 'How does Reserve work?', '@reserve'],
            ['Что такое F2?', 'What is F2?', '@f2'],
            ['Что такое Strict?', 'What is Strict?', '@strict'],
            ['Что такое семантическая квалификация?', 'What is semantic qualification?', 'Она проверяет обязательные условия по доказательствам. Для каждого условия фиксируется подтверждение, противоречие или недостаток сведений.', 'It checks required conditions against evidence. Each condition can be supported, contradicted, or unresolved.'],
        ]],
        ['research', 'Наука и эксперименты', 'Research and evaluation', 'ai-stage-05-04-independent-assistant-evaluation.md', [
            ['Какова цель магистерской диссертации?', 'What is the thesis objective?', 'Исследовать способы интеллектуального поиска и структурирования медиаконтента и оценить эффект каждого компонента на сопоставимых запросах.', 'The goal is to study intelligent search and media organization and measure each component’s effect on comparable queries.'],
            ['В чём потенциальная научная новизна?', 'What is the potential research contribution?', 'Проверяемая гипотеза касается сочетания разнородных веток поиска с проверкой условий по доступным доказательствам. Вывод зависит от независимой оценки.', 'The hypothesis concerns combining heterogeneous retrieval branches with evidence-based verification. The conclusion depends on independent evaluation.'],
            ['Почему недостаточно векторной близости?', 'Why can vector similarity be insufficient?', 'Близкий вектор может совпасть по общей теме и при этом пропустить конкретный цвет, количество или пространственную связь.', 'A nearby vector can match the overall theme while missing a specific color, count, or spatial relation.'],
            ['Зачем объединяются методы поиска?', 'Why combine search methods?', 'Объединение позволяет учитывать точное совпадение, близость смысла и визуальные признаки. Эффект измеряется по сопоставимым запросам.', 'Fusion can account for exact matches, meaning, and visual features. Its effect is measured on comparable queries.'],
            ['Как оценивают качество поиска?', 'How is search quality evaluated?', 'По зафиксированным запросам, человеческой оценке кандидатов, метрикам ранжирования, анализу ошибок и задержке.', 'Evaluation uses fixed queries, human judgments, ranking metrics, error analysis, and latency.'],
            ['Что такое Precision@k?', 'What is Precision@k?', 'Доля релевантных результатов среди первых k позиций. В принятом протоколе пустые позиции считаются пропусками.', 'The share of relevant results in the first k positions. The project protocol counts empty positions as misses.'],
            ['Что такое Recall@k?', 'What is Recall@k?', 'Доля найденных в первых k позициях релевантных работ среди известных релевантных работ. Оценка ограничена полностью размеченным пулом.', 'The share of known relevant works found in the first k positions. The estimate is limited to a fully judged pool.'],
            ['Что такое Hit@k?', 'What is Hit@k?', 'Проверяет, есть ли хотя бы одно релевантное совпадение в первых k позициях. По набору запросов берут среднее.', 'Checks whether the first k positions contain a relevant match. The reported score averages the result across queries.'],
            ['Что такое MRR?', 'What is MRR?', 'Среднее обратных рангов первого релевантного результата. При известном отсутствии попадания вклад запроса равен нулю.', 'Mean reciprocal rank is the average of reciprocal first relevant ranks. A known miss contributes zero.'],
            ['Что такое nDCG?', 'What is nDCG?', 'Оценка порядка выдачи с учётом степени релевантности и позиции. DCG делится на значение идеального порядка при том же k.', 'A ranking metric accounting for graded relevance and position. DCG is divided by the ideal DCG at the same cutoff.'],
            ['Что означают p50 и p95?', 'What do p50 and p95 mean?', 'p50 описывает середину распределения времени, p95 — значение, до которого укладывается примерно 95% измерений. Смотрите также число запросов и условия замера.', 'p50 describes the middle of the latency distribution, while about 95% of observations are at or below p95. Check sample sizes and measurement conditions too.'],
            ['Что такое человеческая разметка?', 'What are human judgments?', 'Оценщики сверяют запрос с изображением по общей инструкции. Метки различают полное, частичное и нерелевантное совпадение, а также неопределённость.', 'Judges compare the query with the image under common instructions. Labels distinguish full, partial, irrelevant, and uncertain matches.'],
            ['Зачем нужен независимый эксперимент?', 'Why run an independent experiment?', 'Он измеряет поведение на запросах и оценках, которые не использовались при выборе проверяемой конфигурации.', 'It evaluates behavior on queries and judgments that were not used to select the tested configuration.'],
            ['Что такое holdout?', 'What is a holdout?', 'Это отложенный набор для итоговой проверки заранее зафиксированной системы. Он хранится отдельно от запросов для разработки.', 'A holdout is a reserved dataset for final evaluation of a frozen system. It is separate from development queries.'],
            ['Чем development-результаты отличаются от независимой оценки?', 'How does development evaluation differ from independent evaluation?', 'Development-набор помогает выбирать и исправлять реализацию. Независимый набор оценивает результат после её фиксации.', 'A development set supports implementation and tuning. An independent set measures the resulting system after it is frozen.'],
            ['Как оценивать интеллектуальное структурирование?', 'How can intelligent media organization be evaluated?', 'Для будущего этапа оценивают тематическую точность, разнообразие, полноту, подтверждаемость выбора и объём ручных исправлений в черновике.', 'Future evaluation can measure thematic relevance, diversity, coverage, evidence for choices, and manual edits needed in a draft.'],
        ]],
        ['architecture', 'Архитектура системы', 'System architecture', 'ai-stage-05-04-configuration-consolidation.md', [
            ['Как запрос проходит через систему?', 'How does a query flow through the system?', 'Ассистент разбирает запрос, ищет кандидатов, объединяет и ранжирует списки, проверяет условия и формирует ответ со ссылками.', 'The assistant parses the query, retrieves candidates, combines and ranks lists, checks conditions, and returns an answer with sources.'],
            ['Как взаимодействуют Vue, Laravel и FastAPI?', 'How do Vue, Laravel, and FastAPI interact?', 'Vue отправляет запрос и выбранные параметры. Laravel ведёт диалог, применяет права и объединяет результаты. FastAPI вызывает модели и векторный поиск.', 'Vue sends queries and settings. Laravel manages dialogue, access, and result fusion. FastAPI connects models and vector search.'],
            ['За что отвечает MySQL?', 'What is MySQL responsible for?', 'Хранит каталог, пользователей, отношения, метаданные и историю диалогов. Laravel использует эти записи при проверке доступности источников.', 'MySQL stores the catalog, users, relationships, metadata, and conversation history. Laravel uses those records to verify source access.'],
            ['За что отвечает Redis?', 'What is Redis responsible for?', 'В Docker Redis обслуживает фоновые очереди и используется для инфраструктурных операций, включая блокировки заданий и кэш по конфигурации.', 'In Docker, Redis supports background queues and infrastructure such as job locks and caching according to configuration.'],
            ['За что отвечает Qdrant?', 'What is Qdrant responsible for?', 'Qdrant хранит и ищет поисковые векторы. Доступность самих работ проверяется через Laravel.', 'Qdrant stores and retrieves search vectors. Laravel checks whether the works themselves are accessible.'],
            ['Как работает индексация?', 'How does indexing work?', 'Задание строит метаданные и embedding, затем обновляет точку работы в Qdrant с учётом актуальности ревизии.', 'A job builds metadata and an embedding, then updates the work’s Qdrant point subject to revision checks.'],
            ['Как формируется поисковый текст?', 'How is search text assembled?', 'Индексатор объединяет название, описание, краткое резюме Vision, теги, объекты и другие доступные поля. Именно этот текст кодирует embedding-модель.', 'The indexer combines the title, description, Vision summary, tags, objects, and other available fields. The embedding model encodes that text.'],
            ['Как обрабатываются новые изображения?', 'How are new images processed?', 'Когда изображение доступно и разрешено для индексации, фоновое задание анализирует его и публикует поисковый вектор. Обработка требует времени.', 'When an image is accessible and eligible for indexing, a background job analyzes it and publishes its search vector. Processing takes time.'],
            ['Почему используются локальные модели?', 'Why use locally hosted models?', 'Стенд позволяет контролировать версии моделей, задержку и условия эксперимента. Производительность зависит от оборудования.', 'The deployment gives control over model versions, latency, and experiment conditions. Performance depends on hardware.'],
            ['Как проверяются права доступа?', 'How is access checked?', 'Laravel повторно проверяет доступность работы перед показом, восстановлением истории и экспортом. Расширенная диагностика требует отдельного разрешения.', 'Laravel rechecks work access before display, history restoration, and export. Research diagnostics require permission.'],
        ]],
        ['limits', 'Достоверность и ограничения', 'Evidence and limits', 'ai-stage-05-04-semantic-qualification.md', [
            ['Почему ассистент может ошибаться?', 'Why can the assistant be wrong?', 'Ошибки возможны при разборе запроса, выборе кандидатов и анализе изображения. Проверка зависит от качества сохранённых сведений.', 'Parsing, retrieval, and image analysis can all make mistakes. Verification depends on the quality of stored evidence.'],
            ['Почему не найдена существующая работа?', 'Why might an existing work be missed?', 'Работа может отсутствовать в индексе, не попасть в проверяемый список или не иметь доступного доказательства запрошенного признака.', 'A work may be absent from the index or the checked candidate list, or lack evidence for the requested feature.'],
            ['Что означает подтверждённое совпадение?', 'What is a confirmed match?', 'Система нашла допустимое доказательство обязательных условий. Сама оценка опирается на доступные источники и может быть предметом человеческой проверки.', 'The system found eligible evidence for required conditions. This assessment can still be checked against the sources by a person.'],
            ['Что означает возможное совпадение?', 'What is a possible match?', 'Часть обязательных условий подтверждена, а для остальных сведений недостаточно. Подробности отображаются, когда сервер их вернул.', 'Some required conditions are supported and others lack evidence. Details are shown when provided by the server.'],
            ['Что означает поиск без проверки условий?', 'What are unverified search results?', 'Работы собраны поиском или по близости метаданных. Запрошенные условия в этом ходе остались без проверки.', 'Retrieval or metadata similarity produced these candidates. The requested conditions were not verified in this turn.'],
            ['Почему сходство не гарантирует релевантность?', 'Why does similarity not guarantee relevance?', 'Близость векторов отражает общие признаки поискового текста. Она сама по себе не устанавливает наличие каждого нужного признака.', 'Vector proximity reflects shared features of search text. It cannot establish that every requested feature is present.'],
            ['Почему фотография и фотореализм различаются?', 'Why do photography and photorealism differ?', 'Фотография описывает способ получения изображения. Фотореализм описывает визуальный стиль, который возможен и у рисунка.', 'Photography describes how an image was made. Photorealism describes a visual style that a drawing can also use.'],
            ['Почему молчание метаданных не подтверждает отсутствие?', 'Why does missing metadata not establish absence?', 'Автор описания или модель могли пропустить объект. Для подтверждения отрицательного условия нужны надёжные сведения.', 'An author or model may have omitted an object. Reliable evidence is needed to support a negative condition.'],
            ['Что происходит при недоступности Ollama?', 'What happens when Ollama is unavailable?', 'Оставшиеся ветки могут дать выдачу, если конфигурация и запрос это допускают. Ответ показывает доступные результаты или причину сбоя.', 'Remaining branches may return results when the request and configuration allow it. The answer explains what ran or why it failed.'],
            ['Может ли AI изменить публикации самостоятельно?', 'Can AI change publications by itself?', 'Действия ассистента работают с поиском, объяснениями и черновиком темы коллекции. Изменение публикаций остаётся отдельным действием пользователя.', 'Assistant actions cover search, explanations, and drafting a collection topic. Editing publications is a separate user action.'],
            ['Почему собрано меньше работ, чем я просил?', 'Why are there fewer works than requested?', 'Если подходят только три из десяти озёр, проверьте неизвестные условия. Можно запросить анализ изображения или самостоятельно изменить критерий перед повтором.', 'If only three of ten lakes qualify, review the unknown conditions. Request image analysis or edit a condition yourself before retrying.'],
            ['Как проверить условие «без людей»?', 'How do I check “without people”?', '«На переднем плане людей нет» ничего не говорит о дальнем берегу. Для всего кадра условие остаётся неизвестным. Упоминание туриста на берегу ему противоречит.', '“No people in the foreground” says nothing about the far shore. Absence across the image remains unknown. A hiker on the shore contradicts it.'],
            ['Можно ли доверять непроверенной выдаче?', 'Can I rely on unverified results?', 'Похожая птица может быть на другом фоне. Откройте «Почему подходит?» и проверьте, есть ли сведения именно о фоне. Если проверка прервалась, повторите её.', 'A similar bird may have a different background. Open the explanation and look for evidence about the background itself. Retry an interrupted check.'],
        ]],
    ];

    public static function sections(array $terms): array
    {
        $formulas = [
            'Precision@k' => 'Precision@k = relevant in top k / k',
            'Recall@k' => 'Recall@k = relevant in top k / known relevant in the pool',
            'Hit@k' => 'Hit@k = 1 if there is a relevant work in the top k, otherwise 0',
            'MRR' => 'MRR = mean(1 / first relevant rank), with 0 for a known miss',
            'nDCG' => 'nDCG@k = DCG@k / IDCG@k, DCG@k = Σ gainᵢ / log₂(i + 1)',
        ];
        $demos = ['Precision@k' => 'precision', 'Recall@k' => 'recall', 'MRR' => 'mrr', 'nDCG' => 'ndcg',
            'Как работает Reserve?' => 'reserve', 'Что такое семантическая квалификация?' => 'qualification'];

        return array_map(function ($definition) use ($terms, $formulas, $demos) {
            [$id, $ru, $en, $document, $questions] = $definition;
            $items = [];
            foreach ($questions as $index => $question) {
                [$questionRu, $questionEn, $summaryRu] = $question;
                $topic = str_starts_with($summaryRu, '@') ? substr($summaryRu, 1) : '';
                $term = $terms[$topic] ?? [];
                $metric = collect(array_keys($formulas))->first(fn ($name) => str_contains($questionRu, $name));
                $demo = $demos[$metric ?? $questionRu] ?? (in_array($topic, ['cosine_similarity', 'rrf'], true) ? $topic : null);
                $items[] = [
                    'id' => $id.'-'.($index + 1),
                    'question' => ['ru' => $questionRu, 'en' => $questionEn],
                    'answer' => $term['summary'] ?? ['ru' => $summaryRu, 'en' => $question[3] ?? ''],
                    'technical' => $term['technical'] ?? null,
                    'notes' => self::notes($topic, $metric),
                    'formula' => $term['formula'] ?? ($metric === null ? null : $formulas[$metric]),
                    'demo' => $demo,
                ];
            }

            return [
                'id' => $id, 'name' => compact('ru', 'en'), 'questions' => $items,
                'document' => 'https://github.com/MarquisLim/library-stroll-vue/blob/docker/docs/ru/'.$document,
            ];
        }, self::SECTIONS);
    }

    private static function notes(string $topic, ?string $metric): array
    {
        $notes = match ($topic ?: $metric) {
            'lexical' => ['Название «Architectural game» подходит для поиска точной фразы.', 'The title “Architectural game” suits an exact-phrase query.', 'В поиске по названию перефразирование может потерять совпадение.', 'Title search may miss a paraphrase.'],
            'dense' => ['«Птица возле пруда» может найти описание «bird by water».', '“Bird near a pond” can match “bird by water”.', 'Высокая близость сама по себе не подтверждает цвет, количество и формат.', 'High proximity alone cannot establish color, count, and medium.'],
            'hybrid' => ['Текст находит название, Dense находит похожий сюжет.', 'Lexical can retrieve a title while Dense retrieves a similar scene.', 'Финальный допуск зависит от доказательств.', 'Final eligibility depends on the evidence.'],
            'cosine_similarity' => ['Для единичных векторов под углом 90° косинус равен 0.', 'At 90 degrees, two unit vectors have zero cosine similarity.'],
            'rrf' => ['Ранги 1 и 3 дают вклад 1/(k+1) + 1/(k+3).', 'Ranks 1 and 3 contribute 1/(k+1) + 1/(k+3).'],
            'reserve' => ['Первый новый атрибутный кандидат может занять седьмое место.', 'The first new attribute candidate can take seventh place.', 'Свободные места заполняются из Hybrid.', 'Remaining positions are filled from Hybrid.'],
            'f2' => ['Полное описание может содержать цвет фона за пределами короткой выдержки.', 'The full summary can name a background color beyond the short excerpt.'],
            'strict' => ['Птица подтверждена, фон неизвестен. Строгая проверка для запроса о фоне исключит карточку.', 'The bird is supported and the background is unknown. Strict excludes the card for a background query.'],
            'nDCG' => ['Полное, частичное и нерелевантное совпадения имеют веса 3, 1 и 0.', 'Full, partial, and irrelevant matches receive gains of 3, 1, and 0.'],
            default => [],
        };

        return $notes === [] ? [] : [
            'example' => ['ru' => $notes[0], 'en' => $notes[1]],
            ...(isset($notes[2]) ? ['limit' => ['ru' => $notes[2], 'en' => $notes[3]]] : []),
        ];
    }
}
