import { isArtworkCard } from './assistantReplies.js'

export function localized(value, locale) {
    return value?.[locale] ?? value?.ru ?? value?.en ?? ''
}

export const profileLabels = {
    intelligent: ['Интеллектуальный', 'Intelligent'],
    hybrid: ['Гибридный', 'Hybrid'],
    dense: ['Семантический', 'Semantic'],
    lexical: ['Текстовый', 'Text'],
    exact_title: ['Точное название', 'Exact title'],
    catalog: ['По полям каталога', 'Catalog fields'],
    conversation: ['Разговорный ответ', 'Conversation'],
    metadata_similar: ['Близость поисковых метаданных', 'Search metadata similarity'],
    attribute_rrf: ['Гибридный с атрибутами', 'Hybrid with attributes'],
    lexical_reserve: ['Текстовый с резервом', 'Text with reserve'],
    lexical_attribute_rrf: ['Текстовый с атрибутами через RRF', 'Text and attributes via RRF'],
    server_default: ['Настройки сервера', 'Server defaults'],
    deterministic: ['Быстрый', 'Fast'],
    adaptive: ['Адаптивный', 'Adaptive'],
    planned: ['С планированием', 'Planned'],
    legacy: ['Стандартный ответ', 'Standard answer'],
}

const actions = {
    unavailable: ['Разбор запроса недоступен', 'Query processing unavailable'],
    new_search: ['Новый поиск', 'New search'], continue_search: ['Продолжение поиска', 'Continue search'],
    refine_search: ['Уточнение поиска', 'Refine search'], informational: ['Справочный ответ', 'Informational reply'],
    clarify: ['Запрос уточнения', 'Clarification'], use_previous: ['Использованы прежние источники', 'Used previous sources'],
    filter_previous: ['Отбор прежних работ', 'Filtered previous works'], describe_previous: ['Описание работы', 'Described a work'],
    compare_previous: ['Сравнение работ', 'Compared works'],
    similar_previous: ['Поиск похожих по метаданным', 'Find similar by metadata'],
}
const processing = {
    rules: ['Правила разбора', 'Parsing rules'], llm: ['Модель разбора', 'Query parsing model'],
    llm_recovery: ['Модель разбора с восстановлением', 'Query parsing model with recovery'],
    adaptive_rules: ['Локальный разбор', 'Local parsing'],
    adaptive_model: ['Открытый разбор моделью', 'Open-vocabulary model parsing'],
}
const branchLabels = { lexical: ['Текстовая', 'Text'], dense: ['Семантическая', 'Semantic'], attribute: ['Атрибутная', 'Attribute'],
    normalized_dense: ['Семантическая по нормализованному запросу', 'Semantic from the normalized query'],
    exact_title: ['По точному названию', 'Exact title'], catalog: ['Проверенные поля каталога', 'Verified catalog fields'],
    similar: ['Близость векторов поисковых метаданных', 'Search metadata vector similarity'] }
