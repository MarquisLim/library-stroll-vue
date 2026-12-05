[CmdletBinding()]
param(
    [ValidateSet('Export','Extract','Compare','ResourceProbe')][Parameter(Mandatory)][string]$Phase,
    [Parameter(Mandatory)][string]$Output,
    [string]$R3A = 'storage/app/ai-stage-05-04/5.4-2c-r3a',
    [string]$R2C2 = 'storage/app/ai-stage-05-04/5.4-2c-r2c-2'
)

$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path.Replace('\', '/')
$destination = (Resolve-Path $Output).Path.Replace('\', '/')
$prior = (Resolve-Path $R3A).Path.Replace('\', '/')
$baseline = (Resolve-Path $R2C2).Path.Replace('\', '/')
$name = @{ Export = 'inputs.json'; Extract = 'vision.ndjson'; Compare = 'factors.ndjson'; ResourceProbe = 'resource-probe.ndjson' }[$Phase]
$target = "$destination/$name"
if (Test-Path -LiteralPath $target) { throw 'Choose an output directory without this phase.' }
$compose = @('compose','--env-file','docker/.env','run','--pull','never','--no-deps', '-e', 'AI_ASSISTANT_PRESET=','--rm','-T', '-v', "${root}/scripts/research:/audit:ro")
Push-Location $root
try {
    if ($Phase -in @('Extract','ResourceProbe')) {
        $argsDocker = @('-v', "${destination}:/study:ro", '-v', "${root}/ai-service/app:/service/app:ro",
            '-e','PYTHONPATH=/service','ai-api','python','-B','/audit/assistant-typed-visual-extract.py')
        $expected = 94
        if ($Phase -eq 'ResourceProbe') { $argsDocker += '--resource-probe'; $expected = 6 }
        docker @compose @argsDocker | Set-Content -Encoding utf8 -LiteralPath $target
        if ($LASTEXITCODE -ne 0 -or (Get-Content -LiteralPath $target -Tail 1 | ConvertFrom-Json).analyses -ne $expected) {
            throw 'Typed Vision did not complete the fixed panel.'
        }
        return
    }
    $mountMode = 'ro'
    if ($Phase -eq 'Export') {
        New-Item -ItemType Directory -Path "$destination/originals" -Force | Out-Null
        $mountMode = 'rw'
    }
    $script = @{ Export = 'assistant-typed-visual-export.php'; Compare = 'assistant-typed-visual-compare.php' }[$Phase]
    $argsDocker = @('-v', "${destination}:/study:${mountMode}", '-v', "${prior}:/r3a:ro", '-v', "${baseline}:/r2c2:ro",
        '-v', "${root}/app:/var/www/html/app:ro", '-v', "${root}/config:/var/www/html/config:ro",
        '-e','APP_CONFIG_CACHE=/tmp/r3b-config.php','-e','CACHE_STORE=array','-e','SESSION_DRIVER=array', 'app','php',"/audit/$script")
    $rows = @(docker @compose @argsDocker)
    if ($LASTEXITCODE -ne 0 -or !$rows.Length) { throw 'The read-only investigation phase failed.' }
    $rows | Set-Content -Encoding utf8 -LiteralPath $target
} finally {
    Pop-Location
}
