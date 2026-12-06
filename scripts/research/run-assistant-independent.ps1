param(
    [Parameter(Mandatory)]
    [ValidateSet('temperature','main','answers','answer-compare','continuation-control','parallel-hybrid','parallel-intelligent')]
    [string] $Phase,
    [string] $Output = 'storage/app/ai-stage-05-04/5.4-2d-3'
)
$ErrorActionPreference = 'Stop'
$workspace = (Get-Location).Path.Replace('\','/')
$study = (Resolve-Path -LiteralPath $Output).Path.Replace('\','/')
$sealed = Get-Content -LiteralPath "$study/frozen.sha256.json" -Raw | ConvertFrom-Json
$protocol = Get-Content -LiteralPath "$study/frozen.json" -Raw | ConvertFrom-Json
if ((Get-FileHash -LiteralPath "$study/frozen.json").Hash -ne $sealed.sha256 -or
    (git rev-parse HEAD) -ne $protocol.commit -or $protocol.final_holdout_executed) {
    throw 'Configuration or frozen protocol has changed.'
}
$routes = if ($Phase -eq 'main') {
    Get-ChildItem -LiteralPath "$study/routes" -File -Filter 'main-*.json' | Sort-Object Name
} else {
    Get-Item -LiteralPath "$study/routes/$Phase.json"
}
New-Item -ItemType Directory -Force -Path "$study/runs" | Out-Null
$options = @(
    'run','--rm','--network','library-stroll-docker_default','--env-file','docker/.env',
    '-e','DB_CONNECTION=mysql','-e','DB_HOST=mysql','-e','DB_PORT=3306',
    '-e','AI_SERVICE_URL=http://ai-api:8001','-e','APP_CONFIG_CACHE=/tmp/independent-wire.php',
    '-e','CACHE_STORE=array','-e','SESSION_DRIVER=array','-e','LOG_CHANNEL=stderr',
    '-v','library-stroll-docker_app-storage:/var/www/html/storage:ro',
    '-v',"${workspace}/scripts/research:/audit:ro",'-v',"${study}/routes:/protocol:ro",
    '--entrypoint','php','library-stroll-app:local',
    '/audit/assistant-live-acceptance-http.php','--cases'
)
foreach ($route in $routes) {
    $path = "$study/runs/$($route.BaseName).ndjson"
    if (Test-Path -LiteralPath $path) { throw "A run already exists for $($route.BaseName)." }
    $started = [DateTime]::UtcNow.ToString('o')
    docker @options "/protocol/$($route.Name)" | Set-Content -LiteralPath $path -Encoding utf8NoBOM
    if ($LASTEXITCODE -ne 0) { throw "HTTP runner failed on $($route.Name)." }
    $footer = Get-Content -LiteralPath $path -Tail 1 | ConvertFrom-Json
    $expected = @(Get-Content -LiteralPath $route.FullName -Raw | ConvertFrom-Json -NoEnumerate)
    if (-not $footer.execution_and_answer_preserved -or $footer.history -ne $expected[0].Count) {
        throw "History and export were not verified for every turn in $($route.Name)."
    }
    [pscustomobject]@{ phase = $route.BaseName; turns = $footer.history; started_utc = $started
        finished_utc = [DateTime]::UtcNow.ToString('o') } | ConvertTo-Json -Compress
}
