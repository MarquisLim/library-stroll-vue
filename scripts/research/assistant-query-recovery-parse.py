"""Paired measurement of two prompts against the same local Ollama model."""
import asyncio
import json
from pathlib import Path
from time import perf_counter

import httpx

from app.clients.ollama import OllamaClient
from app.config import settings
from app.schemas.query_understanding import QueryUnderstandingRequest


async def main():
    frozen = json.loads(Path("/r2a/frozen-inputs.json").read_text(encoding="utf-8"))
    protocol = json.loads(Path("/audit/assistant-query-recovery-cases.json").read_text(encoding="utf-8"))
    assert [case["id"] for case in frozen["cases"]] == protocol["frozen_r2a_cases"]
    async with httpx.AsyncClient(base_url=settings.ollama_base_url, timeout=8) as http:
        models = (await http.get("/api/tags")).raise_for_status().json()["models"]
    model = next(row for row in models if row["name"] == settings.ollama_chat_model)
    if model["digest"] != frozen["chat_digest"]:
        raise RuntimeError("Chat model digest differs from R2A")
    print(json.dumps({"model": model["name"], "digest": model["digest"]}), flush=True)
    client = OllamaClient()
    cases = frozen["cases"] + protocol["parser_controls"]
    try:
        for index, case in enumerate(cases):
            order = ("baseline", "recovery") if index % 2 == 0 else ("recovery", "baseline")
            for profile in order:
                usage = {"model_calls": 0}
                started = perf_counter()
                try:
                    parsed = await client.understand_assistant_query(
                        QueryUnderstandingRequest(query=case["query"], profile=profile), usage,
                    )
                    result = {"structure": {**dict.fromkeys(["objects", "conditions", "ambiguities"], []),
                                           **parsed.model_dump(exclude_none=True, exclude_defaults=True)}, "error": None}
                except Exception as error:
                    result = {"structure": None, "error": type(error).__name__}
                print(json.dumps({"id": case["id"], "profile": profile, **result,
                                  "elapsed_ms": round((perf_counter() - started) * 1000, 3),
                                  "llm_calls": usage["model_calls"]}, ensure_ascii=False), flush=True)
    finally:
        await client.close()
    print(json.dumps({"completed": len(cases)}), flush=True)


if __name__ == "__main__":
    asyncio.run(main())
