[CmdletBinding()]
param(
    [string]$R2A = 'storage/app/ai-stage-05-04/5.4-2c-r2a',
    [Parameter(Mandatory)][string]$Output
)

$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path.Replace('\', '/')
$archive = (Resolve-Path $R2A).Path.Replace('\', '/')
$destination = [IO.Path]::GetFullPath($Output).Replace('\', '/')
if (Test-Path -LiteralPath $destination) { throw 'Choose a new output directory.' }
New-Item -ItemType Directory -Path $destination | Out-Null

Push-Location $root
try {
    (Get-FileHash scripts/research/assistant-query-recovery-cases.json -Algorithm SHA256).Hash.ToLowerInvariant() |
        Set-Content -Encoding ascii "$destination/development.sha256"
    $compose = @('compose', '--env-file', 'docker/.env', 'run', '--pull', 'never', '--no-deps', '-e', 'AI_ASSISTANT_PRESET=', '--rm', '-T',
        '-v', "${root}/scripts/research:/audit:ro", '-v', "${archive}:/r2a:ro")
    docker @compose -e PYTHONPATH=/service -v "${root}/ai-service/app:/service/app:ro" ai-api python -B /audit/assistant-query-recovery-parse.py |
        Set-Content -Encoding utf8 "$destination/parsers.ndjson"
    if ($LASTEXITCODE -ne 0) { throw 'The paired prompt run failed.' }

    docker @compose -v "${root}/app:/var/www/html/app:ro" -v "${root}/config:/var/www/html/config:ro" `
        -v "${destination}:/data:ro" app php /audit/assistant-query-recovery-benchmark.php |
        Set-Content -Encoding utf8 "$destination/benchmark.ndjson"
    if ($LASTEXITCODE -ne 0) { throw 'Frozen evaluation failed.' }

    node scripts/research/assistant-query-recovery-metrics.mjs $archive $destination
    if ($LASTEXITCODE -ne 0) { throw 'Could not summarize the paired comparison.' }
} finally {
    Pop-Location
}
