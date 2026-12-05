[CmdletBinding()]
param([Parameter(Mandatory)][string]$Output)

$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path.Replace('\', '/')
$destination = [IO.Path]::GetFullPath($Output).Replace('\', '/')
if (Test-Path -LiteralPath $destination) { throw 'Choose a new output directory.' }
New-Item -ItemType Directory -Path $destination | Out-Null
$name = "library-stroll-rag-542b-$PID"
$compose = @('compose', '--env-file', 'docker/.env', 'run', '--pull', 'never', '--no-deps', '-e', 'AI_ASSISTANT_PRESET=', '--rm')

Push-Location $root
try {
    (Get-FileHash -Algorithm SHA256 'scripts/research/assistant-rag-quality-cases.json').Hash.ToLowerInvariant() |
        Set-Content -Encoding utf8 "$destination/evaluation-cases.sha256"
    docker @compose -d --name $name -v "${root}/ai-service/app:/service/app:ro" `
        -e AI_ASSISTANT_ENABLED=true -e AI_ASSISTANT_RAG_ENABLED=true `
        -e OLLAMA_CHAT_MODEL=qwen3:8b -e OLLAMA_EMBEDDING_MODEL=qwen3-embedding:0.6b ai-api
    if ($LASTEXITCODE -ne 0) { throw 'Could not start the research FastAPI container.' }
    try {
        $ready = $false
        for ($attempt = 0; $attempt -lt 30 -and !$ready; $attempt++) {
            docker exec $name python -B -c 'import socket; socket.create_connection(("127.0.0.1", 8001),1).close()' 2>$null
            $ready = $LASTEXITCODE -eq 0
            if (!$ready) { Start-Sleep -Seconds 1 }
        }
        if (!$ready) { throw 'Research FastAPI did not start.' }
        $laravel = @('-v', "${root}/app:/var/www/html/app:ro", '-v', "${root}/config:/var/www/html/config:ro",
            '-v', "${root}/scripts/research:/benchmark:ro", '-v', "${destination}:/research",
            '-v', "${root}/storage/app/ai-stage-05-04/5.4-2a:/previous-rag:ro",
            '-e', "AI_SERVICE_URL=http://${name}:8001", '-e', 'APP_ENV=local', '-e', 'AI_ASSISTANT_DEBUG_ENABLED=true',
            '-e', 'AI_ASSISTANT_ENABLED=true', '-e', 'AI_ASSISTANT_RAG_ENABLED=true',
            'app', 'php', '/benchmark/assistant-rag-quality.php')
        docker @compose @laravel freeze
        if ($LASTEXITCODE -ne 0) { throw 'Candidate freeze failed.' }
        (Get-FileHash -Algorithm SHA256 "$destination/frozen-inputs.json").Hash.ToLowerInvariant() |
            Set-Content -Encoding utf8 "$destination/frozen-inputs.sha256"
        docker @compose @laravel verify-media
        if ($LASTEXITCODE -ne 0) { throw 'Prior human-image verification failed.' }
        docker @compose @laravel run
        if ($LASTEXITCODE -ne 0) { throw 'Paired experiment failed.' }
        node scripts/research/assistant-rag-quality-metrics.mjs $destination
        if ($LASTEXITCODE -ne 0) { throw 'Metric calculation failed.' }
    } finally {
        docker stop $name | Out-Null
    }
} finally {
    Pop-Location
}
