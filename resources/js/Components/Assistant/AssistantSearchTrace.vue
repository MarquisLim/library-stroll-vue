<script setup>
import { computed } from 'vue'
import { executionView } from '../../composables/assistantPresentation.js'

const { trace, execution: turn, registry, locale } = defineProps({ trace: Object, execution: Object, registry: Object, locale: String })
const facts = computed(() => executionView(turn, registry, locale))

const stages = {
    recent_history: 'История', intent: 'Классификация намерения', query_understanding: 'Структура запроса',
    resolver_context: 'Контекст диалога', resolver: 'Выбор прежних источников', dialogue_plan: 'Определение действия',
    normalizer: 'Нормализация', lexical: 'Лексический поиск', dense: 'Dense Search',
    rrf: 'Объединение RRF', colbert: 'Ранжирование ColBERT', constraints: 'Проверка условий', hybrid: 'Hybrid Search', assistant_visibility: 'Доступные изображения',
    ranked_candidates: 'Ранжированные кандидаты',
    previous_sources: 'Источники из диалога', rag_pack: 'Подготовка фактов', composer: 'Выбор фактов',
    qualification_window: 'Подготовка окна проверки', qualification_window_expansion: 'Проверка дополнительных кандидатов',
    semantic_qualification: 'Семантическая квалификация', rag_recheck: 'Проверка источников',
    rag_proof_recheck: 'Повторная проверка доказательств', final: 'Итоговые карточки',
}
const actions = { new_search: 'Новый поиск', use_previous: 'Источники предыдущих ответов', clarify: 'Уточнение', informational: 'Информационный ответ',
    refine_search: 'Уточнение поиска', continue_search: 'Продолжение поиска', filter_previous: 'Отбор прежних работ',
    describe_previous: 'Описание прежней работы', compare_previous: 'Сравнение прежних работ' }
const methods = { rule: 'Локальное правило', dialogue_rule: 'Правило диалога', llm: 'LLM', fallback: 'Резервное правило' }
const packing = { legacy: 'Стандартная', visual_priority: 'Приоритет визуальных фактов', balanced_evidence: 'Сбалансированные факты', compact_selection: 'Компактный отбор' }
const number = value => Number.isFinite(value) ? value.toLocaleString('ru-RU', { maximumFractionDigits: 3 }) : '—'
const execution = value => value === true ? 'Запущен' : value === false ? 'Пропущен' : '—'
const executed = computed(() => Object.entries(trace?.stages ?? {}).filter(([, details]) => details != null))
const lexical = computed(() => trace?.stages?.lexical)
const colbert = computed(() => trace?.stages?.colbert)
const reranked = computed(() => (trace?.candidates ?? []).filter(row => row.colbert)
    .sort((left, right) => left.colbert.before - right.colbert.before))
const ragSources = computed(() => new Set((trace?.rag?.available ?? []).map(row => row.artwork_id)))
const constraints = computed(() => trace?.stages?.constraints)
const checkedCandidates = computed(() => (trace?.candidates ?? []).filter(row => row.constraints)
    .sort((left, right) => left.constraints.after - right.constraints.after))
const evidenceStates = {
    confirmed: 'Подтверждено метаданными',
    contradicted: 'Метаданные противоречат',
    insufficient_evidence: 'Недостаточно данных',
}
const ranked = computed(() => [...(trace?.candidates ?? [])].filter(row => [row.lexical_rank, row.dense_rank, row.attribute_rank, row.hybrid_rank].some(rank => rank != null))
    .sort((left, right) => (left.rrf_rank ?? Infinity) - (right.rrf_rank ?? Infinity) || left.artwork_id - right.artwork_id))
</script>

