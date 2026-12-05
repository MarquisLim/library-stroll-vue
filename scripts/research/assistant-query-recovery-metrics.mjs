import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import { readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'

const [r2a, out] = process.argv.slice(2)
if (!r2a || !out) throw Error('Pass verified R2A and R2B directories')
const read = file => readFileSync(file, 'utf8').replace(/^\uFEFF/, '')
const hash = file => createHash('sha256').update(readFileSync(file)).digest('hex')
const load = file => JSON.parse(read(file))
const frozenFile = join(r2a, 'frozen-inputs.json')
const frozen = load(frozenFile)
const rows = read(join(out, 'benchmark.ndjson')).trim().split('\n').map(line => JSON.parse(line))
assert.equal(rows[0].frozen_sha256, hash(frozenFile))
assert.equal(rows[0].parser_sha256, hash(join(out, 'parsers.ndjson')))
assert.equal(rows.at(-1).kind, 'completed')
const ratio = (numerator, denominator) => ({ numerator, denominator })
const quantile = (samples, p) => [...samples].sort((a, b) => a - b)[Math.ceil(samples.length * p) - 1]
const latency = samples => ({ n: samples.length, p50_ms: quantile(samples, .5), p95_ms: quantile(samples, .95) })
const norm = value => (value ?? '').toLowerCase().replaceAll('ё', 'е').replace(/[^\p{L}\p{N}]+/gu, ' ').trim()
const name = value => norm(value).replace(/^(a|an|the) /, '')
const text = item => {
    const normalized = name(item.text)
    if (item.kind === 'background_color') return normalized.replace(/^(on |against |на )/, '').replace(/ (background|backdrop|фон\p{L}*)$/u, '')
    if (item.kind === 'presence') return normalized.replace(/^(without|no|not|без|нет) /, '')
    return normalized
}
const mode = item => item.mode ?? 'required'
const role = item => item.role ?? 'primary'
const names = (objects, requiredRole) => objects.filter(item => role(item) === requiredRole).map(item => name(item.name)).sort().join('|')
const type = (actual, target) => actual.kind === target.kind && text(actual) === text(target)
const binding = (plan, gold, item, target) => ['target', 'other'].every(key =>
    (item[key] === undefined) === (target[key] === undefined) &&
    (item[key] === undefined || name(plan.objects[item[key] - 1].name) === name(gold.objects[target[key] - 1].name)))
const proper = (plan, gold, item, target) => type(item, target) && mode(item) === mode(target) && binding(plan, gold, item, target)
const parserScores = (cases, variant) => {
    let valid = 0, primary = 0, additional = 0, typed = 0, typeTotal = 0, bound = 0, boundTotal = 0
    let required = 0, requiredTotal = 0, ambiguities = 0, complete = 0, calls = 0, ruleCases = 0
    for (const row of cases) {
        const { gold } = row
        const result = row.results[variant]
        const plan = result.structure ?? { objects: [], conditions: [], ambiguities: [] }
        valid += Number(result.structure !== null)
        primary += Number(result.structure !== null && names(plan.objects, 'primary') === names(gold.objects, 'primary'))
        additional += Number(result.structure !== null && names(plan.objects, 'additional') === names(gold.objects, 'additional'))
        ambiguities += Number(plan.ambiguities.length > gold.ambiguities.length)
        complete += Number(result.coverage === 'complete')
        calls += result.llm_calls
        ruleCases += Number(result.method === 'rules')
        for (const condition of gold.conditions) {
            typeTotal++
            typed += Number(plan.conditions.some(item => type(item, condition)))
            const match = plan.conditions.some(item => proper(plan, gold, item, condition))
            if (condition.target !== undefined || condition.other !== undefined) {
                boundTotal++
                bound += Number(match)
            }
            if (!mode(condition).includes('preferred')) {
                requiredTotal++
                required += Number(match)
            }
        }
        for (const object of gold.objects) {
            if (mode(object).includes('preferred')) continue
            const actual = plan.objects.find(item => name(item.name) === name(object.name) && mode(item) === mode(object) && role(item) === role(object))
            requiredTotal++
            required += Number(Boolean(actual))
            if (object.count) {
                typeTotal++
                typed += Number(plan.objects.some(item => item.count?.op === object.count.op && norm(item.count.text) === norm(object.count.text)))
                requiredTotal++
                required += Number(actual?.count?.op === object.count.op && actual.count.n === object.count.n && actual.count.max === object.count.max)
            }
        }
    }
    const data = cases.map(row => row.results[variant])
    return {
        valid: ratio(valid, cases.length), primary: ratio(primary, cases.length), additional: ratio(additional, cases.length),
        condition_type: ratio(typed, typeTotal), binding: ratio(bound, boundTotal), required_coverage: ratio(required, requiredTotal),
        excess_ambiguity: ratio(ambiguities, cases.length), coverage_complete: ratio(complete, cases.length), llm_calls: calls, rule_cases: ruleCases,
        measured_model: latency(data.filter(row => row.llm_calls > 0).map(row => row.model_ms)),
        measured_rules: variant === 'C' ? latency(data.map(row => row.rules_ms)) : null,
        component_budget: latency(data.map(row => row.model_ms + row.rules_ms)),
    }
}
const profiles = ['A', 'B', 'C', 'Oracle']
const parserRows = rows.filter(row => row.kind === 'parser')
const frozenRows = parserRows.filter(row => row.results.R2A)
const controls = parserRows.filter(row => !row.results.R2A)
assert.equal(parserRows.length, rows.at(-1).parser_cases)
const parser = Object.fromEntries([['frozen', frozenRows], ['new_controls', controls]].map(([cohort, cases]) =>
    [cohort, Object.fromEntries(profiles.map(profile => [profile, parserScores(cases, profile)]))]))
const qualifications = Object.fromEntries([...profiles, 'R2A'].map(profile => [profile, Object.fromEntries(
    ['canonical', 'packed', 'vision'].map(evidence => {
        const tally = { shown: 0, full: 0, irrelevant: 0, retained: 0, previousFull: 0, negative: 0, refusals: 0, unknown: 0,
            assessed: 0, fallback: 0, supported: 0, falseSupported: 0 }
        const decisions = []
        for (const test of frozen.cases) {
            const result = frozenRows.find(row => row.id === test.id).results[profile].qualification[evidence]
            const ids = result.shown.map(card => card.id)
            assert(ids.every(id => test.B.ids.includes(id)))
            const labels = ids.map(id => test.labels[id])
            tally.shown += ids.length
            tally.full += labels.filter(label => label === 'full').length
            tally.irrelevant += labels.filter(label => label === 'irrelevant').length
            tally.supported += result.shown.filter(card => card.match === 'supported').length
            tally.falseSupported += result.shown.filter(card => card.match === 'supported' && test.labels[card.id] !== 'full').length
            const previous = test.B.ids.filter(id => test.labels[id] === 'full')
            tally.previousFull += previous.length
            tally.retained += previous.filter(id => ids.includes(id)).length
            if (test.negative_window && !Object.values(test.labels).includes('unjudged')) {
                tally.negative++
                tally.refusals += Number(ids.length === 0 && ['no_confirmed_matches', 'insufficient_evidence'].includes(result.status))
            }
            tally.unknown += result.states.unknown ?? 0
            tally.assessed += Object.values(result.states).reduce((n, v) => n + v, 0)
            tally.fallback += Number(result.status === 'qualification_unavailable')
            decisions.push({ id: test.id, status: result.status, full: labels.filter(label => label === 'full').length, shown: ids.length })
        }
        const quality = {
            shown: tally.shown, full_precision: ratio(tally.full, tally.shown), retained_full: ratio(tally.retained, tally.previousFull),
            irrelevant: ratio(tally.irrelevant, tally.shown), semantic_refusals: ratio(tally.refusals, tally.negative),
            unknown: ratio(tally.unknown, tally.assessed), fallback: ratio(tally.fallback, frozenRows.length),
            supported_cards: tally.supported, partial_cards: tally.shown - tally.supported,
            false_supported: ratio(tally.falseSupported, tally.supported), by_case: decisions,
        }
        const state = row => row.results[profile].qualification[evidence]
        quality.measured_qualification = latency(frozenRows.map(row => state(row).ms))
        quality.estimated_pipeline = latency(frozenRows.map(row => {
            const entry = row.results[profile]
            return frozen.cases.find(item => item.id === row.id).B.server_ms + entry.model_ms + entry.rules_ms + state(row).ms
        }))
        return [evidence, quality]
    })
)]))
const prior = load(join(r2a, 'metrics.json')).reports.C
assert.equal(qualifications.R2A.canonical.retained_full.numerator, prior.known_full_found.numerator)
assert.equal(qualifications.R2A.canonical.irrelevant.numerator, prior.irrelevant_shown.numerator)
assert.equal(qualifications.R2A.canonical.unknown.numerator, prior.unknown.numerator)
const dialogueRows = rows.filter(row => row.kind === 'dialogue')
const dialogue = Object.fromEntries(['A', 'C'].map(profile => {
    const data = dialogueRows.filter(row => row.profile === profile)
    return [profile, { correct: ratio(data.filter(row => row.correct).length, data.length),
        llm_calls: data.reduce((n, row) => n + row.llm_calls, 0), measured_route: latency(data.map(row => row.ms)),
        failures: data.filter(row => !row.correct).map(({ id, turn, action, expected }) => ({ id, turn, action, expected })) }]
}))
writeFileSync(join(out, 'metrics.json'), JSON.stringify({ parser, qualifications, dialogue,
    verified_originals: rows[0].verified_originals, vision_expanded: frozenRows.reduce((n, row) => n + row.vision_expanded, 0) }, null, 2) + '\n')