const branchStatus = {
    completed: ['Выполнена', 'Completed'], skipped: ['Пропущена', 'Skipped'], unavailable: ['Недоступна', 'Unavailable'],
}
const branchMethods = {
    title_like: ['Поиск по названию', 'Title lookup'], metadata_tokens: ['Токены метаданных', 'Metadata tokens'],
    short: ['Краткие доказательства', 'Short evidence'], 'vision-summary-v2': ['Полный снимок F2', 'Full F2 snapshot'],
    metadata_vector: ['Вектор поискового текста работы', 'Search text vector for the selected work'],
}
const conditionKinds = {
    attribute: ['Признак', 'Attribute'], color: ['Цвет', 'Color'], background_color: ['Цвет фона', 'Background color'],
    media: ['Тип работы', 'Media type'], genre: ['Жанр', 'Genre'], style: ['Стиль', 'Style'], scene: ['Сцена', 'Scene'],
    relation: ['Связь объектов', 'Object relation'], presence: ['Исключение объекта', 'Object exclusion'],
}
const fallbackLabels = {
    lexical_only_fallback: ['Семантическая ветка недоступна. Сработал текстовый поиск.', 'Semantic search was unavailable. Text search ran.'],
    dense_unavailable: ['Семантический поиск недоступен. Повторите запрос позже или выберите другой метод.', 'Semantic search was unavailable. Try again later or choose another method.'],
    title_lookup: ['Поиск по метаданным недоступен. Использованы названия.', 'Metadata search was unavailable. Titles were used.'],
    attribute_unavailable: ['Атрибутная ветка недоступна. Использована базовая выдача.', 'Attribute search was unavailable. The base results were used.'],
    attribute_budget: ['Не успели проверить признаки всех работ. Показана базовая выдача, часть условий может не совпасть.', 'Some works could not be checked in time. Base results may not match all conditions.'],
    attribute_query_unsupported: ['Для этого запроса атрибутная ветка пропущена.', 'Attribute search was skipped for this query.'],
    attribute_no_candidates: ['Атрибутная ветка не добавила кандидатов. Использована базовая выдача.', 'Attribute search added no candidates. The base results were used.'],
    qualification_unavailable: ['Не удалось проверить соответствие найденных работ.', 'The results could not be verified.'],
    adaptive_unverified: ['Выдача по исходному запросу. Условия не проверены.', 'Results from the original query. Conditions were not verified.'],
    cited_answer_unavailable: ['Не удалось сформировать ответ с источниками.', 'An answer with citations could not be prepared.'],
    answer_planner_unavailable: ['Планировщик недоступен. Ответ сформирован в быстром режиме.', 'The planner was unavailable. Fast mode produced the answer.'],
    legacy_reranking_unavailable: ['Порядок кандидатов сохранён после сбоя дополнительного ранжирования.', 'Candidate order was kept after additional ranking was unavailable.'],
    similar_unavailable: ['Поиск похожих по метаданным временно недоступен.', 'Metadata similarity search is temporarily unavailable.'],
    similar_anchor_unindexed: ['У выбранной работы нет актуального поискового вектора.', 'The selected work has no current search vector.'],
}
const parseIssues = {
    contract: ['Модель вернула непригодную структуру.', 'The model returned an unusable structure.'],
    binding: ['Не удалось установить принадлежность признака.', 'A feature could not be linked to its subject.'],
    coverage: ['Разбор не сохранил все условия запроса.', 'The parse did not retain all query conditions.'],
    timeout: ['Разбор превысил лимит времени.', 'Query parsing timed out.'],
    service_unavailable: ['Сервис разбора недоступен.', 'The parsing service is unavailable.'],
}

const translate = (pair, locale) => pair?.[locale === 'en' ? 1 : 0]
const known = (labels, id, locale) => Object.hasOwn(labels, id) ? translate(labels[id], locale) : undefined
const list = value => Array.isArray(value) ? value : []

export function profileName(id, registry, locale) {
    if (id === 'deterministic') return known(profileLabels, id, locale)
    const entry = [...list(registry?.search_profiles), ...list(registry?.answer_modes)].find(item => item?.id === id)
    return localized(entry?.name, locale) || known(profileLabels, id, locale)
}

