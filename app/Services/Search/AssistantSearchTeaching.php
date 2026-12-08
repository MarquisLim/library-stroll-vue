<?php

namespace App\Services\Search;

final class AssistantSearchTeaching
{
    public static function entries(): array
    {
        $entries = [
            'lexical' => ['Лексический поиск', 'Lexical Search',
                'Находит совпадения с текстом каталога.', 'Matches text in the catalog.',
                'Штатная ветка использует SQL LIKE по заголовку и порядок по лайкам. Если включён поиск по метаданным, он учитывает веса полей, совпадения токенов и словоформ, редкость термов и покрытие запроса. При сбое метаданных используется поиск по заголовку.',
                'The standard branch uses SQL LIKE on titles and orders by likes. When enabled, metadata search weighs fields, token and inflection matches, term rarity, and query coverage. Metadata search can fall back to title lookup.'],
            'dense' => ['Семантический поиск', 'Dense Search',
                'Находит работы, близкие по смыслу к запросу.', 'Finds works close to the query in meaning.',
                'Модель строит вектор запроса. Qdrant ищет близкие векторы каталога с фильтрами. Совпадение по вектору становится кандидатом для проверки условий.',
                'An embedding model encodes the query. Qdrant finds nearby catalog vectors with filters. A vector hit becomes a candidate for checking the requirements.'],
            'cosine_similarity' => ['Косинусное сходство', 'Cosine similarity',
                'Измеряет близость направлений двух векторов.', 'Measures how closely two vectors point in the same direction.',
                'Косинус угла равен скалярному произведению векторов, делённому на произведение их норм. Qdrant использует косинусную метрику. Значение не является калиброванной вероятностью релевантности.',
                'The cosine of the angle is the dot product divided by the product of vector norms. Qdrant uses the cosine metric. The value is not a calibrated probability of relevance.'],
            'hybrid' => ['Гибридный поиск', 'Hybrid Search',
                'Использует текстовые и семантические совпадения.', 'Uses text and semantic matches.',
                'Списки Lexical и Dense объединяются через RRF. При недоступности Dense остаётся текстовая ветка.',
                'RRF combines the Lexical and Dense lists. The text branch remains available if Dense is unavailable.'],
            'rrf' => ['Слияние обратных рангов', 'Reciprocal Rank Fusion',
                'Повышает позиции работ, которые высоко оценили поисковые ветки.', 'Promotes works ranked highly by the search branches.',
                'Каждый список даёт вклад по позиции с единицы. Отсутствие работы в списке даёт нулевой вклад. При равенстве сохраняется порядок первого появления. Балл не является вероятностью.',
                'Each list contributes using a one-based position. A missing work contributes zero. Ties preserve first appearance. The score is not a probability.'],
            'attribute' => ['Поиск по признакам', 'Attribute Retrieval',
                'Поднимает работы, у которых подтверждены признаки из запроса.', 'Promotes works with verified attributes from the query.',
                'Ветка проверяет связи, признаки и другие обязательные условия по актуальным метаданным Vision V1. Прямое свидетельство в описании повышает ранг.',
                'The branch checks relations, attributes, and other required conditions against current Vision V1 metadata. Direct support in the summary improves rank.'],
            'reserve' => ['Резерв позиций', 'Reserve',
                'Отводит часть выдачи работам из поиска по признакам.', 'Reserves some positions for attribute matches.',
                'После первых шести позиций Hybrid вставляются до четырёх кандидатов Attributes вне исходного top-10. Дубликаты удаляются.',
                'Up to four attribute candidates outside the original Hybrid top ten are inserted after its first six positions. Duplicates are removed.'],
            'f2' => ['Полное описание F2', 'F2 full-summary evidence',
                'Проверяет условия по более полному описанию изображения.', 'Checks conditions using a fuller image description.',
                'Финальная квалификация использует канонический снимок vision-summary-v2. Краткий атрибутный поиск и отображаемые цитаты используют собственные ограничения.',
                'Final qualification uses the vision-summary-v2 canonical snapshot. Short attribute retrieval and displayed citations have their own bounds.'],
            'strict' => ['Строгий отбор', 'Strict',
                'Показывает только работы с подтверждёнными обязательными условиями.', 'Shows only works with confirmed required conditions.',
                'К выдаче допускаются результаты supported с действительной ссылкой на факт. Частичные и неподтверждённые совпадения исключаются.',
                'Output admits supported results with a valid fact reference. Partial and unverified matches are excluded.'],
            'ranked' => ['Отбор по рангу', 'Ranked',
                'Показывает допущенные работы в порядке поиска.', 'Shows eligible works in retrieval order.',
                'После Strict выдача ограничена запрошенным лимитом и максимумом в пять карточек. Модель не выбирает карточки.',
                'After Strict, output is capped by the requested limit and five cards. Card selection does not call a model.'],
            'deterministic' => ['Детерминированный ответ', 'Deterministic answer',
                'Сервер составляет короткий ответ на основе проверенных фактов.', 'The server builds a short answer from verified facts.',
                'Сервер выбирает утверждения из ограниченного набора и применяет локальные шаблоны. Дополнительного вызова модели для планирования нет.',
                'The server selects from a bounded set of claims and renders local templates. There is no additional planning model call.'],
            'adaptive' => ['Адаптивный ответ', 'Adaptive answer',
                'Планирует некоторые сравнения и подробные описания.', 'Plans some comparisons and detailed descriptions.',
                'При наличии допустимых утверждений планирует сравнение или описание с несколькими утверждениями. В остальных случаях действует детерминированный режим.',
                'With eligible claims, it plans comparisons or descriptions with multiple claims. Other answers use deterministic rendering.'],
            'planned' => ['Ответ с планированием', 'Planned answer',
                'Модель предлагает, какие проверенные утверждения включить и как их расположить.', 'A model proposes which verified claims to include and how to order them.',
                'Qwen3 выбирает идентификаторы допустимых утверждений и стиль. Сервер валидирует план и формирует текст. При сбое действует детерминированный режим. Режим экспериментальный.',
                'Qwen3 selects eligible claim IDs and a style. The server validates the plan and renders the text. On failure it uses deterministic rendering. The mode is experimental.'],
        ];

        $result = [];
        foreach ($entries as $id => [$ru, $en, $summaryRu, $summaryEn, $technicalRu, $technicalEn]) {
            $result[$id] = ['name' => ['ru' => $ru, 'en' => $en], 'summary' => ['ru' => $summaryRu, 'en' => $summaryEn],
                'technical' => ['ru' => $technicalRu, 'en' => $technicalEn]];
        }
        $result['cosine_similarity']['formula'] = 'cos(θ) = dot(q, d) / (norm(q) × norm(d))';
        $result['rrf']['formula'] = 'RRF(d) = sum(1 / (k + rank_i(d)))';
        $result['rrf']['k'] = (int) config('ai.search.rrf_k');

        return $result;
    }
}
