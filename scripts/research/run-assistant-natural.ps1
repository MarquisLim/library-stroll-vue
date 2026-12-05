param([Parameter(Mandatory)][string]$Output)

$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path.Replace('\', '/')
$runs = "$root/storage/app/ai-stage-05-04"
$destination = [IO.Path]::GetFullPath($Output)
if (Test-Path -LiteralPath $destination) { throw 'Choose a new output directory to preserve prior results.' }
New-Item -ItemType Directory -Path $destination | Out-Null
$sidecar = 'assistant-natural-' + [guid]::NewGuid().ToString('N').Substring(0, 12)
$container = $null
Push-Location $root
try {
    $compose = @('compose', '--env-file', 'docker/.env', 'run', '--pull', 'never', '--no-deps', '-e', 'AI_ASSISTANT_PRESET=')
    $aiMount = @('-v', "${root}/ai-service/app:/service/app:ro", '-e', 'AI_ASSISTANT_ENABLED=true', '-e', 'AI_ASSISTANT_NATURAL_ENABLED=true')
    $container = docker @compose -d --name $sidecar @aiMount ai-api
    if ($LASTEXITCODE -ne 0 -or $container -notmatch '\A[a-f0-9]{64}\z') { throw 'Could not start isolated FastAPI.' }
    $mounts = @('-v', "${root}/app:/var/www/html/app:ro", '-v', "${root}/config:/var/www/html/config:ro",
        '-v', "${root}/scripts/research:/audit:ro", '-e', 'APP_CONFIG_CACHE=/tmp/assistant-natural-study.php',
        '-e', "NATURAL_STUDY_URL=http://${sidecar}:8001")
    for ($i = 0; $i -lt 20; $i++) {
        docker exec $container python -c 'import urllib.request; urllib.request.urlopen("http://127.0.0.1:8001/health", timeout=1)' 2>$null
        if ($LASTEXITCODE -eq 0) { break }
        Start-Sleep -Milliseconds 250
    }
    if ($LASTEXITCODE -ne 0) { throw 'Isolated FastAPI did not start.' }
    $archiveMount = @('-v', "$runs/5.4-2c-r4:/r4:ro", '-v', "$runs/5.4-2c-r1:/r1:ro")
    docker @compose --rm -T @mounts @archiveMount app php /audit/assistant-natural-study.php | Set-Content -LiteralPath "$destination/frozen-final.ndjson" -Encoding utf8
    if ($LASTEXITCODE -ne 0) { throw 'Frozen replay did not complete.' }

    $sandbox = @('-e', 'CACHE_STORE=array', '-e', 'SESSION_DRIVER=array', '-e', 'QUEUE_CONNECTION=sync')
    docker @compose --rm -T @mounts @sandbox app php /audit/assistant-natural-wire.php | Set-Content -LiteralPath "$destination/wire-study.ndjson" -Encoding utf8
    if ($LASTEXITCODE -ne 0) { throw 'Isolated conversation replay did not complete.' }
    node scripts/research/assistant-natural-metrics.mjs $destination
    if ($LASTEXITCODE -ne 0) { throw 'Could not validate and summarize the experiment.' }
} finally {
    if ($container -match '\A[a-f0-9]{64}\z') { docker rm -f $container | Out-Null }
    Pop-Location
}
