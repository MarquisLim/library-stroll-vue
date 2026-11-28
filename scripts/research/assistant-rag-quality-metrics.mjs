import assert from 'node:assert/strict';
import { readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { importRatings } from './relevance-review/human-metrics.mjs';
import { loadReducedReview } from './relevance-review/reduced-sample.mjs';
import { jsonBytes, loadUnified, readJson, sha256, stageRoot } from './relevance-review/unified-data.mjs';

const output = process.argv[2] ?? join(stageRoot, '5.4-2b');
const historical = join(stageRoot, '5.4-2a');
const read = name => readJson(join(output, name + '.json'));
const write = (name, data) => writeFileSync(join(output, name + '.json'), jsonBytes(data), { flag: 'wx' });
const types = ['full', 'partial', 'irrelevant', 'uncertain', 'unjudged'];
const visual = new Set(['f3', 'f4', 'f5', 'f6', 'f8', 'f9', 'f10', 'f11']);
const variants = ['A', 'B', 'C'];
const sum = values => values.reduce((a, b) => a + b, 0);
const count = (items, predicate) => items.filter(predicate).length;
const asRatio = (numerator, denominator) => denominator ? numerator / denominator : null;
const quantiles = values => {
    const sorted = values.filter(Number.isFinite).sort((a, b) => a - b);
    const percentile = p => {
        if (sorted.length === 0) return null;
        const i = (sorted.length - 1) * p;
        return sorted[Math.floor(i)] + (i % 1) * (sorted[Math.ceil(i)] - sorted[Math.floor(i)]);
    };
    return { n: sorted.length, p50: percentile(0.5), p95: percentile(0.95) };
};

const frozen = read('frozen-inputs');
const controls = read('controls');
const digests = read('review-image-sha256');
assert.equal(controls.frozen_sha256, sha256(readFileSync(join(output, 'frozen-inputs.json'))));
assert.equal(frozen.evaluation_sha256, sha256(readFileSync(new URL('./assistant-rag-quality-cases.json', import.meta.url))));
assert.equal(frozen.historical_sha256, sha256(readFileSync(join(historical, 'controls-A.json'))));
assert.equal(frozen.queries.length, 44);
assert.equal(controls.runs.length, 44);
assert.deepEqual(frozen.queries.filter(row => row.cohort === 'evaluation').reduce((totals, row) =>
    ({ ...totals, [row.language]: (totals[row.language] ?? 0) + 1 }), {}), { ru: 12, en: 12 });

const dataset = loadUnified();
const reduced = loadReducedReview(dataset);
const provenance = dataset.provenance().catalogs;
const humanDir = join(stageRoot, '5.4-1d-3c');
const humanFile = join(humanDir, 'human-review-reduced-anna-02.json');
const humanSha = sha256(readFileSync(humanFile));
assert.equal(humanSha, readFileSync(humanFile + '.sha256', 'utf8').trim());
const human = importRatings(readJson(humanFile), reduced.queue);
const humanPairs = new Map(reduced.queue.pairs.map(pair => [pair.pair_id, pair]));
const historicalLabels = readJson(join(historical, 'review-labels.json'));

function labels(query, index) {
    if (query.cohort === 'regression') {
        assert.deepEqual(query.ids, query.historical_ids, 'Historical retrieval differs, cannot reuse image grades');
        const row = historicalLabels[index];
        return { source: '5.4-2A visual review', grades: new Map(query.ids.map(id => [id,
            types.find(key => row[key]?.includes(id)) ?? 'irrelevant'])) };
    }
    const grades = new Map();
    if (query.prior) {
        const [study, id] = query.prior.split('/');
        const selected = reduced.sample.queries.find(row => row.study === study && row.query_id === id);
        assert(selected && selected.text === query.query && selected.lang === query.language && selected.criterion === query.criterion);
        const mapping = provenance.find(row => row.id === study).queries[id].artwork_to_pair;
        for (const artwork of query.ids) {
            const pair = humanPairs.get(mapping[artwork]);
            if (pair && pair.image_sha256 === digests[artwork] && human.has(pair.pair_id)) {
                const grade = human.get(pair.pair_id);
                grades.set(artwork, grade === null ? 'uncertain' : ['irrelevant', 'partial', 'full'][grade]);
            }
        }
    }
    return { source: grades.size ? '5.4-1D-3C manual_ui, exact pair and re-encoded image hash' : null, grades };
}

const pair = row => row.source_ref + ':' + row.fact_ref;
const englishLine = /^((Partial match\. )?(Artwork title:|The artwork description says:|The AI analysis describes:|Themes reported|Objects reported|Tags from|Styles reported))/;
function analyze(query, run, grades) {
    const { rag, stages, candidates, llm_calls, configuration, errors } = run.diagnostics;
    assert.equal(run.http, 200);
    assert.deepEqual(candidates.filter(row => row.retrieved).sort((a, b) => a.hybrid_rank - b.hybrid_rank).map(row => row.artwork_id), query.ids);
    assert(rag.context_bytes <= rag.context_limit_bytes);
    if (rag.composer_usage?.context_bytes !== undefined) assert.equal(rag.context_bytes, rag.composer_usage.context_bytes);
    if (configuration.models.composer) assert.equal(configuration.models.composer, 'qwen3:8b');
    if (configuration.models.dense) assert.equal(configuration.models.dense, 'qwen3-embedding:0.6b');

    const cards = run.sources.map(row => ({ id: row.artwork_id, grade: grades.get(row.artwork_id) ?? 'unjudged', source_ref: row.source_ref }));
    const known = query.ids.filter(id => ['full', 'partial'].includes(grades.get(id)));
    const acceptableInWindow = known.filter(id => query.ids.indexOf(id) < 5);
    const selected = new Set(rag.selected.map(row => row.artwork_id));
    const sent = new Map(rag.facts.map(row => [pair(row), row]));
    const checked = new Map((rag.confirmed_claims ?? []).map(row => [pair(row), row]));
    const claimed = new Set();
    let repetitions = 0;
    let referenceErrors = 0;
    for (const citation of run.answer) {
        const key = pair(citation);
        const fact = sent.get(key);
        const source = cards.find(card => card.source_ref === citation.source_ref);
        const signature = citation.source_ref + ':' + fact?.value?.toLocaleLowerCase();
        if (claimed.has(signature)) repetitions++;
        claimed.add(signature);
        if (!source || !fact || fact.artwork_id !== source.id || checked.get(key)?.artwork_id !== source.id) referenceErrors++;
    }
    const statuses = Object.fromEntries(types.map(type => [type, count(cards, x => x.grade === type)]));
    const presented = new Set(rag.facts.map(row => row.artwork_id));
    const fromComposer = run.status === 'ok';
    return { status: run.status, evidence: rag.evidence_status, fallback: rag.fallback_reason ?? null, errors,
        sources_available: rag.available.length, presented: [...presented], selected_sources: [...selected], cards,
        card_grades: statuses, cited_card_grades: fromComposer ? statuses : null,
        visual_available: sum(rag.available.map(row => count(row.fact_refs, ref => visual.has(ref)))),
        available: sum(rag.available.map(row => row.fact_refs.length)),
        visual_sent: count(rag.facts, row => visual.has(row.fact_ref)), sent: rag.facts.length,
        visual_selected: count(rag.selected, row => visual.has(row.fact_ref)), selected: rag.selected.length,
        outside_rag_known_full: count(query.ids.slice(5), id => grades.get(id) === 'full'),
        acceptable_in_rag: acceptableInWindow.length,
        acceptable_not_packed: count(acceptableInWindow, id => !presented.has(id)),
        acceptable_sent: count(acceptableInWindow, id => presented.has(id)),
        acceptable_lost_composer: rag.composer_action !== null ? count(acceptableInWindow, id => presented.has(id) && !selected.has(id)) : null,
        checked_claims: run.answer.length - referenceErrors, reference_errors: referenceErrors, repeated_facts: repetitions,
        wrapper_language: run.answer.length === 0 ? null : run.answer.every(fact => englishLine.test(fact.text) === (query.language === 'en')),
        context_bytes: rag.context_bytes, prompt_tokens: rag.composer_usage?.prompt_tokens, output_tokens: rag.composer_usage?.output_tokens,
        composer_ms: stages.composer?.ms, response_ms: run.response_ms, composer_calls: llm_calls.composer,
        dense_calls: Number(stages.dense !== null),
    };
}

const rows = frozen.queries.map((query, index) => {
    const { id, results } = controls.runs[index];
    assert.equal(id, query.id);
    assert.deepEqual(results.A.diagnostics.rag.facts, results.B.diagnostics.rag.facts);
    const rating = labels(query, index);
    return { id, cohort: query.cohort, language: query.language, query: query.query, label_source: rating.source,
        judged_candidates: rating.grades.size, known_candidate_grades: Object.fromEntries(rating.grades),
        results: Object.fromEntries(variants.map(mode => [mode, analyze(query, results[mode], rating.grades)])) };
});

function summarize(group, mode) {
    const results = group.map(query => query.results[mode]);
    const total = key => sum(results.map(row => row[key] ?? 0));
    const grades = key => Object.fromEntries(types.map(type => [type, sum(results.map(row => row[key]?.[type] ?? 0))]));
    const modelFallbacks = results.map(row => row.fallback).filter(Boolean);
    return { queries: group.length, judged_candidates: sum(group.map(row => row.judged_candidates)),
        known_card_grades: grades('card_grades'), known_cited_card_grades: grades('cited_card_grades'),
        queries_with_known_full_card: count(results, row => row.card_grades.full > 0),
        queries_with_known_full_cited: count(results, row => row.cited_card_grades?.full > 0),
        rows_with_all_cards_judged: count(results, row => row.cards.length > 0 && !row.card_grades.unjudged && !row.card_grades.uncertain),
        cards: sum(results.map(row => row.cards.length)), selected_sources: sum(results.map(row => row.selected_sources.length)),
        presented: sum(results.map(row => row.presented.length)),
        fallback: Object.fromEntries([...new Set(modelFallbacks)].map(reason => [reason, count(modelFallbacks, x => x === reason)])),
        statuses: Object.fromEntries([...new Set(results.map(row => row.status))].map(status => [status, count(results, row => row.status === status)])),
        wrapper_language: { conforming: count(results, row => row.wrapper_language === true), evaluated: count(results, row => row.wrapper_language !== null) },
        visual_sent_share: asRatio(total('visual_sent'), total('sent')), visual_selected_share: asRatio(total('visual_selected'), total('selected')),
        known_acceptable_lost_share: asRatio(total('acceptable_lost_composer'), sum(results.filter(row => row.acceptable_lost_composer !== null).map(row => row.acceptable_sent))),
        ...Object.fromEntries(['sources_available', 'available', 'visual_available', 'sent', 'visual_sent', 'selected', 'visual_selected',
            'outside_rag_known_full', 'acceptable_in_rag', 'acceptable_not_packed', 'acceptable_sent', 'acceptable_lost_composer',
            'checked_claims', 'reference_errors', 'repeated_facts', 'composer_calls', 'dense_calls'].map(key => [key, total(key)])),
        unknown_composer_calls: count(results, row => row.composer_calls === null),
        ...Object.fromEntries(['context_bytes', 'prompt_tokens', 'output_tokens', 'composer_ms', 'response_ms']
            .map(key => [key, quantiles(results.map(row => row[key]))])),
    };
}

const groups = Object.fromEntries(['all', 'regression', 'evaluation', 'evaluation_ru', 'evaluation_en'].map(name => {
    const selected = rows.filter(row => name === 'all' || row.cohort === name || name === `${row.cohort}_${row.language}`);
    return [name, Object.fromEntries(variants.map(mode => [mode, summarize(selected, mode)]))];
}));
write('metrics', { frozen_sha256: controls.frozen_sha256, human_export_sha256: humanSha, groups, rows });

const reviewIds = ['R01', 'R02', 'R03', 'R04', 'R07', 'R12', 'E01', 'E02', 'E04', 'E06', 'E10', 'E12'];
const key = '5.4-2B-response-review-v1';
const review = [];
const joinKey = {};
for (const id of reviewIds) {
    const input = frozen.queries.find(row => row.id === id);
    const run = controls.runs.find(row => row.id === id);
    const facts = new Map();
    for (const mode of ['C', 'A']) {
        for (const fact of run.results[mode].diagnostics.rag.facts) {
            if (fact.fact_ref !== 'f7') facts.set(pair(fact), { ...fact });
        }
    }
    for (const mode of variants) {
        const response = run.results[mode];
        const reviewId = sha256(JSON.stringify([key, id, mode, response.status, response.answer, response.sources])).slice(0, 16);
        joinKey[reviewId] = { id, mode };
        review.push({ review_id: reviewId, query: input.query, language: input.language, criterion: input.criterion,
            status: response.status, answer: response.answer, cards: response.sources, available_evidence: [...facts.values()] });
    }
}
review.sort((a, b) => a.review_id.localeCompare(b.review_id));
write('response-review-pool', { schema_version: 1,
    rules: 'Rate the answer, not the image ranking. Use 0,1,2 or null for relevance, completeness, uncertainty and language. For each claim choose supported, unsupported or uncertain. Do not fill human grades from metadata or automatic judgments.',
    tasks: review });
write('response-review-key', { source: 'analyst-only', frozen_sha256: controls.frozen_sha256, by_id: joinKey });
