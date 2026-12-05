[CmdletBinding()]
param(
    [string]$R1 = 'storage/app/ai-stage-05-04/5.4-2c-r1',
    [string]$R2C1 = 'storage/app/ai-stage-05-04/5.4-2c-r2c-1',
    [string]$R2C2 = 'storage/app/ai-stage-05-04/5.4-2c-r2c-2',
    [Parameter(Mandatory)][string]$Output
)

$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path.Replace('\', '/')
$run = [IO.Path]::GetFullPath($Output).Replace('\', '/')
$r1Path = (Resolve-Path $R1).Path.Replace('\', '/')
$r2c1Path = (Resolve-Path $R2C1).Path.Replace('\', '/')
$r2c2Path = (Resolve-Path $R2C2).Path.Replace('\', '/')
if (-not (Test-Path -LiteralPath $run)) { New-Item -ItemType Directory -Path $run | Out-Null }
if (Test-Path -LiteralPath "$run/factors.ndjson") { throw 'Choose an output directory without a prior factors run.' }

Push-Location $root
try {
    node scripts/research/assistant-evidence-review.mjs prepare $r2c2Path $run
    if ($LASTEXITCODE -ne 0) { throw 'Frozen visual review verification failed.' }
    $params = @('compose','--env-file','docker/.env','run','--pull','never','--no-deps', '-e', 'AI_ASSISTANT_PRESET=','--rm','-T',
        '-v', "${root}/scripts/research:/audit:ro", '-v', "${r1Path}:/r1:ro", '-v', "${r2c1Path}:/r2c1:ro", '-v', "${r2c2Path}:/r2c2:ro",
        '-v', "${root}/app:/var/www/html/app:ro", '-v', "${root}/config:/var/www/html/config:ro",
        '-e','APP_CONFIG_CACHE=/tmp/full-evidence-config.php','-e','CACHE_STORE=array','-e','SESSION_DRIVER=array',
        'app','php','/audit/assistant-full-evidence.php')
    docker @params | Set-Content -Encoding utf8 "$run/factors.ndjson"
    if ($LASTEXITCODE -ne 0) { throw 'The frozen evaluation did not complete.' }
    node scripts/research/assistant-full-evidence-metrics.mjs $r2c2Path $run
    if ($LASTEXITCODE -ne 0) { throw 'Could not summarize frozen factors.' }
} finally {
    Pop-Location
}
