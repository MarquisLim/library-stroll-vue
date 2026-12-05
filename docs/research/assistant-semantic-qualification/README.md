# Research artifacts for R1 through R2C-2R

The public package contains protocol identifiers, the holdout digest, aggregate results and SHA-256 checksums. The development queries and reproduction scripts are versioned in the repository. Raw traces, artwork metadata, account data, media and the holdout prompts stay in the local research directories. The package and named research scripts can be reviewed and committed as ordinary repository changes. [Protocol](protocol.json) · [Aggregates](aggregates.json) · [Checksums](SHA256SUMS) · [R2A report](../../ru/ai-stage-05-04-semantic-qualification.md) · [R2B report](../../ru/ai-stage-05-04-query-understanding-recovery.md) · [R2C-1 report](../../ru/ai-stage-05-04-preselection-qualification.md) · [R2C-2 report](../../ru/ai-stage-05-04-attribute-retrieval.md) · [R2C-2R report](../../ru/ai-stage-05-04-full-evidence-recovery.md).

From the repository root, use the existing local Docker stack and verified R1 research directory. The replay creates a new output directory, uses archived retrieval and C10 selections, calls the current Ollama chat model for development queries and checks the catalogue in a read-only MySQL session.

```powershell
./scripts/research/run-assistant-semantic.ps1 -Output storage/app/ai-stage-05-04/5.4-2c-r2a-replay
```

R2B reads the verified R2A archive and reuses its candidates and selections. The runner measures the two prompts on development queries, evaluates the combined parser and Oracle, and measures Dialogue V2 planning separately. It uses the existing local AI setup and read-only catalog access.

```powershell
./scripts/research/run-assistant-query-recovery.ps1 -Output storage/app/ai-stage-05-04/5.4-2c-r2b-replay
```

R2C-1 uses the archived R2B structures and selections, plus the larger annotated subset from R1. Its runner launches an isolated AI API with the existing model and creates a new output directory. The optional HTTP measurement goes through Laravel with in-memory sessions and read-only MySQL. It also records Dialogue V2 planning and live retrieval controls without persisting conversations.

```powershell
./scripts/research/run-assistant-preselection.ps1 -Output storage/app/ai-stage-05-04/5.4-2c-r2c-1-replay
```

R2C-2 uses the verified R2C-1 directory and runs retrieval, answer selection and HTTP timing separately on the existing models and read-only database. The blind pool contains derivatives of verified public demo originals and uses opaque pair codes. Give reviewers the local `visual/review.html` and its images with no access to `visual/key.local.json`.

```powershell
$study = 'storage/app/ai-stage-05-04/5.4-2c-r2c-2-replay'
./scripts/research/run-assistant-attribute.ps1 -Output $study
./scripts/research/run-assistant-attribute.ps1 -Output $study -Phase Answers
./scripts/research/run-assistant-attribute.ps1 -Output $study -Phase Http
./scripts/research/run-assistant-attribute.ps1 -Output $study -Phase Pool
./scripts/research/run-assistant-attribute.ps1 -Output $study -Phase Metrics
```

To apply a new review, save local `visual/ratings.local.json` with `queue_sha256` from `visual/queue.json` and a `ratings` map from pair code to `{label, note}`. Valid labels are `full`, `partial`, `irrelevant` and `unjudged`. For example, compute the digest with `(Get-FileHash "$study/visual/queue.json").Hash.ToLowerInvariant()`. The optional `catalog_checks` list uses `{case, original_pair, label, note}` for verified examples that did not reach the pool for that query. Run `Metrics` again after annotation. Local ratings and their key stay in ignored storage.

R2C-2R compares F1, F2, F2+ and F3 and three display policies on the frozen E window. It reads the local catalog and checks the original bytes. The review packet reuses the verified R2C-2 images and pair labels. Its file for each reviewer can be completed independently. The agreement command records jointly judged pairs, weighted Cohen kappa and separate disagreements. Reviewers receive only `review/packet`. Historical labels and new reviewer files stay local.

