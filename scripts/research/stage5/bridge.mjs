import { execFileSync } from 'node:child_process'
import { readFileSync, mkdirSync, writeFileSync, renameSync } from 'node:fs'
import { createHash } from 'node:crypto'

export const root = 'research-review/stage5'
export const digest = data => createHash('sha256').update(typeof data === 'string' ? data : JSON.stringify(data)).digest('hex')
export const read = path => JSON.parse(readFileSync(path, 'utf8'))
export function save(path, data) {
    writeFileSync(path + '.tmp', JSON.stringify(data) + '\n', { mode: 0o600 })
    renameSync(path + '.tmp', path)
}
export function git(...args) {
    return execFileSync('git', args, { encoding: 'utf8', maxBuffer: 4 << 20 }).trim()
}
export function directory(path) {
    mkdirSync(path, { recursive: true, mode: 0o700 })
}

// Load the checkout into a single CLI process even if the running container predates this checkout.
// No files are installed in the application container. Never print private output in errors.
export function catalog(code, params = {}, baseline = false) {
    const files = ['Models/Artwork', ...[
        'Search/MetadataLexicalSearch', 'Search/AssistantAttributeRetrieval','Search/HybridSearchService',
        'Search/AssistantCatalogSearch','Search/AssistantDialogue','Search/AssistantIntentRouter','Search/AssistantSearchTopic',
        'AiService/AssistantAdaptiveUnderstanding','Search/CollectionCandidatePool','Search/CollectionCriteria',
        'Search/ProposalRanking','Search/AssistantArtworkSearch','Search/VisualScope','Search/AssistantConstraintEvidence',
        'Search/AssistantConstraintTerms','AiService/AssistantRagContext','AiService/ArtworkIndexingService',
        'Search/ArtworkEvidence','AiService/AssistantQueryRules',
    ].map(f => 'Services/' + f)]
    const source = files.map(f => {
        const file = 'app/' + f + '.php'
        return (baseline ? git('show', '2542e6b:' + file) : readFileSync(file, 'utf8')).slice(5)
    }).join('\n').replace('class Artwork extends', "require 'vendor/autoload.php'; class Artwork extends")
    const input = `<?php
${source}
namespace App\\Services\\Search;
$app = require 'bootstrap/app.php';
$app->make(\\Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
if (\\DB::getDriverName() !== 'mysql') exit(2);
\\DB::statement('START TRANSACTION READ ONLY');
$user = new \\App\\Models\\User;
$user->id = 0;
$input = json_decode(base64_decode('${Buffer.from(JSON.stringify(params)).toString('base64')}'), true, flags: JSON_THROW_ON_ERROR);
try {
    ${code}
    echo json_encode($out, JSON_THROW_ON_ERROR);
} finally {
    \\DB::statement('ROLLBACK');
}`
    try {
        return JSON.parse(execFileSync('docker', ['exec', '-i', process.env.RESEARCH_APP || 'library-stroll-docker-app-1',
            'php', '-d', 'memory_limit=512M'], { input, encoding: 'utf8', maxBuffer: 64 << 20, stdio: 'pipe' }))
    } catch (err) {
        const message = String(err.stdout || err.stderr || '').match(/(?:Fatal error|Parse error|Uncaught)[: ]+([\w\\ ]{1,90})/)
        throw Error('Read-only catalog task failed. ' + (message?.[1] || err.status || 'Check the application and service logs.'))
    }
}
