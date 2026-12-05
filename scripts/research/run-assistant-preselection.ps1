[CmdletBinding()]
param(
    [string]$R1 = 'storage/app/ai-stage-05-04/5.4-2c-r1',
    [string]$R2A = 'storage/app/ai-stage-05-04/5.4-2c-r2a',
    [string]$R2B = 'storage/app/ai-stage-05-04/5.4-2c-r2b',
    [Parameter(Mandatory)][string]$Output,
    [switch]$SkipHttp
)

$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path.Replace('\', '/')
$destination = [IO.Path]::GetFullPath($Output).Replace('\', '/')
if (Test-Path -LiteralPath $destination) { throw 'Choose a new output directory.' }
New-Item -ItemType Directory -Path $destination | Out-Null
$sidecar = "assistant-preselection-$PID"
$startedSidecar = $false
$compose = @('compose', '--env-file', 'docker/.env', 'run', '--pull', 'never', '--no-deps', '-e', 'AI_ASSISTANT_PRESET=', '--rm')

Push-Location $root
try {
    node scripts/research/assistant-preselection-freeze.mjs $R1 $R2A $R2B $destination
    if ($LASTEXITCODE -ne 0) { throw 'Frozen input verification failed.' }
    $ai = @('-d', '--name', $sidecar, '-e', 'AI_ASSISTANT_ENABLED=true', '-e', 'AI_ASSISTANT_RAG_ENABLED=true',
        '-e', 'AI_ASSISTANT_QUERY_UNDERSTANDING_ENABLED=true', '-e', 'AI_ASSISTANT_QUERY_RECOVERY_ENABLED=true',
        '-v', "${root}/ai-service/app:/service/app:ro", 'ai-api')
    docker @compose @ai | Out-Null
    if ($LASTEXITCODE -ne 0) { throw 'The isolated AI service could not start.' }
    $startedSidecar = $true
    $verify = @'
import json, sys, time
import httpx
from app.config import settings

for attempt in range(20):
    try:
        httpx.get('http://127.0.0.1:8001/health', timeout=1).raise_for_status()
        break
    except httpx.HTTPError:
        if attempt == 19:
            sys.exit('Isolated AI service did not start')
        time.sleep(1)
models = httpx.get(settings.ollama_base_url + '/api/tags', timeout=8).raise_for_status().json()['models']
model = next(row for row in models if row['name'] == settings.ollama_chat_model)
if model['digest'] != sys.argv[1]:
    sys.exit('The Ollama digest differs from the frozen run')
print(json.dumps({'chat_model': model['name'], 'chat_digest': model['digest']}))
'@
    $digest = (Get-Content -Raw "$destination/frozen-inputs.json" | ConvertFrom-Json).chat_digest
    $verify | docker exec -i $sidecar python - $digest | Set-Content -Encoding utf8 "$destination/models.json"
    if ($LASTEXITCODE -ne 0) { throw 'Ollama model verification failed.' }

    $php = @('-T', '-v', "${root}/scripts/research:/audit:ro", '-v', "${destination}:/data:ro",
        '-v', "${root}/app:/var/www/html/app:ro", '-v', "${root}/config:/var/www/html/config:ro",
        '-e', "AI_SERVICE_URL=http://${sidecar}:8001", '-e', 'APP_CONFIG_CACHE=/tmp/preselection-config.php',
        '-e', 'CACHE_STORE=array', '-e', 'SESSION_DRIVER=array', 'app', 'php')
    docker @compose @php /audit/assistant-preselection-benchmark.php | Set-Content -Encoding utf8 "$destination/benchmark.ndjson"
    if ($LASTEXITCODE -ne 0) { throw 'Paired evaluation failed.' }
    if (-not $SkipHttp) {
        docker @compose @php /audit/assistant-preselection-http.php | Set-Content -Encoding utf8 "$destination/http.ndjson"
        if ($LASTEXITCODE -ne 0) { throw 'The isolated HTTP timing run failed.' }
    }
    node scripts/research/assistant-preselection-metrics.mjs $destination
    if ($LASTEXITCODE -ne 0) { throw 'Could not summarize the paired comparison.' }
} finally {
    if ($startedSidecar) { docker stop $sidecar | Out-Null }
    Pop-Location
}
