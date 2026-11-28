import assert from 'node:assert/strict';
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { jsonBytes, loadStudy, loadUnified, sha256, stageRoot, studies, textKey } from './unified-data.mjs';

const version = 1;
const seed = '541030024';
const sampleFile = new URL('./reduced-sample.json', import.meta.url);
const checksumFile = new URL('./reduced-sample.sha256', import.meta.url);
const independent = studies.filter(study => study.cohort === 'independent');
const languages = ['ru', 'en'];
const strata = ['quantity', 'background', 'exclusion', 'object_or_attribute', 'composition', 'form_or_broad'];
const rules = {
    unit: 'One distinct independent query per study × language × stratum',
    colbert: {
        quantity: ['quantity'], background: ['background'], exclusion: ['negative'],
        object_or_attribute: ['object', 'attribute'], composition: ['complex', 'scene'],
        form_or_broad: ['style', 'wide', 'none'],
    },
    constraints: [
        'Any object count',
        'Any background_color condition',
        'Any excluded or preferred_excluded condition',
        'Any object color or attribute condition',
        'Any relation/scene condition or multiple named objects',
        'Remaining format/style/broad queries',
    ],
    draw: 'Within each stratum choose the smallest SHA-256 of JSON [seed, study ID, language, stratum, query ID]. Break a hash tie by query ID.',
    pool: 'Deduplicate the union of each selected query’s frozen top 5 across all applicable strategies, including oracle and e2e modes where recorded.',
};

function constraintStratum(oracle) {
    const has = (...kinds) => oracle.conditions.some(condition => kinds.includes(condition.kind));
    if (oracle.objects.some(object => object.count)) return 'quantity';
    if (has('background_color')) return 'background';
    if (oracle.conditions.some(condition => ['excluded', 'preferred_excluded'].includes(condition.mode))) return 'exclusion';
    if (has('color', 'attribute')) return 'object_or_attribute';
    if (has('relation', 'scene') || oracle.objects.length > 1) return 'composition';
    return 'form_or_broad';
}

function queryCandidates(study) {
    const file = new URL(study.family === 'colbert' ? '../assistant-colbert-cases.json' : '../assistant-constraint-cases.json', import.meta.url);
    const bytes = readFileSync(file);
    const candidates = JSON.parse(bytes).evaluation.map(row => {
        if (study.family === 'constraints') return { id: row.id, lang: row.language, text: row.query, stratum: constraintStratum(row.oracle) };
        const [id, lang, category, text] = row;
        const stratum = strata.find(name => rules.colbert[name].includes(category));
        assert(stratum, 'Unexpected frozen ColBERT category');
        return { id, lang, text, stratum };
    });
    return { candidates, cases_sha256: sha256(bytes) };
}

const compare = (a, b) => a < b ? -1 : a > b ? 1 : 0;

