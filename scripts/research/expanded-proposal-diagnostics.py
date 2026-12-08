"""Reproduce the five publication-proposal failures on the frozen study inputs."""

import asyncio
import json
import re
import runpy
import sys
import time
from pathlib import Path

import httpx
from pydantic import ValidationError

from app.clients.ollama import OllamaClient
from app.config import settings


STUDY = Path("/study")
AUTHORING = runpy.run_path(Path(__file__).with_name("vision-pilot-proposals.py"))


async def main():
    ids = [row["id"] for row in json.loads((STUDY / "pilot/retrieval-summary.json").read_bytes())["proposals"]]
    evidence = {}
    for line in (STUDY / "pilot/vision.ndjson").read_text(encoding="utf-8").splitlines():
        row = json.loads(line)
        if row["key"][1:4] == ["B", "normalized", "none"] and row["result"]:
            evidence[row["key"][0]] = row["result"]
    models = json.loads((STUDY / "pilot/inputs.json").read_bytes())["models"]
    ollama = OllamaClient()
    observed = {}

    async def record_completion(response):
        if response.request.url.path != "/api/generate":
            return
        observed["http_status"] = response.status_code
        await response.aread()
        if response.is_success:
            try:
                result = response.json()
            except ValueError:
                return
            if isinstance(result, dict):
                for key in ("done", "done_reason", "prompt_eval_count", "eval_count", "load_duration", "total_duration"):
                    observed[key] = result.get(key)

    async def inspect(ident, scenario, seconds, tokens):
        visual = evidence[ident]
        notes = {"observations": str(visual["summary"] or "")[:350], "objects": (visual["objects"] or [])[:6]}
        observed.clear()
        usage = {}
        started = time.perf_counter()
        checks = {}
        try:
            async with asyncio.timeout(seconds):
                copy = await ollama._assistant_plan(notes, AUTHORING["PROMPT"], AUTHORING["Copy"], usage,
                                                    input_tokens=1840, output_tokens=tokens)
            status = "pending_review" if AUTHORING["output_valid"](copy) else "copy_validation"
            checks["issues"] = AUTHORING["validation_issues"](copy)
            checks["mixed_script_words"] = [
                key for key, value in copy.model_dump().items()
                if any(re.search(r"(?i)(?:[a-z][а-яё]|[а-яё][a-z])", text) for text in
                       ([value] if isinstance(value, str) else value))
            ]
        except TimeoutError:
            status = "timeout"
        except ValidationError as error:
            issues = [{"field": list(issue["loc"]), "type": issue["type"]}
                      for issue in error.errors(include_input=False, include_url=False)]
            status = "invalid_json" if any(issue["type"] == "json_invalid" for issue in issues) else "schema"
            checks["issues"] = issues
        except ValueError:
            status = "output_budget" if observed.get("done_reason") == "length" else "completion_or_input_contract"
        except httpx.HTTPError:
            status = "transport"
        return {"id": ident, "scenario": scenario, "timeout_s": min(seconds, settings.ollama_assistant_timeout), "output_tokens": tokens,
                "status": status, "ms": round((time.perf_counter() - started) * 1000, 2),
                "completion": dict(observed), "usage": usage, "checks": checks}

    try:
        async with httpx.AsyncClient(base_url=settings.ollama_base_url, timeout=10) as http:
            models_live = (await http.get("/api/tags")).raise_for_status().json()["models"]
        digest = next(model["digest"] for model in models_live if model["name"] == settings.ollama_chat_model)
        if digest != models[settings.ollama_chat_model]:
            raise RuntimeError("Chat model differs from the frozen pilot")
        ollama._client.event_hooks["response"].append(record_completion)
        checks_only = "--checks-only" in sys.argv
        if checks_only:
            rejected = (STUDY / "refinement-proposals.ndjson").read_text(encoding="utf-8").splitlines()
            ids = [result["id"] for result in map(json.loads, rejected)
                   if result["scenario"] == "B" and result["status"] == "copy_validation"]
        name = "refinement-proposal-checks.ndjson" if checks_only else "refinement-proposals.ndjson"
        with (STUDY / name).open("w", encoding="utf-8") as output:
            for ident in ids:
                results = [] if checks_only else [await inspect(ident, "A", 8, 350)]
                results.append(await inspect(ident, "B", 20, 350))
                if results[-1]["status"] == "output_budget":
                    results.append(await inspect(ident, "C", 20, 512))
                for result in results:
                    result["model_digest"] = digest
                    output.write(json.dumps(result, ensure_ascii=False) + "\n")
                    print(ident, result["scenario"], result["status"], flush=True)
                output.flush()
    finally:
        await ollama.close()


if __name__ == "__main__":
    asyncio.run(main())
