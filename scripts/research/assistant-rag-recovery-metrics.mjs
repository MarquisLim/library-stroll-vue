import assert from 'node:assert/strict';
import { readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { jsonBytes, readJson, sha256, stageRoot } from './relevance-review/unified-data.mjs';

const directory = process.argv[2] ?? join(stageRoot, '5.4-2b-r');
const confirmTen = process.argv[3] === 'confirm10';
const historical = join(stageRoot, '5.4-2b');
const read = name => readJson(join(directory, name + '.json'));
const write = (name, data) => writeFileSync(join(directory, name + '.json'), jsonBytes(data), { flag: 'wx' });
const hash = path => sha256(readFileSync(path));
const frozen = read('frozen-inputs');
const fingerprint = hash(join(directory, 'frozen-inputs.json'));
const previousInputs = readJson(join(historical, 'frozen-inputs.json'));
const previous = readJson(join(historical, 'guarded', 'metrics.json'));
const gradeNames = ['full', 'partial', 'irrelevant', 'uncertain', 'unjudged'];
const visual = new Set(['f3', 'f4', 'f5', 'f6', 'f8', 'f9', 'f10', 'f11']);
const english = /^(Partial match\. )?(Artwork title:|The artwork description says:|The AI analysis describes:|Themes reported|Objects reported|Tags from|Styles reported|Palette from|The public credit)/;
const sum = values => values.reduce((total, value) => total + value, 0);
const count = (items, predicate) => items.filter(predicate).length;
const histogram = (items, keys) => Object.fromEntries(keys.map(key => [key, count(items, item => item === key)]));
const ref = row => `${row.source_ref}:${row.fact_ref}`;
const confirmed = (id, grades) => ['full', 'partial'].includes(grades[id]);
const depth = { A: 5, B: 5, C5: 5, C10: 10, C20: 20 };

assert.equal(frozen.protocol_sha256, hash(new URL('./assistant-rag-recovery-cases.json', import.meta.url)));
assert.equal(frozen.historical_sha256, hash(join(historical, 'frozen-inputs.json')));
assert.equal(frozen.historical_sha256, previous.frozen_sha256);
assert.equal(frozen.queries.length, 52);

function analyze(input, mode, run, grades) {
    const trace = run.diagnostics;
    const rag = trace.rag;
    const ids = trace.candidates.filter(row => row.retrieved).sort((a, b) => a.hybrid_rank - b.hybrid_rank).map(row => row.artwork_id);
    assert.deepEqual(ids, input.ids);
    assert(rag.context_bytes <= 1400);
    if (rag.composer_usage?.context_bytes !== undefined) assert.equal(rag.context_bytes, rag.composer_usage.context_bytes);
    assert(trace.configuration.models.dense === 'qwen3-embedding:0.6b');
    if (trace.configuration.models.composer) assert.equal(trace.configuration.models.composer, 'qwen3:8b');
    const sent = new Map(rag.facts.map(row => [ref(row), row]));
    const verified = new Map((rag.confirmed_claims ?? []).map(row => [ref(row), row]));
    const idsBySource = new Map(run.sources.map(row => [row.source_ref, row.artwork_id]));
    const cards = run.sources.map(row => ({ id: row.artwork_id, rank: ids.indexOf(row.artwork_id) + 1,
        grade: grades[row.artwork_id] ?? 'unjudged' }));
    const cited = run.status === 'ok' ? cards : [];
    const checked = run.answer.map(line => sent.get(ref(line))?.artwork_id === idsBySource.get(line.source_ref)
        && verified.get(ref(line))?.artwork_id === idsBySource.get(line.source_ref) && idsBySource.has(line.source_ref));
    const asserted = run.answer.filter(row => row.match === 'supported').map(row => grades[idsBySource.get(row.source_ref)] ?? 'unjudged');
    const presented = new Set(rag.facts.map(row => row.artwork_id));
    const chosen = new Set(cited.map(row => row.id));
    const eligible = ids.slice(0, depth[mode]).filter(id => confirmed(id, grades));
    const eligible20 = ids.filter(id => confirmed(id, grades));
    const eligibleSent = eligible.filter(id => presented.has(id));
    const wrappers = run.answer.filter(line => line.fact_ref !== 'f7');
    return { status: run.status, presented: presented.size, sent: rag.facts.length, sent_visual: count(rag.facts, row => visual.has(row.fact_ref)),
        selected: rag.selected.length, selected_visual: count(rag.selected, row => visual.has(row.fact_ref)),
        valid_refs: count(checked, Boolean), invalid_refs: count(checked, result => !result),
        candidates_known: Object.keys(grades).length, cards: cited, fallback_cards: run.status === 'search_fallback' ? cards : [],
        other_unverified_cards: run.status === 'insufficient_evidence' ? cards : [],
        known_relevant_window: eligible.length, known_relevant_retrieval: eligible20.length, known_relevant_packed: eligibleSent.length,
        known_relevant_not_packed: count(eligible, id => !presented.has(id)),
        known_relevant_lost_selection: run.status === 'search_fallback' ? null : count(eligibleSent, id => !chosen.has(id)),
        known_relevant_cited: count(eligible20, id => chosen.has(id)),
        known_full_lifted: cited.filter(row => row.rank > 5 && row.grade === 'full').map(row => row.id),
        refusal_with_known_full_in_window: run.status === 'insufficient_evidence' && eligible.some(id => grades[id] === 'full'),
        asserted: histogram(asserted, gradeNames),
        wrapper_ok: wrappers.length ? wrappers.every(line => english.test(line.text) === (input.language === 'en')) : null,
        context_bytes: rag.context_bytes, prompt_tokens: rag.composer_usage?.prompt_tokens ?? null,
        output_tokens: rag.composer_usage?.output_tokens ?? null, composer_ms: trace.stages.composer?.ms ?? null,
        response_ms: run.response_ms, composer_calls: trace.llm_calls.composer,
        dense_calls: Number(trace.stages.dense !== null), fallback_reason: rag.fallback_reason ?? null };
}

const rows = frozen.queries.map((input, index) => {
    const raw = read('run-' + input.id);
    assert.equal(raw.frozen_sha256, fingerprint);
    assert.deepEqual(raw.results.A.diagnostics.rag.facts, raw.results.B.diagnostics.rag.facts);
    let grades = {};
    if (input.cohort !== 'new') {
        const prior = previousInputs.queries[index];
        assert.equal(prior.id, input.id);
        assert.equal(prior.query, input.query);
        assert.equal(prior.criterion, input.criterion);
        assert.deepEqual(prior.ids, input.ids);
        assert.deepEqual(Object.fromEntries(Object.entries(prior.images).map(([id, image]) => [id, image.original])), input.images);
        grades = previous.rows[index].known_candidate_grades;
    }
    let modes = raw.results;
    if (confirmTen && !frozen.depth_sample.includes(input.id)) {
        const confirmation = read('confirm-' + input.id);
        assert.equal(confirmation.frozen_sha256, fingerprint);
        assert.deepEqual(Object.keys(confirmation.results), ['C10']);
        modes = { ...modes, ...confirmation.results };
    }
    return { id: input.id, query: input.query, cohort: input.cohort, language: input.language,
        results: Object.fromEntries(Object.entries(modes).map(([mode, run]) => [mode, analyze(input, mode, run, grades)])) };
});

const stat = values => {
    const numbers = values.filter(Number.isFinite).sort((a, b) => a - b);
    const q = p => {
        const i = (numbers.length - 1) * p;
        return numbers.length ? numbers[Math.floor(i)] + (i % 1) * (numbers[Math.ceil(i)] - numbers[Math.floor(i)]) : null;
    };
    return { n: numbers.length, p50: q(0.5), p95: q(0.95) };
};
function summarize(group, mode) {
    const data = group.map(row => row.results[mode]);
    const totals = names => Object.fromEntries(names.map(key => [key, sum(data.map(row => row[key] ?? 0))]));
    const cards = key => histogram(data.flatMap(row => row[key].map(card => card.grade)), gradeNames);
    return { queries: group.length, status: histogram(data.map(row => row.status), ['ok', 'insufficient_evidence', 'search_fallback', 'no_results']),
        cited_cards: cards('cards'), fallback_cards: cards('fallback_cards'), other_unverified_cards: cards('other_unverified_cards'),
        queries_with_known_full: count(data, row => row.cards.some(card => card.grade === 'full')),
        full_lifted: sum(data.map(row => row.known_full_lifted.length)),
        known_full_lifted_by_query: group.filter(row => row.results[mode].known_full_lifted.length).map(row => [row.id, row.results[mode].known_full_lifted]),
        asserted_grade: Object.fromEntries(gradeNames.map(grade => [grade, sum(data.map(row => row.asserted[grade]))])),
        insufficient_with_known_full: count(data, row => row.refusal_with_known_full_in_window),
        wrappers_in_query_language: count(data, row => row.wrapper_ok === true), wrappers_evaluable: count(data, row => row.wrapper_ok !== null),
        ...totals(['presented', 'sent', 'sent_visual', 'selected', 'selected_visual', 'valid_refs', 'invalid_refs', 'candidates_known',
            'known_relevant_window', 'known_relevant_retrieval', 'known_relevant_packed', 'known_relevant_not_packed',
            'known_relevant_lost_selection', 'known_relevant_cited', 'composer_calls', 'dense_calls']),
        unknown_composer_calls: count(data, row => row.composer_calls === null),
        fallback_reason: histogram(data.map(row => row.fallback_reason), [...new Set(data.map(row => row.fallback_reason).filter(Boolean))]),
        ...Object.fromEntries(['context_bytes', 'prompt_tokens', 'output_tokens', 'composer_ms', 'response_ms']
            .map(key => [key, stat(data.map(row => row[key]))])) };
}

const groups = {};
for (const [name, group] of Object.entries({ historic44: rows.filter(row => row.cohort !== 'new'),
    regression_2a: rows.filter(row => row.cohort === 'regression'), independent_2b: rows.filter(row => row.cohort === 'evaluation'),
    new8: rows.filter(row => row.cohort === 'new'), ru: rows.filter(row => row.language === 'ru'), en: rows.filter(row => row.language === 'en'),
    depth12: rows.filter(row => frozen.depth_sample.includes(row.id)),
    ...(confirmTen ? { confirm40: rows.filter(row => !frozen.depth_sample.includes(row.id)),
        confirm_historic32: rows.filter(row => row.cohort !== 'new' && !frozen.depth_sample.includes(row.id)) } : {}) })) {
    const modes = name === 'depth12' ? ['A', 'B', 'C5', 'C10', 'C20'] : ['A', 'B', ...(confirmTen ? ['C10'] : []), 'C20'];
    groups[name] = Object.fromEntries(modes.map(mode => [mode, summarize(group, mode)]));
}
write(confirmTen ? 'metrics-confirm10' : 'metrics', { frozen_sha256: fingerprint, groups, historical_evidence: ['B', 'C'].map(mode =>
    ({ mode, ...previous.groups.all[mode] })), rows });

const poolIds = ['P04', 'P13', 'R03', 'E02', 'N05', 'N07'];
const tasks = [];
const key = {};
for (const id of poolIds) {
    const input = frozen.queries.find(row => row.id === id);
    const run = read('run-' + id);
    for (const mode of ['A', 'B', confirmTen ? 'C10' : 'C20']) {
        const result = run.results[mode] ?? read('confirm-' + id).results[mode];
        const review_id = sha256(JSON.stringify(['5.4-2b-r', id, mode, result.answer, result.sources])).slice(0, 16);
        key[review_id] = { id, mode };
        const cited = new Set(result.answer.map(ref));
        const aliases = new Map(result.sources.map((source, index) => [source.source_ref, `c${index + 1}`]));
        const hideRank = row => ({ ...row, source_ref: aliases.get(row.source_ref) });
        const evidence = result.diagnostics.rag.facts.filter(fact => cited.has(ref(fact)))
            .map(({ artwork_id, ...fact }) => hideRank(fact));
        tasks.push({ review_id, query: input.query, criterion: input.criterion, language: input.language, status: result.status,
            answer: result.answer.map(hideRank), cards: result.sources.map(hideRank), evidence });
    }
}
tasks.sort((a, b) => a.review_id.localeCompare(b.review_id));
write(confirmTen ? 'review-pool-confirm10' : 'review-pool', { rules: 'Judge whether each citation addresses the subject and which details it proves. Record relevant, partial, irrelevant, or uncertain per card. Judge completeness and language separately. Search fallback is unverified. No ratings are prefilled.', tasks });
write(confirmTen ? 'review-key-confirm10' : 'review-key', { frozen_sha256: fingerprint, source: 'analyst-only', key });