export function executionView(execution, registry, locale) {
    if (execution?.schema_version !== 1) return null
    const en = locale === 'en'
    const fmt = new Intl.NumberFormat(en ? 'en' : 'ru', { maximumFractionDigits: 3 })
    const numeric = value => Number.isFinite(value) && value >= 0 ? fmt.format(value) : undefined
    const time = value => numeric(value) === undefined ? undefined : `${numeric(value)} ${en ? 'ms' : 'мс'}`
    const search = execution.search ?? {}
    const answer = execution.answer ?? {}
    const qualification = search.qualification ?? {}
    const parsed = search.query_processing ?? {}
    const semantic = search.adaptive ?? {}
    const profile = id => profileName(id, registry, locale)
    const branches = list(search.branches).flatMap(row => {
        const label = known(branchLabels, row?.id, locale)
        const status = known(branchStatus, row?.status, locale)
        return label && status ? [{ id: row.id, label, status, method: known(branchMethods, row.method, locale), time: time(row.ms) }] : []
    })
    const fusion = list(search.fusion).flatMap(row => {
        if (row?.method === 'reserve') return [en ? 'Attribute reserve' : 'Резерв атрибутов']
        if (row?.method !== 'rrf') return []
        const label = row.stage === 'attribute' ? (en ? 'Attribute RRF' : 'Атрибутный RRF') : (en ? 'Hybrid RRF' : 'Гибридный RRF')
        return [`${label}${numeric(row.k) === undefined ? '' : ` (k = ${numeric(row.k)})`}`]
    })
    const fallback = [...new Set([...list(search.fallbacks), answer.fallback])].flatMap(code => {
        const label = known(fallbackLabels, code, locale)
        return label ? [label] : []
    })
    const action = known(actions, execution.action, locale)
    const searchName = profile(search.effective_profile)
    const answerName = profile(answer.effective_mode)
    const noSearch = Array.isArray(search.branches) && search.branches.length === 0 && search.effective_profile === null
    const previous = profile(search.changed_from)
    const current = profile(search.requested_profile ?? 'server_default')
    const kinds = list(parsed.condition_kinds).map(kind => known(conditionKinds, kind, locale)).filter(Boolean)
    const preset = execution.server_preset?.id === 'grounded-v1' ? 'grounded-v1' : undefined
    const plannerTransition = answer.requested_mode === 'adaptive' && answer.effective_mode === 'deterministic' && !answer.fallback
        ? (en ? 'Adaptive mode used the fast answer for this turn.' : 'В этом ходе адаптивный режим сформировал быстрый ответ.') : null
    const rows = entries => entries.filter(([, value]) => typeof value === 'string' && value.length > 0)

    return {
        action, searchName, answerName, noSearch, branches, fallback, plannerTransition,
        overviewSearch: rows([
            [en ? 'Selected search' : 'Выбранный поиск', Object.hasOwn(search, 'requested_profile')
                && (search.requested_profile !== null || !noSearch) ? current : undefined],
            [en ? 'Search used' : 'Выполненный поиск', searchName],
            [en ? 'Query understanding' : 'Понимание запроса', known(processing, parsed.method, locale)],
            [en ? 'Query policy' : 'Политика разбора', search.semantic_policy === 'auto-v1' ? 'Auto'
                : search.semantic_policy === 'open-v1' ? (en ? 'Open understanding' : 'Расширенный разбор') : undefined],
            [en ? 'Answer used' : 'Формирование ответа', answerName],
        ]),
        change: previous && current ? `${en ? 'Search method changed for this continuation' : 'Метод изменён при продолжении'} · ${previous} → ${current}` : null,
        details: rows([[en ? 'Server preset' : 'Серверный preset', preset], [en ? 'Turn action' : 'Действие', action],
            [en ? 'Processing time' : 'Время обработки', time(execution.ms)]]),
        searchDetails: rows([
            [en ? 'Requested search' : 'Запрошенный поиск', Object.hasOwn(search, 'requested_profile')
                && (search.requested_profile !== null || !noSearch) ? profile(search.requested_profile ?? 'server_default') : undefined],
            [en ? 'Search used' : 'Выполненный поиск', searchName],
            [en ? 'Query processing' : 'Разбор запроса', known(processing, parsed.method, locale)],
            [en ? 'Parsing issue' : 'Причина сбоя разбора', known(parseIssues, semantic.plan?.issue, locale)],
            [en ? 'Parsing status' : 'Результат разбора', parsed.status === 'clarification_required'
                ? (en ? 'Needs clarification' : 'Требуется уточнение')
                : parsed.status === 'unavailable' ? (en ? 'Unavailable' : 'Недоступен') : undefined],
            [en ? 'Objects' : 'Объекты', numeric(parsed.objects)], [en ? 'Conditions' : 'Условия', numeric(parsed.conditions)],
            [en ? 'Condition types' : 'Типы условий', kinds.join(', ')], [en ? 'Rank fusion' : 'Объединение списков', fusion.join(' · ')],
            [en ? 'Query plan attempts' : 'Попыток разобрать запрос', numeric(semantic.plan?.attempts)],
            [en ? 'Query plan model calls' : 'Вызовов модели для разбора', numeric(semantic.plan?.calls)],
            [en ? 'Metadata verification model calls' : 'Вызовов модели для проверки метаданных', numeric(semantic.metadata?.calls)],
            [en ? 'Candidates' : 'Кандидаты', numeric(search.candidates)], [en ? 'Works checked' : 'Работ проверено', numeric(qualification.evaluated)],
            [en ? 'Admitted' : 'Допущено', numeric(qualification.admitted)], [en ? 'Excluded' : 'Исключено', numeric(qualification.excluded)],
            [en ? 'Unconfirmed condition checks' : 'Неподтверждённых проверок условий', numeric(qualification.unconfirmed_conditions)],
        ]),
        answerDetails: rows([
            [en ? 'Requested answer mode' : 'Запрошенный режим ответа', Object.hasOwn(answer, 'requested_mode') ? profile(answer.requested_mode ?? 'server_default') : undefined],
            [en ? 'Answer mode used' : 'Выполненный режим ответа', answerName],
            [en ? 'Planning requests' : 'Запросы на планирование', numeric(answer.planner_requests)],
            [en ? 'Model calls for planning' : 'Вызовы модели для планирования',
                answer.llm_calls === null ? (en ? 'Count unconfirmed' : 'Число не подтверждено') : numeric(answer.llm_calls)],
            [en ? 'Answer preparation' : 'Формирование ответа', time(answer.ms)],
        ]),
    }
}

