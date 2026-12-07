import fs from 'node:fs'
import path from 'node:path'

const root = process.argv[2]
const read = name => JSON.parse(fs.readFileSync(path.join(root, name), 'utf8').replace(/^\uFEFF/, ''))
const write = (name, contents) => fs.writeFileSync(path.join(root, name), contents, 'utf8')
const reference = JSON.parse(fs.readFileSync(new URL('./vision-quality-reference.json', import.meta.url), 'utf8'))
const copyCorrections = JSON.parse(fs.readFileSync(new URL('./vision-quality-presentation-corrections.json', import.meta.url), 'utf8'))
const catalog = read('catalog.json')
const panel = read('panel.json').images
const protocol = read('protocol.json')
const images = protocol.vision_ids.map(id => panel.find(row => row.id === id))
const vision = fs.readFileSync(path.join(root, 'vision.ndjson'), 'utf8').split(/\r?\n/).filter(Boolean).map(JSON.parse)
const count = (rows, fn) => rows.filter(fn).length
const freq = (rows, fn) => {
    const counts = new Map()
    for (const row of rows) {
        const key = fn(row) || '(empty)'
        counts.set(key, (counts.get(key) ?? 0) + 1)
    }
    return Object.fromEntries([...counts].sort((a, b) => b[1] - a[1]))
}
const norm = s => String(s ?? '').normalize('NFKC').trim().toLowerCase().replace(/^#|[.,;!?]+$/gu, '').replace(/\s+/gu, ' ')
const cyr = s => /\p{Script=Cyrillic}/u.test(s)
const lat = s => /\p{Script=Latin}/u.test(s)
const tags = (r, field) => r.metadata?.[field] ?? []
const same = (left, right) => {
    const a = new Set(left.map(norm).filter(Boolean))
    return [...new Set(right.map(norm).filter(Boolean))].filter(tag => a.has(tag))
}
const rank = (values, p) => values.length ? values.toSorted((a, b) => a - b)[Math.ceil(values.length * p) - 1] : null
const times = values => ({ n: values.length, p50: rank(values, .50), p95: rank(values, .95) })
const works = catalog.works
const indexed = works.filter(w => w.status === 'indexed')
const annotated = works.filter(w => w.metadata)
const points = new Map()
for (const point of catalog.points) {
    const id = point.payload.artwork_id
    points.set(id, [...(points.get(id) ?? []), point])
}
const ids = new Set(indexed.map(r => r.id))
const output = {
    catalog: { works: works.length, public: count(works, w => w.public), types: freq(works, w => w.type),
        status: freq(works, w => w.status), ai_allowed: count(works, w => w.ai_allowed),
        categories: freq(works, w => w.category), sources: freq(works, w => w.source), license: freq(works, w => w.license),
        versions: freq(indexed, w => [w.vision_model || '(empty)', w.chat_model, w.embedding_model, w.embedding_dimension,
            w.schema_version, w.prompt_version].join(' / ')),
        last_current_analysis_source: freq(indexed, w => w.analysis_source),
        analysis_model_vision: count(indexed, w => !!w.vision_model), historical_successful_runs: catalog.run_counts,
        metadata: {n: annotated.length, empty: Object.fromEntries(['summary', 'objects', 'themes', 'styles', 'mood',
            'colors', 'tags_ru', 'tags_en'].map(k => [k, count(annotated, w => !w.metadata[k]?.length)])),
        duplicate_within_tag_language: count(annotated, w => ['tags_ru', 'tags_en'].some(k => new Set(tags(w, k).map(norm)).size < tags(w, k).length)),
        duplicate_across_tag_languages: count(annotated, w => same(tags(w, 'tags_ru'), tags(w, 'tags_en')).length),
        duplicate_user_and_ai_tags: count(annotated, w => same(w.tags, [...tags(w, 'tags_ru'), ...tags(w, 'tags_en')]).length),
        tags_ru_with_latin: count(annotated, w => tags(w, 'tags_ru').some(lat)),
        tags_en_with_cyrillic: count(annotated, w => tags(w, 'tags_en').some(cyr)),
        summaries_mixed_script: count(annotated, w => cyr(w.metadata.summary ?? '') && lat(w.metadata.summary ?? '')),
        no_literal_object_in_summary: count(annotated, w => tags(w, 'objects').length && !tags(w, 'objects').some(o => norm(w.metadata.summary).includes(norm(o)))),
        no_literal_color_in_summary: count(annotated, w => tags(w, 'colors').length && !tags(w, 'colors').some(o => norm(w.metadata.summary).includes(norm(o)))),
        no_literal_style_in_summary: count(annotated, w => tags(w, 'styles').length && !tags(w, 'styles').some(o => norm(w.metadata.summary).includes(norm(o)))),
        object_absent_from_tags: count(annotated, w => tags(w, 'objects').length && !same(tags(w, 'objects'), tags(w, 'tags_en')).length) },
        publications: {title_technical: count(works, w => w.title_technical), title_generic: count(works, w => w.title_generic),
            title_empty: count(works, w => w.title_empty), title_equals_filename: count(works, w => w.title_equals_filename),
            no_description: count(works, w => !w.description_chars), description_under_50: count(works, w => w.description_chars < 50),
            description_over_500: count(works, w => w.description_chars > 500),
            description_url: count(works, w => w.description_url), description_template: count(works, w => w.description_template),
            description_mixed_script: count(works, w => w.description_mixed_script),
            technical_ids: works.filter(w => w.public && (w.title_technical || w.title_generic)).map(w => w.id)},
        consistency: {points: catalog.points.length, duplicates: count([...points.values()], p => p.length > 1),
            mysql_without_point: count(indexed, w => !points.has(w.id)), point_without_indexed_mysql: count([...points.keys()], id => !ids.has(id)),
            mismatched_point_id: count(indexed, w => points.has(w.id) && !points.get(w.id).some(p => p.id === w.point)),
            mismatched_revision: count(indexed, w => points.has(w.id) && !points.get(w.id).some(p => p.payload.content_hash === w.content_hash)),
            mismatched_versions: count(indexed, w => points.has(w.id) && !points.get(w.id).some(p =>
                Number(p.payload.schema_version) === w.schema_version && Number(p.payload.prompt_version) === w.prompt_version)) },
        recorded_full_jobs_ms: times(indexed.filter(w => w.analysis_source && Number.isFinite(w.job_ms)).map(w => w.job_ms)),
        fingerprint: catalog.fingerprint,
    },
    vision: {},
    panel: {images: panel.length, reused: count(panel, r => r.archived), paired: images.length, categories: freq(panel, w => w.category)},
}
for (const variant of new Set(vision.map(r => r.variant))) {
    const rows = vision.filter(r => r.variant === variant)
    const good = rows.filter(r => r.result)
    output.vision[variant] = { attempted: rows.length, valid: good.length, errors: freq(rows.filter(r => r.error), r => r.error),
        retried: count(rows, r => r.attempts.length > 1), wall_ms: times(rows.map(r => r.elapsed_ms)),
        valid_wall_ms: times(good.map(r => r.elapsed_ms)),
        tokens: times(rows.flatMap(r => r.attempts.map(a => a.eval_count)).filter(v => Number.isFinite(v))),
        vram_bytes_max: Math.max(0, ...rows.map(r => r.vision_resident_bytes ?? 0)),
        medium_unknown: count(good, r => r.result.medium === 'unknown' || r.result.visual_type === 'unknown'),
        missing_background: count(good, r => r.result.background_color === null || r.result.background?.state === 'unknown'),
        explicit_relations: good.reduce((sum, r) => sum + (r.result.relations?.length ?? 0), 0),
        subject_count_entries: good.reduce((sum, r) => sum + (r.result.subjects?.filter(s => Number.isInteger(s.count)).length ?? 0), 0),
    }
}
output.original_read_ms = times(vision.filter(r => r.variant === 'A').map(r => r.original_read_ms))
const runs = new Map(vision.map(r => [r.id + '/' + r.variant, r]))
const copyPath = path.join(root, 'confirmed-copy.ndjson')
if (fs.existsSync(copyPath)) {
    const history = fs.readFileSync(copyPath, 'utf8').split(/\r?\n/).filter(Boolean).map(JSON.parse)
    const rows = [...new Map(history.map(row => [row.id, row])).values()]
    output.confirmed_copy = { attempted: rows.length, valid: count(rows, row => row.result), wall_ms: times(rows.map(row => row.elapsed_ms)) }
    for (const row of rows) runs.set(row.id + '/text_confirmed', row)
}
output.paired_split = protocol.split_ids.flatMap(id => {
    const [d, o, c] = ['D', 'D_split_obs', 'D_split_copy'].map(v => runs.get(id + '/' + v))
    return d && o && c ? [{ id, joint_valid: !!d.result, separate_valid: !!o.result && !!c.result, joint_ms: d.elapsed_ms,
        separate_ms: o.elapsed_ms + c.elapsed_ms }] : []
})
output.hint_contamination = vision.filter(r => r.variant === 'B_false_hint').map(r => ({id: r.id,
    mentions_fake_objects: /giraffe|submarine|подводн|жираф/iu.test(JSON.stringify(r.result ?? {}))}))
write('audit-summary.json', JSON.stringify(output, null, 2) + '\n')

const e = value => String(value ?? '').replace(/[&<>"']/g, char => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
})[char])
const page = (title, body) => '<!DOCTYPE html><html lang="ru"><meta charset="utf-8">'
    + '<meta name="viewport" content="width=device-width, initial-scale=1"><title>' + e(title) + '</title>'
    + '<style>body{max-width:1180px;margin:2rem auto;padding:0 1rem;font:16px/1.55 system-ui;color:#222}'
    + 'article{border-top:1px solid #bbb;padding:1.3rem 0}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(275px,1fr));gap:1.2rem}'
    + 'img{max-width:100%;max-height:400px;object-fit:contain}pre{white-space:pre-wrap;overflow-wrap:anywhere;font:inherit}'
    + 'a{color:#124879}summary{cursor:pointer}</style><h1>' + e(title) + '</h1>' + body + '</html>'
