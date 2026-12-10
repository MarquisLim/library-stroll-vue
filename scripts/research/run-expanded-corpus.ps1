[CmdletBinding()]
param(
    [Parameter(Mandatory)] [string] $AuthorizationFile,
    [string] $Study = 'storage/app/ai-stage-05-04/5.4-4',
    [string] $DiscoveryPlan,
    [switch] $ApprovedOnly
)

$ErrorActionPreference = 'Stop'
$repo = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
Set-Location -LiteralPath $repo
$studyPath = (Resolve-Path -LiteralPath $Study).Path
$artifactPath = Join-Path $studyPath 'live-4r3'
[IO.Directory]::CreateDirectory($artifactPath) | Out-Null
$statePath = Join-Path $artifactPath 'checkpoint.json'
$journal = Join-Path $artifactPath 'decisions.ndjson'
$permit = Get-Content -LiteralPath $AuthorizationFile -Raw | ConvertFrom-Json -AsHashtable
$permitHash = (Get-FileHash -LiteralPath $AuthorizationFile).Hash.ToLowerInvariant()
$first = 'af4b481e41519fa997251f8d19c2029b17b95b8d05f411e506aedcf674a7a574'
$expanded = '4859dba65bc7ad20c3778852c7084b5beec89582333c5252f6c878b6ab392dc1'
if ($permit.scope -cne 'local-demo-expanded-multimodal-v1' -or $permit.target -ne 1000 -or
    $permit.reviewed['image-review-4r.json'] -cne $first -or $permit.reviewed['image-review-4r2.json'] -cne $expanded) {
    throw 'The authorization must cover the two reviewed manifests and the local expansion scope.'
}

function Add-Decision([string] $eventName, [hashtable] $detail) {
    $event = [ordered]@{ at = [DateTimeOffset]::UtcNow.ToString('o'); event = $eventName; authorization = $permitHash; detail = $detail }
    [IO.File]::AppendAllText($journal, (($event | ConvertTo-Json -Depth 12 -Compress) + [Environment]::NewLine))
    Write-Host "$eventName $($detail | ConvertTo-Json -Compress)"
}

function Save-Checkpoint {
    $temporary = "$statePath.tmp"
    [IO.File]::WriteAllText($temporary, ($state | ConvertTo-Json -Depth 8))
    [IO.File]::Move($temporary, $statePath, $true)
}

function Invoke-Docker([string[]] $arguments, [string] $log, [switch] $RetryImportLock) {
    for ($attempt = 1; $attempt -le 4; $attempt++) {
        $lines = @(& docker @arguments)
        $code = $LASTEXITCODE
        if ($code -eq 0 -or -not $RetryImportLock -or
            $lines -notcontains 'Another demo import is running' -or $attempt -eq 4) { break }
        Add-Decision 'import_lock_wait' @{ attempt = $attempt; log = $log }
        Start-Sleep -Seconds 5
    }
    if ($log) {
        [IO.File]::WriteAllLines((Join-Path $artifactPath $log), [string[]] $lines)
    }
    if ($code -ne 0) {
        throw "Docker exited with $code during $($arguments[-1]). Log: $log"
    }
    return ($lines -join "`n")
}

$compose = @('compose','--env-file','docker/.env','-f','compose.yaml','run','--rm','--no-deps',
    '-v', ('{0}/app:/var/www/html/app:ro' -f $repo), '-v', ('{0}/config:/var/www/html/config:ro' -f $repo),
    '-v', ('{0}/scripts/research:/audit:ro' -f $repo), '-v', ('{0}:/study' -f $studyPath), 'app', 'php')

function Import-Arguments([string] $name, [string] $digest) {
    return @('artisan','demo:populate','--preset=expanded-multimodal-v1','--seed=20261208','--images=1000',
        '--videos=0','--authors=20',"--approved-manifest=/study/$name","--approval-sha256=$digest")
}

function Read-Batch([string] $name, [string] $digest, [int] $start, [int] $take) {
    $response = Invoke-Docker ($compose + @('/audit/expanded-import-audit.php',"/study/$name",$digest,"$start","$take")) "audit-$start.json"
    return ($response | ConvertFrom-Json -AsHashtable)
}

function Confirm-Digest([string] $name, [string] $expected) {
    if ((Get-FileHash -LiteralPath (Join-Path $studyPath $name)).Hash.ToLowerInvariant() -cne $expected) {
        throw "Manifest digest changed: $name"
    }
}

