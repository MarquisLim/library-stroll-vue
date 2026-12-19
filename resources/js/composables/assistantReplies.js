export const assistantQueryLimit = 500
let previewRequest = 0

export function assistantPreviewUrl(artworkId) {
    // A fresh card must reach the access check even if this document already decoded the image.
    return `/assistant/artworks/${artworkId}/preview?v=${Date.now()}-${++previewRequest}`
}

const errors = {
    401: 'Войдите в аккаунт, чтобы продолжить.',
    403: 'У вашего аккаунта нет прав на это действие.',
    404: 'Этот раздел ассистента сейчас недоступен.',
    409: 'Диалог изменился, достигнут лимит или источники больше не актуальны.',
    413: 'Запрос слишком большой. Сократите его и попробуйте ещё раз.',
    419: 'Сессия устарела. Обновите страницу или войдите снова.',
    422: 'Проверьте запрос. Допустимо от 1 до 500 символов.',
    429: 'Достигнут лимит запросов. Попробуйте чуть позже.',
    503: 'Сервис временно недоступен. Попробуйте чуть позже.',
}

export function assistantError(error) {
    const invalid = error?.response?.data?.errors
    if (error?.response?.status === 422 && (invalid?.['payload.search_profile'] || invalid?.['payload.answer_mode'])) {
        return 'Выбранный режим больше недоступен. Выберите другой режим или настройки сервера.'
    }
    return errors[error?.response?.status] ?? 'Не удалось связаться с ассистентом. Проверьте подключение.'
}

const clarifications = {
    ambiguous_subject: 'Уточните, что должно быть изображено. Например, назовите объект или место.',
    too_broad: 'Сузьте запрос. Например, добавьте тему, место или визуальную деталь.',
}

const contextNotices = {
    ambiguous_subject: ['Уточните, что должно быть изображено.', 'What would you like the image to show?'],
    missing_topic: ['Сначала задайте тему поиска изображений.', 'Start by telling me what images to find.'],
    ambiguous_reference: ['Уточните, о какой карточке или детали идёт речь.', 'Which card or detail do you mean?'],
    ambiguous_refinement: ['Уточните, какое условие добавить, заменить или убрать.', 'Which requirement should I add, replace or remove?'],
    card_unavailable: ['Эта карточка недоступна. Укажите номер другой работы.', 'That card is unavailable. Please specify another card number.'],
    comparison_needs_cards: ['Укажите от двух до пяти карточек для сравнения.', 'Specify two to five cards to compare.'],
    visual_similarity_unavailable: ['Поиск по визуальному сходству с карточкой недоступен. Опишите, что нужно найти.', 'Visual similarity search from a card is unavailable. Describe what you would like to find.'],
    details_limited: ['По доступным метаданным можно подтвердить лишь часть запрошенных сведений.', 'The available metadata only supports part of what you asked for.'],
    search_exhausted: ['В текущей выдаче больше нет новых доступных работ. Попробуйте уточнить запрос.', 'No new accessible images remain in the current result set. Try refining your query.'],
    theme_limit: ['Достигнут лимит текущей темы. Начните новый поиск.', 'This search topic reached its limit. Start a new search.'],
}

export function clarification(code) {
    return Object.hasOwn(clarifications, code) ? clarifications[code] : 'Попробуйте уточнить запрос, добавив конкретную деталь.'
}

export function isArtworkCard(card) {
    return Number.isSafeInteger(card?.artwork_id) && card.artwork_id > 0
        && (card.title === null || typeof card.title === 'string') && card.url === `/artworks/${card.artwork_id}`
}

