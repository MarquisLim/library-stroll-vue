import asyncio
import json
from collections import Counter

from app.clients.ollama import ASSISTANT_EVIDENCE_PROMPT, OllamaClient
from app.config import settings
from app.schemas.assistant import AssistantComposeRequest, AssistantEvidencePlan


EXPLICIT_ACTION = (
    " Return action compose with selections if relevant facts exist; otherwise "
    "return insufficient_evidence and empty selections."
)


def fact(source, ref, value):
    return {"source_ref": source, "fact_ref": ref, "value": value,
            "origin": "user_metadata" if ref in {"f1", "f2"} else "ai_analysis"}


CASES = [
    ("one_en", "Find an image of a violin", [fact("s1", "f5", "violin"), fact("s2", "f5", "chair")]),
    ("multiple_ru", "Найди изображения скрипки", [fact("s1", "f2", "На рисунке скрипка."), fact("s2", "f5", "скрипка")]),
    ("partial_en", "A violin on a purple background", [fact("s1", "f3", "An isolated violin. The background cannot be seen.")]),
    ("missing_ru", "Найди изображение скрипки", [fact("s1", "f5", "чайник, стол"), fact("s2", "f5", "лодка")]),
]


async def main():
    client = OllamaClient(base_url=settings.ollama_base_url)
    results = []
    try:
        for key, query, facts in CASES:
            request = AssistantComposeRequest(query=query, facts=facts, composition="evidence")
            for name, instructions in [("measured", ASSISTANT_EVIDENCE_PROMPT),
                                       ("explicit_action", ASSISTANT_EVIDENCE_PROMPT + EXPLICIT_ACTION)]:
                usage = {}
                row = {"case": key, "prompt_variant": name}
                try:
                    plan = await client._assistant_plan(request.prompt_data(), instructions, AssistantEvidencePlan, usage)
                    plan.check_evidence(request.facts)
                    row["plan"] = plan.model_dump()
                except Exception as error:
                    row["error"] = type(error).__name__
                results.append({**row, "usage": usage})
    finally:
        await client.close()
    statuses = {variant: Counter(row.get("plan", {}).get("action", "error") for row in results
                                 if row["prompt_variant"] == variant) for variant in ("measured", "explicit_action")}
    print(json.dumps({"scope": "synthetic development probe, outside A/B/C", "summary": statuses, "results": results}, indent=2))


if __name__ == "__main__":
    asyncio.run(main())
