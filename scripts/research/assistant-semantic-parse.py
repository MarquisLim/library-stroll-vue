"""Run the existing guarded query parser on R2A development cases only."""
import asyncio
import json
from pathlib import Path
from time import perf_counter

import httpx

from app.clients.ollama import OllamaClient
from app.config import settings
from app.schemas.query_understanding import QueryUnderstandingRequest


async def main():
    protocol = json.loads(Path("/audit/assistant-semantic-cases.json").read_text(encoding="utf-8"))
    async with httpx.AsyncClient(base_url=settings.ollama_base_url, timeout=8) as http:
        installed = (await http.get("/api/tags")).raise_for_status().json()["models"]
    model = next(row for row in installed if row["name"] == settings.ollama_chat_model)
    print(json.dumps({"model": model["name"], "digest": model["digest"]}), flush=True)
    client = OllamaClient()
    try:
        for case in protocol["cases"]:
            started = perf_counter()
            usage = {"model_calls": 0}
            try:
                parsed = await client.understand_assistant_query(QueryUnderstandingRequest(query=case["query"]), usage)
                result = {"structure": parsed.model_dump(exclude_none=True, exclude_defaults=True), "error": None}
                # Empty arrays are required by the Laravel validator.
                result["structure"] = {**dict.fromkeys(["objects", "conditions", "ambiguities"], []), **result["structure"]}
            except Exception as error:
                result = {"structure": None, "error": type(error).__name__}
            print(json.dumps({"id": case["id"], **result, "elapsed_ms": round((perf_counter() - started) * 1000, 3),
                              "llm_calls": usage["model_calls"]}, ensure_ascii=False), flush=True)
    finally:
        await client.close()
    print(json.dumps({"completed": len(protocol["cases"])}), flush=True)


if __name__ == "__main__":
    asyncio.run(main())
