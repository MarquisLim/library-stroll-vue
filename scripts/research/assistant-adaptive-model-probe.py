import asyncio
import json
import sys
from pathlib import Path

from app.clients.ollama import OllamaClient
from app.schemas.adaptive_semantics import AdaptivePlanRequest
from app.schemas.query_understanding import QueryUnderstandingRequest


async def main():
    cases = json.loads(Path(sys.argv[1]).read_text(encoding="utf-8"))["development"]
    client = OllamaClient()
    captured = []

    async def capture(response):
        if response.request.url.path == "/api/generate":
            await response.aread()
            # Retain the raw answer in the caller's private artifact only.
            data = response.json()
            captured.append({key: data.get(key) for key in
                             ("response", "done_reason", "eval_count", "prompt_eval_count", "total_duration")})

    client._client.event_hooks["response"].append(capture)
    try:
        for case, query in cases:
            for branch in ["legacy", "open"]:
                captured.clear()
                error = None
                plan = None
                try:
                    if branch == "legacy":
                        plan = await client.understand_assistant_query(QueryUnderstandingRequest(query=query, profile="semantic"), {})
                    else:
                        plan = await client.adaptive_query_plan(AdaptivePlanRequest(query=query), {})
                except Exception as exc:
                    error = type(exc).__name__
                print(json.dumps({"case": case, "branch": branch, "error": error, "raw": captured,
                                  "plan": plan.model_dump(exclude_none=True) if plan else None}, ensure_ascii=False), flush=True)
    finally:
        await client.close()


if __name__ == "__main__":
    asyncio.run(main())