function Complete-Batch([string] $name, [string] $digest, [int] $start, [int] $take, [bool] $extend) {
    Confirm-Digest $name $digest
    $watch = [Diagnostics.Stopwatch]::StartNew()
    $import = $compose + (Import-Arguments $name $digest) + @("--start=$start","--take=$take")
    if ($extend) { $import += '--extend-approved' }
    Invoke-Docker $import "import-$start.log" -RetryImportLock | Out-Null
    $audit = Read-Batch $name $digest $start $take
    if ($audit.imported_and_verified -ne $take) { throw "Original verification failed in batch $start" }
    if ((@($audit.works.artwork_id | Sort-Object -Unique)).Count -ne $take) { throw "Duplicate artwork ID in batch $start" }
    $index = $compose + @('artisan','demo:expanded-index',"/study/$name","--approval-sha256=$digest")
    $retried = $false
    $last = -1
    while ($true) {
        $completed = [int] $audit.metadata_statuses['indexed']
        if ($completed -eq $take -and $audit.successful_job_sample -eq $take) { break }
        if ($completed -ne $last) {
            Add-Decision 'index_progress' @{ start = $start; take = $take; indexed = $completed; queue = $audit.redis_queue.global_size }
            $last = $completed
        }
        if ($audit.redis_queue.global_size -eq 0) {
            if ($retried) { throw "Batch $start still has $($take - $completed) unfinished jobs after retry" }
            Invoke-Docker ($index + @('--enqueue','--retry-errors',"--take=$take")) "enqueue-$start.log" | Out-Null
            $retried = $true
        }
        Start-Sleep -Seconds 12
        $audit = Read-Batch $name $digest $start $take
    }
    if (@($audit.works | Where-Object { -not $_.indexing_enabled -or -not $_.source_media_current }).Count) {
        throw "An indexed original revision differs in batch $start"
    }
    $checked = Invoke-Docker ($index + @('--check-points')) "points-$start.json" | ConvertFrom-Json -AsHashtable
    if ($checked.statuses['point_mismatch'] -or $checked.statuses['point_unverified'] -or
        $checked.invalid_or_changed -ne 0 -or
        ([int] $checked.statuses['indexed'] + [int] $checked.statuses['text_fallback']) -ne ($start + $take)) {
        throw "The scoped MySQL and Qdrant results disagree after batch $start"
    }
    Add-Decision 'batch_complete' @{ start = $start; take = $take; manifest = $name; sha256 = $digest;
        seconds = [Math]::Round($watch.Elapsed.TotalSeconds, 3); p50_ms = $audit.successful_job_p50_ms;
        p95_ms = $audit.successful_job_p95_ms; analysis = $audit.analysis_sources }
    $state.done = $start + $take
    $state.manifest = $name
    $state.sha256 = $digest
    Save-Checkpoint
}

function Review-NewCandidates {
    $previous = $state.manifest
    $fingerprint = (Get-FileHash -LiteralPath (Join-Path $studyPath 'manifest.json')).Hash.ToLowerInvariant()
    $name = "image-review-4r3-$($fingerprint.Substring(0, 16)).json"
    if ($name -ceq $previous) {
        Confirm-Digest $previous $state.sha256
        return $false
    }
    $receipt = $name.Replace('image-review', 'image-batches')
    $earlierReceipt = $previous.Replace('image-review','image-batches')
    $reviewArguments = @('run','--rm','--network','none','--user','33:33',
        '-v', ('{0}/scripts/research:/audit:ro' -f $repo), '-v', ('{0}:/study' -f $studyPath),
        '--entrypoint','python','library-stroll-ai:local','/audit/expanded-corpus-review.py','/study/manifest.json',
        '--pilot-inputs','/study/pilot/inputs.json','--previous-review',"/study/$previous",
        '--previous-batches',"/study/$earlierReceipt",'--output',"/study/$name",'--batch-receipt',"/study/$receipt")
    $result = Invoke-Docker $reviewArguments "review-$fingerprint.json" | ConvertFrom-Json -AsHashtable
    if ($result.discovery_sha256 -cne $fingerprint) { throw 'Discovery changed while preparing the review' }
    if ($result.verified -le $state.done) { return $false }
    Confirm-Digest $name $result.sha256
    Invoke-Docker ($compose + (Import-Arguments $name $result.sha256) + @('--dry-run')) "validation-$fingerprint.log" | Out-Null
    Add-Decision 'continuation_validated' @{ manifest = $name; sha256 = $result.sha256; parent = $state.sha256;
        discovered_sha256 = $fingerprint; count = $result.verified; selection = 'standing_local_expansion_authorization' }
    $state.pending_manifest = $name
    $state.pending_sha256 = $result.sha256
    Save-Checkpoint
    return $true
}

