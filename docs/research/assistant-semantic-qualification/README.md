# Research artifacts for R1, R2A, R2B and R2C-1

The public package contains protocol identifiers, the holdout digest, aggregate results and SHA-256 checksums. The development queries and reproduction scripts are versioned in the repository. Raw traces, artwork metadata, account data, media and the holdout prompts stay in the local research directories. The package and named research scripts can be reviewed and committed as ordinary repository changes. [Protocol](protocol.json) · [Aggregates](aggregates.json) · [Checksums](SHA256SUMS) · [R2A report](../../ru/ai-stage-05-04-semantic-qualification.md) · [R2B report](../../ru/ai-stage-05-04-query-understanding-recovery.md) · [R2C-1 report](../../ru/ai-stage-05-04-preselection-qualification.md).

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

Generate the public files locally from verified runs. The projector validates the R1 input hashes and reuses the frozen inputs referenced by R2A. The local directories follow the repository's existing ignore rules.

```powershell
$runs = 'storage/app/ai-stage-05-04'
node scripts/research/assistant-semantic-publication.mjs "$runs/5.4-2c-r1" "$runs/5.4-2c-r2a" "$runs/review-publication" "$runs/5.4-2c-r2b" "$runs/5.4-2c-r2c-1"
Get-FileHash "$runs/review-publication/*.json" -Algorithm SHA256
```

[R2A development queries](../../../scripts/research/assistant-semantic-cases.json) · [R2A runner](../../../scripts/research/run-assistant-semantic.ps1) · [R2B development queries](../../../scripts/research/assistant-query-recovery-cases.json) · [R2B runner](../../../scripts/research/run-assistant-query-recovery.ps1) · [R2C-1 controls](../../../scripts/research/assistant-preselection-cases.json) · [R2C-1 runner](../../../scripts/research/run-assistant-preselection.ps1) · [Publication projector](../../../scripts/research/assistant-semantic-publication.mjs).