const original = work => '<a href="' + e(work.file) + '"><img loading="lazy" src="' + e(work.file) + '" alt="Оригинал №' + work.id + '"></a>'
const copy = result => result ? '<p><b>' + e(result.title_ru) + '</b><br>' + e(result.description_ru)
    + '</p><p lang="en"><b>' + e(result.title_en) + '</b><br>' + e(result.description_en) + '</p>'
    : '<p>Валидный черновик отсутствует.</p>'
const captionRows = images.map(work => {
    const united = runs.get(work.id + '/D')?.result?.copy
    const text = runs.get(work.id + '/text_copy')?.result
    const confirmed = runs.get(work.id + '/text_confirmed')?.result
    const [ru, en] = copyCorrections[work.id] ?? reference.examples[work.id] ?? []
    const source = work.provenance ?? {}
    const attribution = [source.creator_name, source.original_date, source.original_medium, source.source, source.license,
        source.attribution_text].filter(Boolean).map(e).join(' · ')
    return '<article id="work-' + work.id + '"><h2>№' + work.id + ' · ' + e(work.title) + '</h2><div class="grid"><div>'
        + original(work) + '<details><summary>Исходное описание</summary><pre>' + e(work.description) + '</pre></details><p>'
        + attribution + '</p></div><div><h3>Предлагаемая публикация</h3><p><b>' + e(work.title) + '</b></p><p>' + e(ru)
        + '</p><p lang="en">' + e(en) + '</p><details><summary>Черновик Vision</summary>' + copy(united)
        + '</details><details><summary>Черновик Qwen3 по визуально проверенным наблюдениям</summary>' + copy(confirmed)
        + '</details><details><summary>Контроль Qwen3 по сохранённому V1</summary>' + copy(text) + '</details></div></div></article>'
})
write('presentation.html', page('Исходные и предлагаемые публикации',
    '<p>20 пар с оригиналами. Основное предложение сверено визуально на development-панели. Модельные варианты раскрываются отдельно. '
    + 'Оригинальный заголовок и атрибуция сохранены в карточке.</p>' + captionRows.join('')))
write('review.html', page('Панель оригиналов для визуальной оценки',
    '<p>87 публичных изображений. Отметьте главные и второстепенные объекты, действие и принадлежность признака, цвет объекта и фона, '
    + 'количество и направление связи. Формат, жанр и техника оцениваются отдельно. Для сомнительных деталей используйте «неопределимо».</p>'
    + '<div class="grid">' + panel.map(work => '<article><h2>№' + work.id + '</h2>' + original(work) + '</article>').join('') + '</div>'))
console.log(JSON.stringify({panel: output.panel, vision: output.vision}, null, 2))
