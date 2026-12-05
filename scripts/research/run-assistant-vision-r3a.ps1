[CmdletBinding()]
param(
    [Parameter(Mandatory)][string]$Output,
    [ValidateSet('Snapshot','Compare')][string]$Phase,
    [string]$R1 = 'storage/app/ai-stage-05-04/5.4-2c-r1',
    [string]$R2C2 = 'storage/app/ai-stage-05-04/5.4-2c-r2c-2',
    [string]$R2C2F = 'storage/app/ai-stage-05-04/5.4-2c-r2c-2f'
)

$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path.Replace('\', '/')
$run = (Resolve-Path $Output).Path.Replace('\', '/')
$destination = "${run}/" + $(if ($Phase -eq 'Snapshot') { 'metadata.ndjson' } else { 'factors.ndjson' })
if (Test-Path -LiteralPath $destination) { throw 'Choose a phase without an existing result.' }
$archive = (Resolve-Path $R1).Path.Replace('\', '/')
$retrieval = (Resolve-Path $R2C2).Path.Replace('\', '/')
$prior = (Resolve-Path $R2C2F).Path.Replace('\', '/')
Push-Location $root
try {
    $argsDocker = @('compose','--env-file','docker/.env','run','--pull','never','--no-deps', '-e', 'AI_ASSISTANT_PRESET=','--rm','-T',
        '-v', "${root}/scripts/research:/audit:ro", '-v', "${root}/app:/var/www/html/app:ro", '-v', "${root}/config:/var/www/html/config:ro",
        '-v', "${run}:/r3a:ro", '-v', "${archive}:/r1:ro", '-v', "${retrieval}:/r2c2:ro", '-v', "${prior}:/r2c2f:ro",
        '-e','APP_CONFIG_CACHE=/tmp/vision-r3a-config.php','-e','CACHE_STORE=array','-e','SESSION_DRIVER=array',
        'app','php','/audit/assistant-vision-r3a-benchmark.php')
    if ($Phase -eq 'Snapshot') { $argsDocker += '--snapshot' }
    $result = @(docker @argsDocker)
    if ($LASTEXITCODE -ne 0 -or ($result[-1] | ConvertFrom-Json).kind -ne 'completed') { throw 'Vision audit did not complete.' }
    $result | Set-Content -Encoding utf8 -LiteralPath $destination
} finally {
    Pop-Location
}
