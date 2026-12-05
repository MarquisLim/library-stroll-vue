[CmdletBinding()]
param([string]$Output = 'storage/app/ai-stage-05-04/5.4-2b-r', [switch]$Confirm10)

$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path.Replace('\', '/')
$destination = [IO.Path]::GetFullPath($Output).Replace('\', '/')
New-Item -ItemType Directory -Force -Path $destination | Out-Null
$name = "library-stroll-rag-recovery-$PID"
$compose = @('compose', '--env-file', 'docker/.env', 'run', '--pull', 'never', '--no-deps', '-e', 'AI_ASSISTANT_PRESET=', '--rm')
$python = @('-e', 'PYTHONPATH=/service', '-v', "${root}/ai-service/app:/service/app:ro")

Push-Location $root
try {
    $hash = (Get-FileHash -Algorithm SHA256 'scripts/research/assistant-rag-recovery-cases.json').Hash.ToLowerInvariant()
    $lock = "$destination/cases.sha256"
    if (Test-Path -LiteralPath $lock) {
        if ((Get-Content -LiteralPath $lock -Raw).Trim() -ne $hash) { throw 'Frozen research cases changed.' }
    } else {
        $hash | Set-Content -Encoding utf8 $lock
    }
    foreach ($phase in 'factorial', 'development', 'independent') {
        if (!(Test-Path -LiteralPath "$destination/$phase.json")) {
            docker @compose @python -v "${root}/scripts/research:/research:ro" ai-api python -B `
                /research/assistant-rag-recovery-controls.py $phase /research/assistant-rag-recovery-cases.json > "$destination/$phase.json"
            if ($LASTEXITCODE -ne 0) { throw "Synthetic run failed on $phase." }
        }
        if ($phase -ne 'factorial') {
            php scripts/research/assistant-rag-recovery-gate.php "$destination/$phase.json" > "$destination/gate-$phase.json"
            if ($LASTEXITCODE -ne 0) { throw "Synthetic gate failed on $phase." }
        }
    }
    docker @compose @python -d --name $name -e AI_ASSISTANT_ENABLED=true -e AI_ASSISTANT_RAG_ENABLED=true `
        -e OLLAMA_CHAT_MODEL=qwen3:8b -e OLLAMA_EMBEDDING_MODEL=qwen3-embedding:0.6b ai-api
    if ($LASTEXITCODE -ne 0) { throw 'Could not start research FastAPI.' }
    try {
        $ready = $false
        for ($attempt = 0; $attempt -lt 30 -and !$ready; $attempt++) {
            docker exec $name python -B -c 'import socket; socket.create_connection(("127.0.0.1", 8001),1).close()' 2>$null
            $ready = $LASTEXITCODE -eq 0
            if (!$ready) { Start-Sleep -Seconds 1 }
        }
        if (!$ready) { throw 'Research FastAPI did not start.' }
        $confirmation = @(if ($Confirm10) { 'confirm10' })
        docker @compose -v "${root}/app:/var/www/html/app:ro" -v "${root}/config:/var/www/html/config:ro" `
            -v "${root}/scripts/research:/benchmark:ro" -v "${destination}:/output" `
            -v "${root}/storage/app/ai-stage-05-04/5.4-2b:/past:ro" `
            -e "AI_SERVICE_URL=http://${name}:8001" -e APP_ENV=local -e AI_ASSISTANT_DEBUG_ENABLED=true `
            -e AI_ASSISTANT_ENABLED=true -e AI_ASSISTANT_RAG_ENABLED=true app php /benchmark/assistant-rag-recovery.php @confirmation
        if ($LASTEXITCODE -ne 0) { throw 'Catalog replay failed.' }
        node scripts/research/assistant-rag-recovery-metrics.mjs $destination @confirmation
        if ($LASTEXITCODE -ne 0) { throw 'Metric calculation failed.' }
    } finally {
        docker stop $name | Out-Null
    }
} finally {
    Pop-Location
}