export function buildReducedSample(dataset, root = stageRoot) {
    const catalogs = dataset.provenance().catalogs;
    const ids = new Set();
    const selected = [];
    const source = {};
    const groups = new Set();
    for (const study of independent) {
        const ranking = loadStudy(root, study);
        const catalog = catalogs.find(item => item.id === study.id);
        const { candidates, cases_sha256 } = queryCandidates(study);
        assert.equal(ranking.rank_sha256, catalog.rank_sha256);
        assert.equal(ranking.queue_sha256, catalog.queue_sha256);
        assert.deepEqual(new Set(candidates.map(row => row.id)), new Set(ranking.queries.keys()));
        source[study.id] = { cases_sha256, rank_sha256: ranking.rank_sha256, query_count: candidates.length };
        const priority = row => sha256(JSON.stringify([seed, study.id, row.lang, row.stratum, row.id]));
        for (const lang of languages) {
            for (const stratum of strata) {
                const eligible = candidates.filter(row => row.lang === lang && row.stratum === stratum)
                    .sort((left, right) => compare(priority(left), priority(right)) || compare(left.id, right.id));
                assert(eligible.length > 0, 'Empty stratum: ' + study.id + '/' + lang + '/' + stratum);
                const choice = eligible[0];
                const { query, methods } = ranking.queries.get(choice.id);
                const mapping = catalog.queries[choice.id];
                assert.equal(choice.text, query.text);
                assert.equal(choice.lang, query.lang);
                assert.equal(mapping.group_id, sha256(textKey(query)));
                assert(!groups.has(mapping.group_id), 'Selected query is not independent of the other chosen queries');
                groups.add(mapping.group_id);
                const top5 = new Set(Object.values(methods).flatMap(order => order.slice(0, 5)));
                for (const artworkId of top5) {
                    const pairId = mapping.artwork_to_pair[artworkId];
                    assert(pairId, 'Missing top-5 pair');
                    ids.add(pairId);
                }
                selected.push({ study: study.id, query_id: choice.id, lang, stratum,
                    text: query.text, criterion: query.criterion, group_id: mapping.group_id,
                    eligible_queries: eligible.length, strategy_count: Object.keys(methods).length, unique_pairs: top5.size });
            }
        }
    }
    const pairs = dataset.queues.relevance.pairs.filter(pair => ids.has(pair.pair_id));
    assert.equal(pairs.length, ids.size);
    assert(pairs.every(pair => pair.priority === 'P1' && groups.has(pair.group_id)));
    assert.equal(selected.length, 24);
    return { schema_version: version, seed, rules, source,
        relevance_queue_sha256: dataset.queues.relevance.fingerprint,
        provenance_sha256: dataset.manifest.provenance_sha256,
        max_rank: 5, queries: selected, pair_ids: pairs.map(pair => pair.pair_id) };
}

export function loadReducedReview(dataset, file = sampleFile, checksum = checksumFile) {
    const bytes = readFileSync(file);
    const fingerprint = sha256(bytes);
    assert.equal(fingerprint, readFileSync(checksum, 'utf8').trim(), 'Reduced sample checksum differs');
    const sample = JSON.parse(bytes);
    assert.equal(sample.schema_version, version);
    assert.equal(sample.relevance_queue_sha256, dataset.queues.relevance.fingerprint);
    assert.equal(sample.provenance_sha256, dataset.manifest.provenance_sha256);
    assert.equal(sample.max_rank, 5);
    assert.equal(sample.queries.length, 24);
    const groups = new Set(sample.queries.map(row => row.group_id));
    assert.equal(groups.size, 24);
    for (const study of independent) {
        for (const lang of languages) {
            assert.deepEqual(sample.queries.filter(row => row.study === study.id && row.lang === lang).map(row => row.stratum), strata);
        }
    }
    const ids = new Set(sample.pair_ids);
    const pairs = dataset.queues.relevance.pairs.filter(pair => ids.has(pair.pair_id));
    assert.deepEqual(pairs.map(pair => pair.pair_id), sample.pair_ids, 'Reduced review must preserve blind full-queue order');
    assert(pairs.every(pair => pair.priority === 'P1' && groups.has(pair.group_id)));
    for (const query of sample.queries) {
        assert.equal(pairs.filter(pair => pair.group_id === query.group_id).length, query.unique_pairs);
    }
    return { sample, queue: { kind: 'reduced', fingerprint, pairs, queryCount: sample.queries.length } };
}

if (process.argv[1] && resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    const sample = buildReducedSample(loadUnified());
    const bytes = jsonBytes(sample);
    const fingerprint = sha256(bytes);
    const outputs = [[sampleFile, bytes], [checksumFile, fingerprint + '\n']];
    for (const [file, content] of outputs) {
        if (existsSync(file)) assert.equal(sha256(readFileSync(file)), sha256(content), 'Refusing to overwrite the frozen draw');
    }
    for (const [file, content] of outputs) {
        if (!existsSync(file)) writeFileSync(file, content, { flag: 'wx' });
    }
    console.log(JSON.stringify({ seed, queries: sample.queries.length, pairs: sample.pair_ids.length, sha256: fingerprint }));
}
