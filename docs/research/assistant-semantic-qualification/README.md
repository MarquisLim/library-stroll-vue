# Research artifacts for R1 and R2A

The public package contains protocol identifiers, the holdout digest, aggregate results and SHA-256 checksums. The development queries and reproduction scripts are versioned in the repository. Raw traces, artwork metadata, account data, media and the holdout prompts stay in the local research directories. The package and named research scripts can be reviewed and committed as ordinary repository changes. [Protocol](protocol.json) · [Aggregates](aggregates.json) · [Checksums](SHA256SUMS) · [R2A report](../../ru/ai-stage-05-04-semantic-qualification.md).

From the repository root, use the existing local Docker stack and verified R1 research directory. The replay creates a new output directory, uses archived retrieval and C10 selections, calls the current Ollama chat model for development queries and checks the catalogue in a read-only MySQL session.

```powershell
./scripts/research/run-assistant-semantic.ps1 -Output storage/app/ai-stage-05-04/5.4-2c-r2a-replay
```

Generate the public files locally from verified runs. The projector validates the R1 input hashes and reuses the frozen inputs referenced by R2A. The local directories follow the repository's existing ignore rules.

```powershell
$runs = 'storage/app/ai-stage-05-04'
node scripts/research/assistant-semantic-publication.mjs "$runs/5.4-2c-r1" "$runs/5.4-2c-r2a" "$runs/review-publication"
Get-FileHash "$runs/review-publication/*.json" -Algorithm SHA256
```

[Development queries](../../../scripts/research/assistant-semantic-cases.json) · [Replay runner](../../../scripts/research/run-assistant-semantic.ps1) · [Publication projector](../../../scripts/research/assistant-semantic-publication.mjs).
