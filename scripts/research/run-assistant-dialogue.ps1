[CmdletBinding()]
param([string]$Output = 'storage/app/ai-stage-05-04/5.4-2c', [switch]$Development)

$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path.Replace('\', '/')
$destination = [IO.Path]::GetFullPath($Output).Replace('\', '/')
New-Item -ItemType Directory -Force -Path $destination | Out-Null
$name = "library-stroll-dialogue-$PID"
$compose = @('compose', '--env-file', 'docker/.env', 'run', '--pull', 'never', '--no-deps', '-e', 'AI_ASSISTANT_PRESET=', '--rm')
Push-Location $root
try {
    docker @compose -d --name $name -e PYTHONPATH=/service -v "${root}/ai-service/app:/service/app:ro" `
        -e AI_ASSISTANT_ENABLED=true -e AI_ASSISTANT_RAG_ENABLED=true -e AI_ASSISTANT_CONTEXT_ENABLED=true `
        -e AI_ASSISTANT_DIALOGUE_V2_ENABLED=true -e OLLAMA_CHAT_MODEL=qwen3:8b `
        -e OLLAMA_EMBEDDING_MODEL=qwen3-embedding:0.6b ai-api
    if ($LASTEXITCODE -ne 0) { throw 'Could not start research FastAPI.' }
    try {
        $ready = $false
        for ($i = 0; !$ready -and $i -lt 30; $i++) {
            docker exec $name python -B -c 'import socket; socket.create_connection(("127.0.0.1",8001),1).close()' 2>$null
            $ready = $LASTEXITCODE -eq 0
            if (!$ready) { Start-Sleep -Seconds 1 }
        }
        if (!$ready) { throw 'Research FastAPI did not start.' }
        $phase = if ($Development) { 'development' } else { 'evaluation' }
        docker @compose -v "${root}/app:/var/www/html/app:ro" -v "${root}/config:/var/www/html/config:ro" `
            -v "${root}/scripts/research:/benchmark:ro" -v "${destination}:/output" `
            -e "AI_SERVICE_URL=http://${name}:8001" -e APP_ENV=local -e AI_ASSISTANT_ENABLED=true `
            -e AI_ASSISTANT_DEBUG_ENABLED=true -e AI_ASSISTANT_HISTORY_ENABLED=true -e AI_ASSISTANT_CONTEXT_ENABLED=true `
            -e AI_ASSISTANT_RAG_ENABLED=true -e AI_ASSISTANT_LLM_ENABLED=false app php /benchmark/assistant-dialogue-benchmark.php $phase
        if ($LASTEXITCODE -ne 0) { throw 'Dialogue run failed.' }
        node scripts/research/assistant-dialogue-metrics.mjs $destination $phase
        if ($LASTEXITCODE -ne 0) { throw 'Metrics calculation failed.' }
    } finally {
        docker stop $name | Out-Null
    }
} finally {
    Pop-Location
}
