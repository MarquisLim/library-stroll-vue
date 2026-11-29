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
    return errors[error?.response?.status] ?? 'Не удалось связаться с ассистентом. Проверьте подключение.'
}

const clarifications = {
    ambiguous_subject: 'Уточните, что должно быть изображено. Например, назовите объект или место.',
    too_broad: 'Сузьте запрос. Например, добавьте тему, место или визуальную деталь.',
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
    if (!informational && sourceStatus !== 'unavailable' && sourceStatus !== 'none' && Array.isArray(data.sources)) {
        const counts = new Map()
        for (const source of data.sources) counts.set(source?.source_ref, (counts.get(source?.source_ref) ?? 0) + 1)
        for (const source of data.sources) {
            if (!isArtworkCard(source) || typeof source.source_ref !== 'string'
                || !/^s[1-9]\d*$/.test(source.source_ref) || counts.get(source.source_ref) !== 1) continue
            const card = { artwork_id: source.artwork_id, title: source.title, url: source.url, number: sources.length + 1 }
            references.set(source.source_ref, card)
            sources.push(card)
        }
    }

    const fragments = []
    if (status === 'ok' && Array.isArray(data.answer)) {
        for (const fragment of data.answer) {
            const source = references.get(fragment?.source_ref)
            if (!source || typeof fragment.text !== 'string' || !fragment.text.trim()
                || typeof fragment.fact_ref !== 'string' || !/^f(?:[1-9]|1[01])$/.test(fragment.fact_ref)) continue
            fragments.push({ text: fragment.text, source,
                ...(['supported', 'partial'].includes(fragment.match) ? { match: fragment.match } : {}) })
        }
    }

    let message = null
    if (informational) {
        const { code, text } = data.reply ?? {}
        const valid = typeof code === 'string' && /^(ru|en)\.(greeting|capabilities|help|unsupported_media|organize_media|out_of_scope)$/.test(code)
        message = valid && typeof text === 'string' && text.trim() ? text : 'Ответ недоступен.'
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
    } else if (english && status === 'search_fallback') {
        message = sourceStatus === 'none' ? 'No search cards are available in this saved turn.'
            : 'I could not prepare a cited answer. These are unverified search results.'
    }

    const partialSources = new Set(fragments.filter(fragment => fragment.match === 'partial').map(fragment => fragment.source.number))
    const possibleResults = sources.filter(source => status === 'insufficient_evidence' || partialSources.has(source.number))
    return { status, fragments, results: sources, sourceStatus: informational ? 'none' : sourceStatus, message,
        ...(possibleResults.length ? { possibleResults, possibleHeading: english ? 'Possible matches' : 'Возможные совпадения' } : {}),
        ...(Object.hasOwn(data, 'diagnostics') ? { diagnostics: data.diagnostics } : {}) }
}
