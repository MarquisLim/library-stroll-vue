[CmdletBinding()]
param(
    [string]$R1 = 'storage/app/ai-stage-05-04/5.4-2c-r1',
    [string]$R2C1 = 'storage/app/ai-stage-05-04/5.4-2c-r2c-1',
    [Parameter(Mandatory)][string]$Output,
    [ValidateSet('Retrieve','Answers','Http','Pool','Metrics','FusionHttp','Fusion','FusionWire','VisionR3A','TypedR3B')][string]$Phase = 'Retrieve',
    [string]$FusionBaseline = 'storage/app/ai-stage-05-04/5.4-2c-r2c-2',
    [string]$FusionEvidence = 'storage/app/ai-stage-05-04/5.4-2c-r2c-2r'
)

$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path.Replace('\', '/')
$destination = [IO.Path]::GetFullPath($Output).Replace('\', '/')
$compose = @('compose', '--env-file', 'docker/.env', 'run', '--pull', 'never', '--no-deps', '-e', 'AI_ASSISTANT_PRESET=', '--rm')
$sidecar = "assistant-attribute-$PID"
$startedSidecar = $false
$outputs = @{ Retrieve = 'retrieval'; Answers = 'answers'; Http = 'http'; FusionHttp = 'http'; Fusion = 'factors'; FusionWire = 'wire'; VisionR3A = 'wire'; TypedR3B = 'wire' }
$script = @{ Retrieve = 'assistant-attribute-retrieval.php'; Answers = 'assistant-attribute-answers.php'; Http = 'assistant-attribute-http.php';
    FusionHttp = 'assistant-attribute-http.php'; Fusion = 'assistant-fusion-benchmark.php'; FusionWire = 'assistant-fusion-wire.php';
    VisionR3A = 'assistant-fusion-wire.php'; TypedR3B = 'assistant-fusion-wire.php' }[$Phase]

Push-Location $root
try {
    if ($Phase -eq 'Pool') {
        node scripts/research/assistant-attribute-pool.mjs $destination
        if ($LASTEXITCODE -ne 0) { throw 'Could not create the blind queue.' }
        $pool = @('-T', '-v', "${root}/scripts/research:/audit:ro", '-v', "${destination}/visual:/visual",
            '-v', "${root}/app:/var/www/html/app:ro", '-v', "${root}/config:/var/www/html/config:ro",
            '-e', 'APP_CONFIG_CACHE=/tmp/attribute-config.php', 'app', 'php', '/audit/assistant-attribute-pool.php')
        docker @compose @pool | Set-Content -Encoding utf8 "$destination/visual/export.json"
        if ($LASTEXITCODE -ne 0) { throw 'Could not verify and render the original images.' }
        return
    }
    if ($Phase -eq 'Metrics') {
        node scripts/research/assistant-attribute-metrics.mjs $destination
        if ($LASTEXITCODE -ne 0) { throw 'Could not calculate pooled metrics.' }
        return
    }
    if ($Phase -eq 'Retrieve') {
        if (Test-Path -LiteralPath $destination) { throw 'Choose a new output directory.' }
        New-Item -ItemType Directory -Path $destination | Out-Null
        node scripts/research/assistant-attribute-freeze.mjs $R1 $R2C1 $destination
        if ($LASTEXITCODE -ne 0) { throw 'Frozen input verification failed.' }
    }
    $target = "$destination/$($outputs[$Phase]).ndjson"
    if (Test-Path -LiteralPath $target) { throw 'This phase already has an output.' }
    $ai = @('-d', '--name', $sidecar, '-e', 'AI_ASSISTANT_ENABLED=true', '-e', 'AI_ASSISTANT_RAG_ENABLED=true',
        '-e', 'AI_ASSISTANT_QUERY_UNDERSTANDING_ENABLED=true', '-e', 'AI_ASSISTANT_QUERY_RECOVERY_ENABLED=true',
        '-e', 'AI_ASSISTANT_RAG_SEMANTIC_QUALIFICATION_ENABLED=true',
        '-e', 'PYTHONPATH=/service', '-v', "${root}/ai-service/app:/service/app:ro",
        '-v', "${root}/scripts/research:/audit:ro", 'ai-api', 'python', '-B', '/audit/assistant-attribute-ai-probe.py')
    docker @compose @ai | Out-Null
    if ($LASTEXITCODE -ne 0) { throw 'The isolated AI service could not start.' }
    $startedSidecar = $true
    $verify = @'
import hashlib, json, sys, time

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
tags = httpx.get(settings.ollama_base_url + '/api/tags', timeout=8).raise_for_status().json()['models']
models = dict((row['name'], row['digest']) for row in tags)
digests = {role: models[getattr(settings, f'ollama_{role}_model')] for role in ('chat','embedding','vision')}
if list(digests.values()) != sys.argv[1:]:
    sys.exit('The Ollama digests differ from the frozen run')
offset = None
points = []
headers = {'api-key': settings.qdrant_api_key} if settings.qdrant_api_key else {}
with httpx.Client(base_url=settings.qdrant_url, headers=headers, timeout=10) as client:
    while True:
        payload = {'limit': 100, 'with_payload': True, 'with_vector': True}
        if offset is not None:
            payload['offset'] = offset
        result = client.post(f'/collections/{settings.qdrant_collection}/points/scroll', json=payload).raise_for_status().json()['result']
        points.extend(result['points'])
        offset = result['next_page_offset']
        if offset is None:
            break
encoded = json.dumps(sorted(points, key=lambda point: str(point['id'])), sort_keys=True, separators=(',', ':')).encode()
print(json.dumps({'models': digests, 'points': len(points), 'qdrant_sha256': hashlib.sha256(encoded).hexdigest()}))
'@
    $fusionPhase = $Phase -in @('Fusion','FusionHttp','FusionWire','VisionR3A','TypedR3B')
    $frozen = if ($fusionPhase) { (Resolve-Path $FusionBaseline).Path.Replace('\', '/') } else { $destination }
    $digest = (Get-Content -Raw "$frozen/inputs.json" | ConvertFrom-Json).digests
    $before = $verify | docker exec -i $sidecar python - $digest.chat $digest.embedding $digest.vision
    if ($LASTEXITCODE -ne 0) { throw 'Model or index verification failed.' }
    $before | Set-Content -Encoding utf8 "$destination/$($outputs[$Phase])-integrity-before.json"
    $prior = (Resolve-Path $R2C1).Path.Replace('\', '/')
    $extra = @()
    if ($fusionPhase) {
        $archive = (Resolve-Path $R1).Path.Replace('\', '/')
        $evidence = (Resolve-Path $FusionEvidence).Path.Replace('\', '/')
        $extra = @('-v', "${archive}:/r1:ro", '-v', "${evidence}:/r2c2r:ro")
    }
    if ($Phase -eq 'TypedR3B') { $extra += @('-v', "${destination}:/study:ro") }
    $php = @('-T', '-v', "${root}/scripts/research:/audit:ro", '-v', "${frozen}:/data:ro", '-v', "${prior}:/r2c1:ro",
        '-v', "${root}/app:/var/www/html/app:ro", '-v', "${root}/config:/var/www/html/config:ro",
        '-v', "${root}/routes:/var/www/html/routes:ro", '-e', "AI_SERVICE_URL=http://${sidecar}:8001",
        '-e', 'APP_CONFIG_CACHE=/tmp/attribute-config.php', '-e', 'CACHE_STORE=array', '-e', 'SESSION_DRIVER=array') + $extra + @('app', 'php')
    if ($Phase -eq 'FusionHttp') {
        foreach ($profile in @('A','B','C','C_D2')) {
            docker @compose @php "/audit/$script" "--fusion=$profile" | Add-Content -Encoding utf8 $target
            if ($LASTEXITCODE -ne 0) { throw "HTTP profile $profile did not complete." }
        }
    } else {
        $studyArgs = @()
        if ($Phase -eq 'VisionR3A') { $studyArgs += '--vision-r3a' }
        if ($Phase -eq 'TypedR3B') { $studyArgs += '--typed-r3b' }
        docker @compose @php "/audit/$script" @studyArgs | Set-Content -Encoding utf8 $target
        if ($LASTEXITCODE -ne 0) { throw 'The research phase did not complete.' }
    }
    $last = Get-Content -LiteralPath $target -Tail 1 | ConvertFrom-Json
    if ($last.kind -ne 'completed' -or ($Phase -eq 'VisionR3A' -and $last.cases -ne 32) -or ($Phase -eq 'TypedR3B' -and $last.cases -ne 48)) {
        throw 'The research phase did not emit the expected completion marker.'
    }
    $after = $verify | docker exec -i $sidecar python - $digest.chat $digest.embedding $digest.vision
    if ($LASTEXITCODE -ne 0 -or $before -ne $after) { throw 'Models or index changed while measuring.' }
    $after | Set-Content -Encoding utf8 "$destination/$($outputs[$Phase])-integrity-after.json"
} finally {
    if ($startedSidecar) { docker stop $sidecar | Out-Null }
    Pop-Location
}
