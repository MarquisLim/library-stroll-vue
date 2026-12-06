import asyncio
import json
import time

import httpx
from app.config import settings


QUERIES = {
    "photo-layer": "на фото должно быть баскетбольное кольцо а на фоне здание",
    "compound-layer": "Basketball hoop with a building in the background",
    "pair": "Баскетбольное кольцо и здание",
    "street-layer": "уличный фонарь на фоне подвесного моста",
    "any-photo": "any photographs with a blue background",
    "ambiguous-binding": "рядом с белой велосипедной каской стоит тёмный скутер, не игрушка",
}


async def main():
    async with httpx.AsyncClient(base_url="http://library-stroll-query-reliability:8001", timeout=25,
                                 headers={"X-AI-Service-Key": settings.ai_service_api_key, "X-Assistant-Debug": "1"}) as http:
        profiles = ["recovery", "semantic", "semantic_retry"]
        for index, (case, query) in enumerate(QUERIES.items()):
            # Rotate model profiles to reduce the effect of a cold first request.
            for profile in profiles[index % 3:] + profiles[:index % 3]:
                started = time.perf_counter()
                response = await http.post("/api/v1/assistant/understand-query", json={"query": query, "profile": profile})
                print(json.dumps({
                    "case": case, "profile": profile, "http": response.status_code, "plan": response.json(),
                    "issue": response.headers.get("X-Assistant-Query-Issue"),
                    "calls": response.headers.get("X-Assistant-Model-Calls"),
                    "prompt_tokens": response.headers.get("X-Assistant-Prompt-Tokens"),
                    "output_tokens": response.headers.get("X-Assistant-Output-Tokens"),
                    "ms": round((time.perf_counter() - started) * 1000, 3),
                }, ensure_ascii=False), flush=True)


if __name__ == "__main__":
    asyncio.run(main())
