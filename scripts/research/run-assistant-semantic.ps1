[CmdletBinding()]
param(
    [string]$R1 = 'storage/app/ai-stage-05-04/5.4-2c-r1',
    [Parameter(Mandatory)][string]$Output
)

$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path.Replace('\', '/')
$r1Path = (Resolve-Path $R1).Path
$destination = [IO.Path]::GetFullPath($Output).Replace('\', '/')
if (Test-Path -LiteralPath $destination) { throw 'Choose a new output directory.' }
New-Item -ItemType Directory -Path $destination | Out-Null

Push-Location $root
try {
    (Get-FileHash scripts/research/assistant-semantic-cases.json -Algorithm SHA256).Hash.ToLowerInvariant() |
        Set-Content -Encoding ascii "$destination/development.sha256"
    node scripts/research/assistant-semantic-freeze.mjs $r1Path $destination
    if ($LASTEXITCODE -ne 0) { throw 'Could not verify and freeze the R1 inputs.' }

    $compose = @('compose', '--env-file', 'docker/.env', 'run', '--pull', 'never', '--no-deps', '-e', 'AI_ASSISTANT_PRESET=', '--rm', '-T')
    docker @compose -v "${root}/scripts/research:/audit:ro" ai-api python -B /audit/assistant-semantic-parse.py |
        Set-Content -Encoding utf8 "$destination/query-parser.ndjson"
    if ($LASTEXITCODE -ne 0) { throw 'The query parser run failed.' }

    docker @compose -v "${root}/app:/var/www/html/app:ro" -v "${root}/config:/var/www/html/config:ro" `
        -v "${root}/scripts/research:/audit:ro" -v "${destination}:/data:ro" app php /audit/assistant-semantic-benchmark.php |
        Set-Content -Encoding utf8 "$destination/qualifications.ndjson"
    if ($LASTEXITCODE -ne 0) { throw 'The read-only catalogue comparison failed.' }

    node scripts/research/assistant-semantic-metrics.mjs $destination
    if ($LASTEXITCODE -ne 0) { throw 'Could not summarize the frozen comparison.' }
} finally {
    Pop-Location
}