export function ragReply(data, fromHistory = false, query = data.user_query ?? '') {
    const sourceStatus = fromHistory ? data.source_status : null
    const status = fromHistory ? data.result_status : data.status
    const informational = status === 'informational'
    const sources = []
    const references = new Map()
    if (!['informational', 'no_confirmed_matches', 'qualification_unavailable'].includes(status)
        && sourceStatus !== 'unavailable' && sourceStatus !== 'none' && Array.isArray(data.sources)) {
        const counts = new Map()
        for (const source of data.sources) counts.set(source?.source_ref, (counts.get(source?.source_ref) ?? 0) + 1)
        for (const source of data.sources) {
            if (!isArtworkCard(source) || typeof source.source_ref !== 'string'
                || !/^s[1-9]\d*$/.test(source.source_ref) || counts.get(source.source_ref) !== 1) continue
            const stable = Number.isInteger(source.position) && source.position >= 1 && source.position <= 20
            const group = ['confirmed', 'possible', 'unverified'].includes(source.match_group) ? source.match_group : null
            const card = { artwork_id: source.artwork_id, title: source.title, url: source.url,
                ...(source.recommendation?.target_id === source.artwork_id ? { recommendation: source.recommendation } : {}),
                number: stable ? source.position : sources.length + 1, ...(group ? { matchGroup: group } : {}) }
            references.set(source.source_ref, card)
            sources.push(card)
        }
    }

    const fragments = []
    const fragmentKeys = new Set()
    if (status === 'ok' && Array.isArray(data.answer)) {
        for (const fragment of data.answer) {
            const source = references.get(fragment?.source_ref)
            if (!source || typeof fragment.text !== 'string' || !fragment.text.trim()
                || typeof fragment.fact_ref !== 'string' || !/^f(?:[1-9]|1[01])$/.test(fragment.fact_ref)) continue
            const key = JSON.stringify([fragment.source_ref, fragment.text.trim()])
            if (fragmentKeys.has(key)) continue
            fragmentKeys.add(key)
            fragments.push({ text: fragment.text, source,
                ...(['supported', 'partial'].includes(fragment.match) ? { match: fragment.match } : {}) })
        }
    }

    let message = null
    const conversation = data.conversation_answer
    const conversationAnswer = informational && typeof conversation?.text === 'string'
        && ['local', 'documentation', 'model'].includes(conversation.origin)
        ? { origin: conversation.origin, text: conversation.text,
            sources: Array.isArray(conversation.sources) ? conversation.sources.filter(source =>
                typeof source?.title === 'string' && typeof source?.url === 'string'
                && /^https:\/\/github\.com\/MarquisLim\/library-stroll-vue\/blob\/docker\/docs\/ru\/[a-z0-9-]+\.md$/.test(source.url)) : [] }
        : null
    if (informational) {
        const { code, text } = data.reply ?? {}
        const valid = typeof code === 'string' && /^(ru|en)\.(greeting|thanks|capabilities|help|instructions|examples|unsupported_media|organize_media|out_of_scope)$/.test(code)
        message = conversationAnswer?.text ?? (valid && typeof text === 'string' && text.trim() ? text : 'Ответ недоступен.')
    } else if (status === 'clarification_required') {
        message = clarification(data.clarification_code)
    }

    const english = /[a-z]/i.test(query) && !/\p{Script=Cyrillic}/u.test(query)
    const rated = fragments.filter(fragment => fragment.match)
    if (rated.length) {
        const supported = rated.some(fragment => fragment.match === 'supported')
        message = english
            ? (supported ? 'The cited metadata describes why these results may match.' : 'Only partial matches are supported by the available metadata.')
            : (supported ? 'В источниках ниже указано, чем найденные работы подходят запросу.' : 'По доступным метаданным удалось подтвердить только частичные совпадения.')
    } else if (english && status === 'no_results') {
        message = 'Search returned no accessible images. Try rephrasing your query.'
    } else if (english && status === 'insufficient_evidence') {
        message = 'The available results lack enough evidence to answer. Try adding or changing a visual detail.'
    } else if (status === 'no_confirmed_matches') {
        message = english ? 'I could not confirm a match in the results.' : 'В текущей выдаче не удалось подтвердить ни одного совпадения.'
    } else if (status === 'qualification_unavailable') {
        message = english ? 'I could not verify the results. Try again.' : 'Проверить найденные работы не удалось. Попробуйте ещё раз.'
    } else if (status === 'query_processing_unavailable') {
        message = english ? 'The query processing service is unavailable. Please try again.' : 'Сервис разбора запроса временно недоступен. Попробуйте ещё раз.'
    } else if (status === 'query_processing_failed') {
        message = english ? 'I could not reliably parse the query requirements.' : 'Не удалось надёжно разобрать условия запроса.'
    } else if (english && status === 'search_fallback') {
        message = sourceStatus === 'none' ? 'No search cards are available in this saved turn.'
            : 'I could not prepare a cited answer. These are unverified search results.'
    }
    const contextNotice = !informational && Object.hasOwn(contextNotices, data.context_notice)
        ? (data.context_notice === 'details_limited' && !fragments.length
            ? (english ? 'The available metadata does not establish the requested detail.' : 'В доступных метаданных нет подтверждения запрошенной детали.')
            : contextNotices[data.context_notice][Number(english)]) : null
    if (contextNotice) message = contextNotice

    const natural = data.natural_answer
    const claimKeys = new Set()
    const naturalAnswer = natural?.version === 'grounded-v1' && ['ru', 'en'].includes(natural.locale)
        && typeof natural.intro === 'string' && Array.isArray(natural.claims)
        ? { intro: natural.intro, locale: natural.locale,
            limitation: typeof natural.limitation === 'string' ? natural.limitation : null,
            claims: natural.claims.slice(0, 3).flatMap(claim => {
                if (typeof claim?.text !== 'string' || !Array.isArray(claim.sources)
                    || !claim.sources.length || claim.sources.length > 3
                    || !claim.sources.every(ref => references.has(ref))) return []
                const refs = [...new Set(claim.sources)]
                const key = JSON.stringify([claim.text.trim(), [...refs].sort()])
                if (claimKeys.has(key)) return []
                claimKeys.add(key)
                return [{ text: claim.text, sources: refs.map(ref => references.get(ref)) }]
            }) }
        : null
    const partialSources = new Set(fragments.filter(fragment => fragment.match === 'partial').map(fragment => fragment.source.number))
    const possibleResults = sources.filter(source => status === 'insufficient_evidence' || partialSources.has(source.number))
    return { status, fragments, results: sources, sourceStatus: informational ? 'none' : sourceStatus, message,
        ...(typeof data.applied_query === 'string' ? { appliedQuery: data.applied_query } : {}),
        ...(naturalAnswer ? { naturalAnswer } : {}),
        ...(conversationAnswer ? { conversationAnswer } : {}),
        ...(naturalAnswer && contextNotice ? { contextNotice } : {}),
        ...(english ? { locale: 'en' } : (/\p{Script=Cyrillic}/u.test(query) ? { locale: 'ru' } : {})),
        ...(possibleResults.length ? { possibleResults, possibleHeading: english ? 'Possible matches' : 'Возможные совпадения' } : {}),
        ...(data.execution?.schema_version === 1 ? { execution: data.execution } : {}),
        ...(Object.hasOwn(data, 'diagnostics') ? { diagnostics: data.diagnostics } : {}) }
}