function Finish-Pending {
    $source = $state.pending_manifest
    $digest = $state.pending_sha256
    Confirm-Digest $source $digest
    $batches = Get-Content -LiteralPath (Join-Path $studyPath ($source.Replace('image-review','image-batches'))) -Raw | ConvertFrom-Json -AsHashtable
    if ($batches.approval_sha256 -cne $digest) { throw 'Batch receipt digest does not match the manifest' }
    $review = Get-Content -LiteralPath (Join-Path $studyPath $source) -Raw | ConvertFrom-Json -AsHashtable
    $sourceIds = @($review.entries.Keys)
    $cursor = 0
    foreach ($batch in $batches.batches) {
        if ($batch.start -ne $cursor -or $batch.take -lt 1 -or $batch.take -gt 200 -or
            $cursor + $batch.take -gt $sourceIds.Count -or $batch.source_ids.Count -ne $batch.take) {
            throw 'Invalid boundaries in the saved batch receipt'
        }
        for ($offset = 0; $offset -lt $batch.take; $offset++) {
            if ($batch.source_ids[$offset] -cne $sourceIds[$cursor + $offset]) {
                throw 'Batch receipt source IDs do not match the reviewed order'
            }
        }
        $cursor += $batch.take
    }
    if ($cursor -ne $sourceIds.Count) { throw 'Batch receipt does not cover the reviewed manifest' }
    foreach ($batch in $batches.batches) {
        if ($batch.start -lt $state.done) { continue }
        if ($batch.start -ne $state.done) { throw 'The checkpoint has a gap between approved batches' }
        Complete-Batch $source $digest $batch.start $batch.take ($state.sha256 -cne $digest)
    }
    $state.pending_manifest = $null
    $state.pending_sha256 = $null
    Save-Checkpoint
}

# A file handle prevents two orchestrators from advancing the same checkpoint.
$lock = [IO.File]::Open((Join-Path $artifactPath 'run.lock'), 'OpenOrCreate', 'ReadWrite', 'None')
try {
    $state = if (Test-Path -LiteralPath $statePath) {
        Get-Content -LiteralPath $statePath -Raw | ConvertFrom-Json -AsHashtable
    } else {
        @{ done = 0; manifest = 'image-review-4r.json'; sha256 = $first; authorization = $permitHash;
            pending_manifest = $null; pending_sha256 = $null }
    }
    if ($state.authorization -cne $permitHash) { throw 'The saved run refers to a different authorization receipt' }
    if ($state.done -eq 0) { Complete-Batch 'image-review-4r.json' $first 0 58 $false }
    if ($state.done -lt 337 -and -not $state.pending_manifest) {
        $state.pending_manifest = 'image-review-4r2.json'
        $state.pending_sha256 = $expanded
        Save-Checkpoint
    }
    if ($state.pending_manifest) { Finish-Pending }
    if ($ApprovedOnly) { return }
    if ($permit.allow_discovery -isnot [bool] -or -not $permit.allow_discovery) {
        throw 'Automatic continuation is outside the recorded authorization'
    }
    $plan = if ($DiscoveryPlan) { Get-Content -LiteralPath $DiscoveryPlan -Raw | ConvertFrom-Json -AsHashtable } else { @() }
    while ($state.done -lt $permit.target) {
        $before = $state.done
        if (Review-NewCandidates) { Finish-Pending }
        if ($state.done -eq $permit.target) { break }
        foreach ($step in $plan) {
            $discoveryArguments = @('artisan','demo:vision-manifest','/study/manifest.json','--preset=expanded-multimodal-v1',
                "--source=$($step.sources)","--category=$($step.categories)","--seconds=$($step.seconds)","--per-theme=$($step.per_theme)",
                '--held-review=/study/image-review-4r2.json',"--held-review-sha256=$expanded")
            $outcome = Invoke-Docker ($compose + $discoveryArguments) 'latest-discovery.json' | ConvertFrom-Json -AsHashtable
            Add-Decision 'discovery' @{ step = $step; outcome = $outcome }
            if (Review-NewCandidates) { Finish-Pending }
            if ($state.done -eq $permit.target) { break }
        }
        if ($state.done -eq $before) { break }
    }
    Add-Decision 'run_progress' @{ indexed = $state.done; remaining = $permit.target - $state.done; manifest = $state.manifest }
} catch {
    Add-Decision 'stopped' @{ reason = $_.Exception.Message }
    throw
} finally {
    $lock.Dispose()
}