```powershell
$runs = 'storage/app/ai-stage-05-04'
$review = "$runs/5.4-2c-r2c-2r-replay"
./scripts/research/run-assistant-full-evidence.ps1 -Output $review
node scripts/research/assistant-evidence-review.mjs agreement "$runs/5.4-2c-r2c-2" "$review/review/agreement.json" "$review/review/reviewer-a.json" "$review/review/reviewer-b.json"
```

R2C-2F replays Hybrid, reservation and two-level RRF on the same frozen lists using F2, Strict, ranked selection and a fixed window. The factor run also calls the existing composer on the RRF profile and measures short versus full summary in the attribute branch. `FusionHttp` measures the Laravel kernel and `FusionWire` measures the isolated loopback HTTP path. Each phase uses read-only MySQL and checks the model and index digests. The rating supplement uses verified copies of the archived images with fresh opaque pair codes. Reviewers receive only `review/supplement`. Ratings remain pending until independent reviewer files exist.

```powershell
$runs = 'storage/app/ai-stage-05-04'
$fusion = "$runs/5.4-2c-r2c-2f-replay"
New-Item -ItemType Directory -Path $fusion
./scripts/research/run-assistant-attribute.ps1 -Output $fusion -Phase Fusion
./scripts/research/run-assistant-attribute.ps1 -Output $fusion -Phase FusionHttp
./scripts/research/run-assistant-attribute.ps1 -Output $fusion -Phase FusionWire
node scripts/research/assistant-fusion-metrics.mjs "$runs/5.4-2c-r2c-2" "$runs/5.4-2c-r2c-2r" $fusion
node scripts/research/assistant-fusion-metrics.mjs "$runs/5.4-2c-r2c-2" "$runs/5.4-2c-r2c-2r" $fusion --wire
node scripts/research/assistant-fusion-review.mjs "$runs/5.4-2c-r2c-2" $fusion
```

R3A freezes the stratified panel and original media digests before measuring V1 matching. The component runner then verifies the current metadata schema, prompt, canonical snapshot and source UUID. The HTTP runner checks both matching profiles against the same Reserve configuration. A local development reference contains the observer and `independent_human: false`, per-alias format and text-evidence annotations under `media`, and adjudicated pair outcomes under `feature`. Keep the reference and any independent ratings in ignored storage. Give independent reviewers only `review/packet` and preserve their submissions separately.

```powershell
$runs = 'storage/app/ai-stage-05-04'
$vision = "$runs/5.4-2c-r3a-replay"
node scripts/research/assistant-vision-r3a-freeze.mjs "$runs/5.4-2c-r1" "$runs/5.4-2c-r2c-2" "$runs/5.4-2c-r2c-2f" $vision
./scripts/research/run-assistant-vision-r3a.ps1 -Output $vision -Phase Snapshot
./scripts/research/run-assistant-vision-r3a.ps1 -Output $vision -Phase Compare
./scripts/research/run-assistant-attribute.ps1 -Output $vision -Phase VisionR3A
# Use the archived local development-reference.local.json with the same frozen aliases.
node scripts/research/assistant-vision-r3a-metrics.mjs "$runs/5.4-2c-r1" "$runs/5.4-2c-r2c-2" "$runs/5.4-2c-r2c-2f" $vision
```

R3B verifies the R3A originals and metadata revisions, then runs paired image-only and image-plus-V1 extraction with the installed Vision model. Freeze `reference.local.json` using the same R3A aliases before extraction. It contains an explicitly non-independent development reference for format, background and named subject roles. The compare phase uses the existing strict qualifier and Reserve implementation. `TypedR3B` measures the isolated HTTP research endpoint. The optional `ResourceProbe` uses the first three frozen originals. If host monitoring is available, record UTC samples with `time`, `gpu_percent`, `gpu_used_mib` and `host_used_mib` in local `resource-samples.ndjson`. Keep the reference, model responses, original bytes and blind review packet in ignored storage.

