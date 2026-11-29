import argparse
import asyncio
import hashlib
import json
from pathlib import Path

from pydantic import BaseModel

from app.clients.ollama import ASSISTANT_COMPOSE_PROMPT, ASSISTANT_EVIDENCE_PROMPT, OllamaClient
from app.config import settings
from app.schemas.assistant import AssistantComposePlan, AssistantComposeRequest, AssistantEvidencePlan


class RawSelection(BaseModel):
    selections: list[dict]


async def trace_catalog(directory):
    from app.clients.ollama import ASSISTANT_SELECTION_PROMPT
    from app.schemas.assistant import AssistantSelectionPlan, AssistantSelectionResult

    frozen = json.loads((directory / "frozen-inputs.json").read_bytes())
    queries = {row["id"]: row["query"] for row in frozen["queries"]}
    results = []
    client = OllamaClient(base_url=settings.ollama_base_url)
    try:
        for key, mode in [("P04", "C20"), ("P17", "C20"), ("E04", "B")]:
            trial = json.loads((directory / f"run-{key}.json").read_bytes())["results"][mode]
            rag = trial["diagnostics"]["rag"]
            facts = [{name: item[name] for name in ("source_ref", "fact_ref", "value", "origin")} for item in rag["facts"]]
            request = AssistantComposeRequest(query=queries[key], facts=facts, composition="selection", packing=rag["strategy"])
            usage = {}
            out = {"id": key, "mode": mode, "original_fallback_reason": rag.get("fallback_reason"), "usage": usage}
            try:
                raw = await client._assistant_plan(request.prompt_data(), ASSISTANT_SELECTION_PROMPT, RawSelection, usage,
                                                   generation_schema=AssistantSelectionPlan.model_json_schema())
                out["raw_selections"] = raw.selections
                typed = AssistantSelectionPlan.model_validate(raw.model_dump())
                pairs = {fact.pair() for fact in request.facts}
                out["unknown_pairs"] = [ref.pair() for ref in typed.selections if ref.pair() not in pairs]
                out["validated"] = AssistantSelectionResult.from_selection(typed, request.facts).model_dump()
            except Exception as error:
                out["validation_error"] = type(error).__name__
            out["same_context_byte_count"] = usage.get("context_bytes") == rag["context_bytes"]
            results.append(out)
    finally:
        await client.close()
    print(json.dumps({"scope": "diagnostic replay from redacted catalogue trace", "results": results}, indent=2))


def wire(row, packing="legacy"):
    facts = [{"source_ref": f"s{source}", "fact_ref": ref, "value": text,
              "origin": "user_metadata" if ref in {"f1", "f2", "f7"} else "ai_analysis"}
             for source, ref, text in row["facts"]]
    return AssistantComposeRequest(query=row["query"], facts=facts, packing=packing)


async def main():
    cli = argparse.ArgumentParser()
    cli.add_argument("phase", choices=["factorial", "development", "independent", "catalog-trace"])
    cli.add_argument("cases", type=Path)
    args = cli.parse_args()
    if args.phase == "catalog-trace":
        await trace_catalog(args.cases)
        return
    frozen = args.cases.read_bytes()
    cases = json.loads(frozen)
    factorial = args.phase == "factorial"
    client = OllamaClient(base_url=settings.ollama_base_url)
    rows = []
    try:
        for row in cases["development" if factorial else args.phase]:
            if not row["facts"]:
                rows.append({"id": row["id"], "status": "no_candidates", "calls": 0})
                continue
            request = wire(row)
            if factorial:
                if row["id"] not in {"d_exact", "d_multi", "d_partial", "d_irrelevant"}:
                    continue
                configurations = [(name, prompt, schema, packing) for name, prompt in
                                  [("legacy", ASSISTANT_COMPOSE_PROMPT), ("evidence", ASSISTANT_EVIDENCE_PROMPT)]
                                  for schema in [AssistantComposePlan, AssistantEvidencePlan]
                                  for packing in (["legacy", "balanced_evidence"] if row["id"] == "d_exact" else ["legacy"])]
            else:
                from app.clients.ollama import ASSISTANT_SELECTION_PROMPT
                from app.schemas.assistant import AssistantSelectionPlan, AssistantSelectionResult
                configurations = [("selection", ASSISTANT_SELECTION_PROMPT, AssistantSelectionPlan, "legacy")]
            for name, prompt, schema, packing in configurations:
                request = wire(row, packing)
                usage = {}
                out = {"id": row["id"], "instruction": name, "schema": schema.__name__, "packing": packing,
                       "expected": row["expected"], "usage": usage}
                try:
                    if factorial:
                        plan = await client._assistant_plan(request.prompt_data(), prompt, schema, usage)
                    else:
                        raw = await client._assistant_plan(request.prompt_data(), prompt, RawSelection, usage,
                                                           generation_schema=schema.model_json_schema())
                        out["raw_selections"] = raw.selections
                        plan = AssistantSelectionResult.from_selection(schema.model_validate(raw.model_dump()), request.facts)
                    references = {fact.pair() for fact in request.facts}
                    out["plan"] = plan.model_dump()
                    out["known_references"] = all(selection.pair() in references for selection in plan.selections)
                    if isinstance(plan, AssistantEvidencePlan):
                        plan.check_evidence(request.facts)
                    out["validation"] = "accepted" if out["known_references"] else "unknown_reference"
                except Exception as error:
                    out["validation"] = type(error).__name__
                rows.append(out)
    finally:
        await client.close()
    print(json.dumps({"phase": args.phase, "cases_sha256": hashlib.sha256(frozen).hexdigest(), "rows": rows}, indent=2))


if __name__ == "__main__":
    asyncio.run(main())