<template>
    <details class="mt-4 rounded-xl border border-base-300 bg-base-100 text-sm">
        <summary class="min-h-11 cursor-pointer px-3 py-2.5 font-semibold">Исследовательская диагностика</summary>
        <div v-if="trace" class="space-y-3 px-3 pb-3">
            <details v-if="facts" class="rounded-lg border border-base-300 px-2.5 [overflow-wrap:anywhere]">
                <summary class="min-h-11 cursor-pointer py-2.5 font-semibold">
                    {{ locale === 'en' ? 'Search configuration and execution' : 'Конфигурация и выполнение поиска' }}
                </summary>
                <dl class="grid gap-x-4 gap-y-1 pb-2.5 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
                    <template v-for="([label, value]) in [...facts.searchDetails, ...facts.answerDetails]" :key="label">
                        <dt class="text-base-content/75">{{ label }}</dt><dd>{{ value }}</dd>
                    </template>
                </dl>
                <ul v-if="facts.branches.length" class="mb-2.5 flex flex-wrap gap-2">
                    <li v-for="branch in facts.branches" :key="branch.id" class="rounded-lg bg-base-200 px-2 py-1 text-xs">
                        {{ [branch.label, branch.status, branch.method, branch.time].filter(Boolean).join(' · ') }}
                    </li>
                </ul>
            </details>
            <dl class="grid gap-x-4 gap-y-1 [overflow-wrap:anywhere] sm:grid-cols-[auto_1fr]">
                <dt>Исходный запрос</dt><dd>{{ trace.query.original }}</dd>
                <dt>Поисковый запрос</dt><dd>{{ trace.query.used ?? '—' }}</dd>
                <template v-if="trace.query_understanding?.canonical">
                    <dt>Нормализованный запрос</dt><dd>{{ trace.query_understanding.canonical }}</dd>
                </template>
                <dt>Обработка диалога</dt><dd>{{ actions[trace.dialogue?.action] ?? '—' }}</dd>
                <dt>Решение обработчика</dt><dd>{{ actions[trace.dialogue?.resolver_action] ?? '—' }}</dd>
                <template v-if="trace.dialogue?.requested_action">
                    <dt>Эффективный запрос</dt><dd>{{ trace.dialogue.effective_query ?? '—' }}</dd>
                    <dt>Предыдущий ход</dt><dd>{{ trace.dialogue.previous_turn ?? '—' }}</dd>
                    <dt>Разрешённые ссылки</dt><dd>{{ trace.dialogue.resolved.map(row => `№${row.position} → ${row.artwork_id}`).join(', ') || '—' }}</dd>
                    <dt>Уточнение</dt><dd>{{ trace.dialogue.edit ? `${trace.dialogue.edit.key}: ${trace.dialogue.edit.value ?? 'снято'}` : '—' }}</dd>
                    <dt>Исключено повторов</dt><dd>{{ trace.dialogue.excluded_repeats }}</dd>
                    <dt>Обработка</dt><dd>{{ number(trace.dialogue.processing_ms) }} мс</dd>
                </template>
                <template v-if="trace.intent">
                    <dt>Намерение</dt><dd>{{ trace.intent.intent }}</dd>
                    <dt>Классификация</dt><dd>{{ methods[trace.intent.method] }} · {{ number(trace.intent.ms) }} мс</dd>
                    <dt>Причина fallback</dt><dd>{{ trace.intent.fallback_reason ?? trace.intent.context_reason ?? '—' }}</dd>
                    <dt>Токены классификации</dt><dd>{{ number(trace.intent.tokens?.prompt_tokens) }} вход, {{ number(trace.intent.tokens?.output_tokens) }} выход</dd>
                </template>
                <template v-if="trace.execution">
                    <dt>Поиск кандидатов</dt><dd>{{ execution(trace.execution.retrieval_started) }}</dd>
                    <dt>Composer</dt><dd>{{ execution(trace.execution.composer_started) }}</dd>
                    <dt>Вызовы LLM</dt><dd>{{ Object.entries(trace.llm_calls ?? {}).map(([stage, count]) => `${stages[stage]}: ${number(count)}`).join(' · ') }}</dd>
                </template>
                <dt>Фильтры</dt><dd>{{ trace.filters ? JSON.stringify(trace.filters) : '—' }}</dd>
                <dt>Время запроса</dt><dd>{{ number(trace.performance.total_ms) }} мс</dd>
                <dt>Запись диагностики</dt><dd>{{ number(trace.performance.capture_ms) }} мс</dd>
                <template v-if="trace.rag?.strategy">
                    <dt>Упаковка RAG</dt><dd>{{ packing[trace.rag.strategy] ?? trace.rag.strategy }}</dd>
                    <dt>Контекст RAG</dt><dd>{{ number(trace.rag.context_bytes) }} / {{ number(trace.rag.context_limit_bytes) }} байт</dd>
                    <dt>Токены composer</dt><dd>{{ number(trace.rag.composer_usage?.prompt_tokens) }} вход, {{ number(trace.rag.composer_usage?.output_tokens) }} выход</dd>
                    <template v-if="trace.rag.composer_strategy">
                        <dt>Стратегия composer</dt><dd>{{ trace.rag.composer_strategy }}</dd>
                        <dt>Достаточность данных</dt><dd>{{ trace.rag.evidence_status ?? '—' }}</dd>
                        <dt>Причина fallback RAG</dt><dd>{{ trace.rag.fallback_reason ?? '—' }}</dd>
                    </template>
                </template>
            </dl>
            <details v-if="trace.query_understanding">
                <summary class="cursor-pointer font-semibold">Структура запроса</summary>
                <dl class="mt-2 grid gap-x-4 gap-y-1 sm:grid-cols-[auto_1fr]">
                    <dt>Извлечение</dt><dd>{{ methods[trace.query_understanding.method] }} · {{ number(trace.query_understanding.ms) }} мс</dd>
                    <dt>Валидация</dt><dd>{{ trace.query_understanding.validation }}</dd>
                    <dt>Причина fallback</dt><dd>{{ trace.query_understanding.fallback_reason ?? '—' }}</dd>
                    <dt>Токены извлечения</dt><dd>{{ number(trace.query_understanding.tokens?.prompt_tokens) }} вход, {{ number(trace.query_understanding.tokens?.output_tokens) }} выход</dd>
                </dl>
                <p v-if="trace.query_understanding.would_clarify" class="mt-2">Экспериментальная проверка предлагает уточнить запрос.</p>
                <p v-if="trace.query_understanding.redacted" class="mt-2">Структура скрыта при очистке исходного текста.</p>
                <pre v-else-if="trace.query_understanding.structure" class="mt-2 whitespace-pre-wrap [overflow-wrap:anywhere]">{{ JSON.stringify(trace.query_understanding.structure, null, 2) }}</pre>
            </details>
            <div v-if="executed.length" class="overflow-x-auto">
                <table class="table table-xs w-full">
                    <thead><tr><th>Этап</th><th>Количество</th><th>Время, мс</th></tr></thead>
                    <tbody>
                        <tr v-for="[key, stage] in executed" :key="key">
                            <th scope="row">{{ stages[key] ?? key }}</th><td>{{ stage.count ?? '—' }}</td><td>{{ number(stage.ms) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-if="trace.dense_service">
                Embedding {{ number(trace.dense_service.embedding_ms) }} мс · Qdrant {{ number(trace.dense_service.qdrant_ms) }} мс
                · Проверка доступности {{ number(trace.dense_service.visibility_ms) }} мс
            </p>
            <details v-if="ranked.length" class="min-w-0 space-y-2">
                <summary class="min-h-11 cursor-pointer py-2.5 font-semibold">Ранги и оценки кандидатов</summary>
                <div class="overflow-x-auto" tabindex="0" aria-label="Таблица рангов кандидатов">
                    <table class="table table-xs w-full">
                        <thead><tr><th>Работа</th><th>Dense Score</th><th>Dense Rank</th><th>Lexical Rank</th><th>Hybrid Rank</th><th>RRF Score</th><th>Attribute Rank</th></tr></thead>
                        <tbody>
                            <tr v-for="row in ranked" :key="row.artwork_id">
                                <th scope="row">#{{ row.artwork_id }}</th>
                                <td>{{ number(row.dense_score) }}</td><td>{{ number(row.dense_rank) }}</td>
                                <td>{{ number(row.lexical_rank) }}</td><td>{{ number(row.hybrid_rank) }}</td>
                                <td>{{ number(row.rrf_score) }}</td><td>{{ number(row.attribute_rank) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <details v-for="row in ranked.filter(item => item.metadata)" :key="row.artwork_id">
                    <summary class="min-h-11 cursor-pointer py-2.5 text-xs font-semibold">Метаданные работы #{{ row.artwork_id }}</summary>
                    <dl class="space-y-1 text-xs [overflow-wrap:anywhere]">
                        <template v-for="(value, field) in row.metadata" :key="field">
                            <dt class="font-semibold">{{ field }}</dt><dd>{{ Array.isArray(value) ? value.join(', ') : value ?? '—' }}</dd>
                        </template>
                    </dl>
                </details>
            </details>
            <details v-if="trace.rag?.qualifications?.length" class="min-w-0 space-y-2">
                <summary class="min-h-11 cursor-pointer py-2.5 font-semibold">Квалификация и доказательства</summary>
                <div v-for="row in trace.rag.qualifications" :key="row.artwork_id" class="rounded-lg border border-base-300 p-2 text-xs [overflow-wrap:anywhere]">
                    <p class="font-semibold">#{{ row.artwork_id }} · {{ row.state }}</p>
                    <ul class="mt-1 space-y-1">
                        <li v-for="(condition, ref) in row.conditions" :key="ref">
                            {{ ref }} · {{ condition.kind }} · {{ condition.state }}
                            <span v-if="condition.evidence?.length"> · {{ condition.evidence.join(', ') }}</span>
                            <span v-if="condition.reason"> · {{ condition.reason }}</span>
                        </li>
                    </ul>
                    <p v-if="row.exclusion_reason" class="mt-1">{{ row.exclusion_reason }}</p>
                </div>
            </details>
            <details v-if="lexical?.strategy" class="space-y-2">
                <summary class="cursor-pointer font-semibold">Лексическая выдача</summary>
                <dl class="grid gap-x-4 gap-y-1 [overflow-wrap:anywhere] sm:grid-cols-[auto_1fr]">
                    <dt>Стратегия</dt><dd>{{ lexical.strategy }}</dd>
                    <dt>Термины</dt><dd>{{ lexical.terms_redacted ? 'Скрыты' : lexical.terms?.join(', ') || '—' }}</dd>
                    <template v-if="lexical.fallback_reason">
                        <dt>Запрошенная стратегия</dt><dd>{{ lexical.requested_strategy }}</dd>
                    </template>
                    <dt>Причина fallback</dt><dd>{{ lexical.fallback_reason ?? '—' }}</dd>
                    <template v-if="lexical.scanned_documents != null">
                        <dt>Проверено работ</dt><dd>{{ lexical.scanned_documents }}</dd>
                        <dt>Чтение / оценки / доступ, мс</dt><dd>{{ number(lexical.load_ms) }} / {{ number(lexical.score_ms) }} / {{ number(lexical.visibility_ms) }}</dd>
                        <dt>Исключено из-за доступа или отсутствия файла</dt><dd>{{ lexical.excluded_visibility_or_media }}</dd>
                    </template>
                </dl>
                <div v-if="ranked.length" class="overflow-x-auto">
                    <table class="table table-xs w-full">
                        <thead><tr><th>Работа</th><th>Lexical ранг / оценка</th><th>Поля</th><th>Dense ранг / оценка</th><th>RRF ранг / оценка</th><th>Исключения</th></tr></thead>
                        <tbody>
                            <tr v-for="row in ranked" :key="row.artwork_id">
                                <th scope="row">#{{ row.artwork_id }}<span v-if="row.lexical_only" class="block font-normal">Только Lexical</span></th>
                                <td>{{ number(row.lexical_rank) }} / {{ number(row.lexical_score) }}</td>
                                <td>{{ Object.entries(row.lexical_fields ?? {}).map(([field, match]) => `${field} (${match})`).join(', ') || '—' }}</td>
                                <td>{{ number(row.dense_rank) }} / {{ number(row.dense_score) }}</td>
                                <td>{{ number(row.rrf_rank) }} / {{ number(row.rrf_score) }}</td>
                                <td>{{ row.exclusions?.join(', ') || '—' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </details>
            <details v-if="colbert" class="space-y-2">
                <summary class="cursor-pointer font-semibold">Ранжирование ColBERT</summary>
                <dl class="grid gap-x-4 gap-y-1 sm:grid-cols-[auto_1fr]">
                    <dt>Стратегия</dt><dd>{{ colbert.strategy }}</dd>
                    <dt>Глубина</dt><dd>{{ number(colbert.depth) }}</dd>
                    <dt>Время общее / модели, мс</dt><dd>{{ number(colbert.ms) }} / {{ number(colbert.service_ms) }}</dd>
                    <dt>Причина fallback</dt><dd>{{ colbert.fallback_reason ?? '—' }}</dd>
                </dl>
                <div v-if="reranked.length" class="overflow-x-auto">
                    <table class="table table-xs w-full">
                        <thead><tr><th>Работа</th><th>Ранг до / после</th><th>Оценка</th><th>Документ</th><th>Источник RAG</th></tr></thead>
                        <tbody>
                            <tr v-for="row in reranked" :key="row.artwork_id">
                                <th scope="row">#{{ row.artwork_id }}</th>
                                <td>{{ number(row.colbert.before) }} / {{ number(row.colbert.after) }}</td>
                                <td>{{ number(row.colbert.score) }}</td>
                                <td>{{ row.colbert.document }}</td>
                                <td>{{ trace.rag ? (ragSources.has(row.artwork_id) ? 'Да' : 'Нет') : '—' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </details>
            <details v-if="constraints" class="space-y-2">
                <summary class="cursor-pointer font-semibold">Ранжирование по условиям</summary>
                <dl class="grid gap-x-4 gap-y-1 sm:grid-cols-[auto_1fr]">
                    <dt>Исходная стратегия</dt><dd>{{ constraints.baseline }}</dd>
                    <dt>Глубина / коэффициент</dt><dd>{{ number(constraints.depth) }} / {{ number(constraints.strength) }}</dd>
                    <dt>Задержка</dt><dd>{{ number(constraints.ms) }} мс</dd>
                    <dt>Причина fallback</dt><dd>{{ constraints.fallback_reason ?? '—' }}</dd>
                </dl>
                <ul v-if="Object.keys(constraints.conditions ?? {}).length" class="space-y-1 [overflow-wrap:anywhere]">
                    <li v-for="(condition, key) in constraints.conditions" :key="key">{{ condition.text }} · {{ condition.kind }} · {{ condition.mode }}</li>
                </ul>
                <div v-if="checkedCandidates.length" class="overflow-x-auto">
                    <table class="table table-xs w-full">
                        <thead><tr><th>Работа</th><th>Ранг до / после</th><th>Поправка</th><th>Источник RAG</th><th>Доказательства</th></tr></thead>
                        <tbody>
                            <tr v-for="row in checkedCandidates" :key="row.artwork_id">
                                <th scope="row">#{{ row.artwork_id }}</th>
                                <td>{{ number(row.constraints.before) }} / {{ number(row.constraints.after) }}</td>
                                <td>{{ number(row.constraints.delta) }}</td>
                                <td>{{ trace.rag ? (ragSources.has(row.artwork_id) ? 'Да' : 'Нет') : '—' }}</td>
                                <td>
                                    <ul class="space-y-1">
                                        <li v-for="(item, key) in row.constraints.evidence" :key="key">
                                            {{ constraints.conditions?.[key]?.text ?? key }} · {{ evidenceStates[item.state] }} · {{ item.reason }}
                                            <span v-for="(part, index) in item.evidence ?? []" :key="index" class="block">{{ part.field }} · {{ part.fragment }}</span>
                                            <span v-if="item.fields?.length" class="block">{{ item.fields.join(', ') }}</span>
                                        </li>
                                    </ul>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </details>
            <template v-if="trace.rag?.facts.length">
                <h3 class="font-semibold">Факты RAG</h3>
                <ul class="space-y-1 [overflow-wrap:anywhere]">
                    <li v-for="fact in trace.rag.facts" :key="`${fact.source_ref}-${fact.fact_ref}`">
                        #{{ fact.artwork_id }} · {{ fact.fact_ref }} · {{ fact.value }}
                    </li>
                </ul>
                <p>Выбор composer {{ trace.rag.selected.map(fact => `#${fact.artwork_id} · ${fact.fact_ref}`).join(', ') || '—' }}</p>
                <p v-if="trace.rag.confirmed_claims?.length">Перепроверенные ссылки ответа {{ trace.rag.confirmed_claims.map(fact => `#${fact.artwork_id} · ${fact.fact_ref}${fact.match ? ` · ${fact.match}` : ''}`).join(', ') }}</p>
            </template>
            <ul v-if="trace.errors.length" class="space-y-1 text-warning">
                <li v-for="(error, index) in trace.errors" :key="index">
                    {{ stages[error.stage] ?? error.stage }} · {{ error.code }}{{ error.http_status ? ` (${error.http_status})` : '' }}
                </li>
            </ul>
        </div>
        <p v-else class="px-3 pb-3 text-base-content/70">Для этого ответа диагностика не сохранена.</p>
    </details>
</template>
