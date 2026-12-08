<?php

namespace App\Services\Search;

final class AssistantProfiles
{
    public const VERSION = '1';

    private const SEARCH = [
        'intelligent' => ['Интеллектуальный', 'Intelligent', 'Hybrid + Attribute Reserve', false, true,
            'Добавляет к гибридной выдаче работы с подтверждёнными признаками.', 'Adds works with verified attributes to hybrid search.'],
        'hybrid' => ['Гибридный', 'Hybrid', 'Lexical + Dense RRF', false, false,
            'Объединяет текстовый и семантический поиск.', 'Combines text and semantic search.'],
        'dense' => ['Семантический', 'Dense', 'Dense vector retrieval', false, false,
            'Ищет изображения по близости векторов.', 'Finds images by vector similarity.'],
        'lexical' => ['Текстовый', 'Lexical', 'Catalog lexical retrieval', false, false,
            'Ищет совпадения в тексте каталога.', 'Finds text matches in the catalog.'],
        'attribute_rrf' => ['Гибридный с атрибутами', 'Hybrid with attributes', 'Hybrid + Attribute RRF', true, false,
            'Объединяет гибридный и атрибутный списки по рангам.', 'Fuses hybrid and attribute lists by rank.'],
    ];

    private const ANSWER = [
        'deterministic' => ['Детерминированный', 'Deterministic', 'Grounded server templates', false, true,
            'Сервер формирует краткий ответ из проверенных утверждений.', 'The server renders a short answer from verified claims.'],
        'adaptive' => ['Адаптивный', 'Adaptive', 'Conditional grounded planning', true, false,
            'Планирует отдельные сложные ответы при наличии проверенных утверждений.', 'Plans selected complex answers when verified claims are available.'],
        'planned' => ['С планированием', 'Planned', 'Qwen3 grounded planning', true, false,
            'Планирует ответ на основе допустимых утверждений.', 'Plans the answer using eligible claims.'],
    ];

    public function catalog(): array
    {
        $capabilities = $this->capabilities();
        $teaching = AssistantSearchTeaching::entries();

        return [
            'schema_version' => 1,
            'server_preset' => config('ai.assistant_preset'),
            'open_semantics' => $this->openSemanticsAvailable(),
            'auto' => $this->openSemanticsAvailable() ? ['semantic_policy' => 'auto-v1', 'version' => '1'] : null,
            'search_profiles' => $this->entries('search', self::SEARCH, $capabilities),
            'answer_modes' => $this->entries('answer', self::ANSWER, $capabilities),
            'teaching' => $teaching,
            'guide' => AssistantGuideContent::sections($teaching),
        ];
    }

    public function openSemanticsAvailable(): bool
    {
        $preset = config('ai.assistant_preset');

        return ($preset['id'] ?? null) === 'grounded-v1' && version_compare($preset['version'], '1.2', '>=')
            && config('ai.assistant_context_enabled')
            && $this->available(['contextual_turns', 'ranked_qualification', 'grounded_answers', 'dense_retrieval'], $this->capabilities());
    }

    public function availableIds(string $type): array
    {
        $capabilities = $this->capabilities();
        $definitions = $type === 'search' ? self::SEARCH : self::ANSWER;

        return array_values(array_filter(array_keys($definitions),
            fn ($id) => $this->available($this->requirements($type, $id), $capabilities)));
    }

    private function entries(string $type, array $definitions, array $capabilities): array
    {
        $entries = [];
        foreach ($definitions as $id => [$ru, $en, $technical, $experimental, $recommended, $descriptionRu, $descriptionEn]) {
            $requires = $this->requirements($type, $id);
            $entries[] = ['id' => $id, 'version' => self::VERSION, 'name' => ['ru' => $ru, 'en' => $en],
                'description' => ['ru' => $descriptionRu, 'en' => $descriptionEn], 'technical_name' => $technical,
                'experimental' => $experimental, 'recommended' => $recommended, 'requires' => $requires,
                'available' => $this->available($requires, $capabilities)];
        }

        return $entries;
    }

    private function requirements(string $type, string $id): array
    {
        if ($type === 'answer') {
            return $id === 'deterministic' ? ['contextual_turns', 'grounded_answers']
                : ['contextual_turns', 'grounded_answers', 'answer_planner'];
        }

        return ['contextual_turns', 'ranked_qualification',
            ...($id === 'lexical' ? [] : ['dense_retrieval']),
            ...(in_array($id, ['intelligent', 'attribute_rrf'], true) ? ['attribute_retrieval'] : []),
            ...($id === 'attribute_rrf' ? ['attribute_rrf_experiment'] : [])];
    }

    private function available(array $requires, array $capabilities): bool
    {
        return array_diff($requires, array_keys(array_filter($capabilities))) === [];
    }

    private function capabilities(): array
    {
        $key = config('ai.api_key');
        $service = config('ai.enabled') && is_string($key) && trim($key) !== '';

        return [
            'contextual_turns' => config('ai.assistant_enabled') && config('ai.assistant_history_enabled')
                && config('ai.assistant_rag_enabled') && config('ai.assistant_dialogue_v2_enabled'),
            'ranked_qualification' => config('ai.assistant_rag_selection_enabled')
                && config('ai.assistant_rag_semantic_qualification_enabled') && config('ai.assistant_query_recovery_enabled')
                && config('ai.assistant_rag_preselection') === AssistantSemanticQualification::PRESELECT_RANKED
                && config('ai.assistant_rag_full_evidence') === AssistantCanonicalEvidence::SUMMARY
                && config('ai.assistant_vision_v1_matching_enabled') && config('ai.assistant_rag_partial_policy') === 'strict',
            'dense_retrieval' => $service,
            'attribute_retrieval' => config('ai.assistant_attribute_retrieval_enabled'),
            'attribute_rrf_experiment' => config('ai.assistant_attribute_rrf_profile_enabled'),
            'grounded_answers' => AssistantNaturalClaims::enabled(),
            'answer_planner' => $service && config('ai.assistant_answer_planning_enabled'),
        ];
    }
}
