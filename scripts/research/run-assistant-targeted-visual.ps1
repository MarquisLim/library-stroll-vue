[CmdletBinding()]
param(
    [ValidateSet('Before','Vision','After','Compare','Integrity')][Parameter(Mandatory)][string]$Phase,
    [Parameter(Mandatory)][string]$Output,
    [string]$R3B = 'storage/app/ai-stage-05-04/5.4-2c-r3b'
)
$ErrorActionPreference='Stop'
$root=(Resolve-Path (Join-Path $PSScriptRoot '../..')).Path.Replace('\','/')
$run=(Resolve-Path $Output).Path.Replace('\','/')
$prior=(Resolve-Path $R3B).Path.Replace('\','/')
$files=@{Before='gate-before.json';Vision='vision.ndjson';After='gate-after.json';Compare='factors.ndjson';Integrity='integrity.json'}
$target="$run/$($files[$Phase])"
if(Test-Path -LiteralPath $target){throw 'The selected phase already exists.'}
$compose=@('compose','--env-file','docker/.env','run','--pull','never','--no-deps', '-e', 'AI_ASSISTANT_PRESET=','--rm','-T',
    '-v',"${root}/scripts/research:/audit:ro",'-v',"${run}:/r4:ro",'-v',"${prior}:/study:ro")
Push-Location $root
try {
    if($Phase -in @('Vision','Integrity')) {
        $options=@()
        if($Phase -eq 'Integrity'){ $options+='--integrity' }
        docker @compose '-v' "${root}/ai-service/app:/service/app:ro" '-e' 'PYTHONPATH=/service' ai-api python -B /audit/assistant-targeted-visual-run.py @options | Set-Content -LiteralPath $target -Encoding utf8
        if($LASTEXITCODE -ne 0){throw 'AI service phase failed.'}
        $last=Get-Content -LiteralPath $target -Tail 1 | ConvertFrom-Json
        if(($Phase -eq 'Vision' -and $last.kind -ne 'completed') -or ($Phase -eq 'Integrity' -and !$last.qdrant_sha256)){throw 'AI service phase did not finish.'}
    } else {
        $script=if($Phase -eq 'Compare'){ 'assistant-targeted-visual-compare.php' }else{ 'assistant-targeted-visual-gate.php' }
        $result=@(docker @compose '-v' "${root}/app:/var/www/html/app:ro" '-v' "${root}/config:/var/www/html/config:ro" '-e' APP_CONFIG_CACHE=/tmp/r4.php app php "/audit/$script")
        if($LASTEXITCODE -ne 0 -or !$result.Count -or ($Phase -ne 'Compare' -and $result.Count -ne 1)){throw 'Read-only R4 phase failed.'}
        $result | Set-Content -LiteralPath $target -Encoding utf8
    }
} finally { Pop-Location }