```powershell
$runs = 'storage/app/ai-stage-05-04'
$typed = "$runs/5.4-2c-r3b-replay"
New-Item -ItemType Directory -Path $typed
Copy-Item -LiteralPath "$runs/5.4-2c-r3b/reference.local.json" -Destination $typed
./scripts/research/run-assistant-typed-visual.ps1 -Output $typed -Phase Export
./scripts/research/run-assistant-typed-visual.ps1 -Output $typed -Phase Extract
./scripts/research/run-assistant-typed-visual.ps1 -Output $typed -Phase Compare
./scripts/research/run-assistant-attribute.ps1 -Output $typed -Phase TypedR3B
node scripts/research/assistant-typed-visual-metrics.mjs "$runs/5.4-2c-r2c-2" "$runs/5.4-2c-r3a" $typed
```

R4 preregisters one condition per candidate, positive and negative development controls, the 1/2/3 candidate budgets and an eight-second request budget. It uses the R3B originals and a separate read-only approval before and after model execution. The loopback route exists only in the isolated experiment and uses the same candidate windows. For optional resource sampling, record timestamps and GPU/RAM counters in ignored `host-resource.ndjson`. The four previously unjudged pairs have an independent blind supplement in `review/supplement`.

```powershell
$runs = 'storage/app/ai-stage-05-04'
$verify = "$runs/5.4-2c-r4-replay"
node scripts/research/assistant-targeted-visual-freeze.mjs $runs $verify
./scripts/research/run-assistant-targeted-visual.ps1 -Output $verify -Phase Before
./scripts/research/run-assistant-targeted-visual.ps1 -Output $verify -Phase Vision
./scripts/research/run-assistant-targeted-visual.ps1 -Output $verify -Phase After
./scripts/research/run-assistant-targeted-visual.ps1 -Output $verify -Phase Compare
./scripts/research/run-assistant-targeted-visual.ps1 -Output $verify -Phase Integrity
node scripts/research/assistant-targeted-visual-metrics.mjs $runs $verify
```

2D-1 freezes ordered cards on 20 R4 development inputs and compares four presentations. The read-only replay checks the holdout checksum. A separate loopback run exercises the actual conversation, history and export routes using a temporary SQLite database, fixed fixture retrieval and the local Ollama model via an isolated FastAPI container. The runner uses a fresh directory on each invocation. Share only the local `review/packet.json` and `review/ratings-template.json` with evaluators. Keep the unblinding key, complete transcripts and resource samples in ignored storage.

```powershell
$runs = 'storage/app/ai-stage-05-04'
$natural = "$runs/5.4-2d-1-replay"
./scripts/research/run-assistant-natural.ps1 -Output $natural
```

Generate the public files locally from verified runs. The projector checks the frozen source and review queue checksums. The local directories follow the repository's existing ignore rules.

```powershell
$runs = 'storage/app/ai-stage-05-04'
node scripts/research/assistant-semantic-publication.mjs "$runs/5.4-2c-r1" "$runs/5.4-2c-r2a" "$runs/review-publication" "$runs/5.4-2c-r2b" "$runs/5.4-2c-r2c-1" "$runs/5.4-2c-r2c-2" "$runs/5.4-2c-r2c-2r" "$runs/5.4-2c-r2c-2f" "$runs/5.4-2c-r3a" "$runs/5.4-2c-r3b" "$runs/5.4-2c-r4" $natural
Get-FileHash "$runs/review-publication/*.json" -Algorithm SHA256
```

[R2A development queries](../../../scripts/research/assistant-semantic-cases.json) · [R2A runner](../../../scripts/research/run-assistant-semantic.ps1) · [R2B development queries](../../../scripts/research/assistant-query-recovery-cases.json) · [R2B runner](../../../scripts/research/run-assistant-query-recovery.ps1) · [R2C-1 controls](../../../scripts/research/assistant-preselection-cases.json) · [R2C-1 runner](../../../scripts/research/run-assistant-preselection.ps1) · [R2C-2 controls](../../../scripts/research/assistant-attribute-cases.json) · [R2C-2 runner](../../../scripts/research/run-assistant-attribute.ps1) · [Publication projector](../../../scripts/research/assistant-semantic-publication.mjs).