const searchActions = ['new_search', 'continue_search', 'refine_search']

export function visibleAssistantDiagnostics(reply, enabled) {
    return enabled === true && reply?.diagnostics ? reply.diagnostics : null
}

export function orderedAssistantCards(reply, locale, chosen = []) {
    const cards = assistantCardGroups(reply, locale).flatMap(group => group.cards)
        .filter(card => isArtworkCard(card) && Number.isSafeInteger(card.number) && card.number > 0 && card.number <= 20)
    return chosen.length ? [...new Set(chosen)].map(number => cards.find(c => c.number === number)).filter(Boolean) : cards
}

export function collectionSeed(text, lang) {
    const [subject, ...negatives] = text.trim().split(/\s+(?:без|without|excluding|исключая)\s+/iu)
    const [topic, ...required] = subject.split(/\s*[,;]\s*/u)
    const excluded = []
    for (const group of negatives) {
        const [term, ...rest] = group.split(/\s*[,;]\s*/u)
        excluded.push(term)
        // The dialogue appends edits to the whole subject, including its negative clause.
        for (const part of rest) {
            if (/^(?:фото(?:графии)?|photos?|photographs?|на \p{L}+ фоне|(?:on |against )?(?:a |the )?\p{L}+ (?:background|backdrop))$/iu.test(part)) required.push(part)
            else excluded.push(part)
        }
    }
    return new URLSearchParams({ topic, lang, required: required.join(', '), excluded: excluded.join(', ') })
}

export function assistantQuickActions(reply, locale, enabled, chosen = []) {
    const isSearch = searchActions.includes(reply?.execution?.action)
    const unverifiedSearch = reply?.status === 'search_fallback' && isSearch
        && reply.execution.search?.fallbacks?.includes('adaptive_unverified')
    if (!enabled || (!unverifiedSearch && reply?.status !== 'ok') || reply.sourceStatus === 'unavailable' || reply.sourceStatus === 'none') return []
    const cards = orderedAssistantCards(reply, locale, chosen)
    if (!cards.length) return []
    const [first, second] = cards
    const en = locale === 'en'
    return [
        ...(isSearch ? [{ id: 'continue', label: en ? 'Show more' : 'Ещё', query: en ? 'Show more' : 'Покажи ещё' }] : []),
        { id: 'describe', label: en ? `Describe #${first.number}` : `Описать №${first.number}`,
            query: en ? `Describe image #${first.number}` : `Опиши картинку #${first.number}` },
        ...(second ? [{ id: 'compare', label: en ? `Compare #${first.number} and #${second.number}` : `Сравнить №${first.number} и №${second.number}`,
            query: en ? `Compare images #${first.number} and #${second.number}` : `Сравни работы #${first.number} и #${second.number}` }] : []),
        ...(isSearch ? [{ id: 'refine', label: en ? 'Refine search' : 'Уточнить', query: en ? 'Only ' : 'Только ' }] : []),
    ]
}

export function assistantCardGroups(reply, locale) {
    const en = locale === 'en'
    const headings = {
        confirmed: en ? 'Confirmed matches' : 'Подтверждено по данным',
        possible: en ? 'Possible matches' : 'Возможные совпадения',
        unverified: en ? 'Semantically similar · unverified' : 'Без проверки условий',
        fallback: en ? 'Unverified search results' : 'Результаты поиска без проверки',
        other: null,
    }
    const legacyPossible = new Set(list(reply.possibleResults).map(card => card.number))
    const groups = new Map()
    const seen = new Set()
    for (const card of list(reply.results)) {
        if (!isArtworkCard(card) || seen.has(card.artwork_id)) continue
        seen.add(card.artwork_id)
        const group = Object.hasOwn(headings, card.matchGroup) ? card.matchGroup
            : legacyPossible.has(card.number) ? 'possible'
                : reply.status === 'search_fallback' ? 'fallback' : 'other'
        groups.set(group, [...(groups.get(group) ?? []), card])
    }
    return Object.keys(headings).filter(group => groups.has(group))
        .map(group => ({ id: group, heading: headings[group], cards: groups.get(group) }))
}
