"""Paired development comparison, with writes confined to a scratch service."""
import asyncio
import hashlib
import json
import re
import runpy
import time
from pathlib import Path

import httpx

from app.config import settings


ROOT = Path("/study")
PREVIOUS = Path("/previous")
TOOL = runpy.run_path("/audit/vision-quality-retrieval.py")


def variants(row, _):
    meta = row["metadata"] or {}
    fields = ("tags_en", "tags_ru", "objects", "themes", "styles", "mood", "colors")
    lists = {name: meta.get(name) or [] for name in fields}
    tag_groups = [lists["tags_en"], lists["tags_ru"], row["tags"]]
    visual = [meta.get("summary"), *[" ".join(lists[name]) for name in fields[2:]]]
    description = row["description"] or ""
    provenance = row["provenance"] or {}
    boilerplate = provenance.get("attribution_text")
    cleaned = "\n".join(re.sub(r"https?://\S+", "", line).strip()
                        for line in description.splitlines()
                        if not line.casefold().startswith(("лицензия:", "источник:", "license:"))
                        and (not boilerplate or line.strip() != boilerplate.strip()))
    seen = set()
    unique_tags = []
    for group in tag_groups:
        normalized = []
        for tag in group:
            key = " ".join(tag.lstrip("#").casefold().split())
            if key and key not in seen:
                normalized.append(tag)
                seen.add(key)
        unique_tags.append(normalized)
    title = row["title"] or ""
    def assemble(desc, groups):
        return " ".join(filter(None, [title, desc, visual[0], *[" ".join(g) for g in groups], *visual[1:]]))
    catalog = [None if row["title_technical"] else title, provenance.get("creator_name"),
               provenance.get("original_date"), provenance.get("original_medium")]
    values = {"A": assemble(description, tag_groups), "B": assemble(cleaned, tag_groups),
              "C": assemble(cleaned, unique_tags),
              "D": " ".join(filter(None, [visual[0], " ".join(lists["objects"]),
                                          " ".join(lists["styles"]), " ".join(lists["colors"]), *catalog]))}
    assert values["A"] == TOOL["text_fields"](row, None)["A"]
    return values


async def main():
    plan = json.loads((ROOT / "inputs.json").read_bytes())
    async with httpx.AsyncClient(base_url=settings.ollama_base_url, timeout=10) as monitor:
        models = (await monitor.get("/api/tags")).raise_for_status().json()["models"]
    embedding_model = settings.ollama_embedding_model
    if not any(row["name"] == embedding_model and row["digest"] == plan["models"].get(embedding_model)
               for row in models):
        raise RuntimeError("Unexpected embedding model digest")
    tool = TOOL["main"].__globals__
    comparison = ROOT / "retrieval"
    comparison.mkdir(exist_ok=True)
    tool.update(ROOT=comparison, text_fields=variants, TEMP_QDRANT="http://library-stroll-vision-pilot-scratch:6333")
    (comparison / "panel.json").write_bytes((PREVIOUS / "panel.json").read_bytes())
    (comparison / "vision.ndjson").touch()
    await TOOL["main"]()
    async with httpx.AsyncClient(base_url=tool["TEMP_QDRANT"], timeout=10) as qdrant:
        collection = "/collections/vision_quality_benchmark"
        point = (await qdrant.get(f"{collection}/points/1", params={"with_vector": "true"})).raise_for_status().json()["result"]
        def key(data):
            return hashlib.sha256(json.dumps(data, sort_keys=True).encode()).hexdigest()
        image = plan["images"][0]
        model_plan = plan["models"]
        input_sha = image["inputs"]["normalized"]["sha256"]
        def vision_key(context):
            return key([input_sha, "oriented-jpeg-1024-v1", model_plan["qwen3-vl:4b-instruct"], "visible-v1-b1", context])
        vector_key = key([model_plan["qwen3-embedding:0.6b"], "A", "revision-1 text"])
        receipt = {"revision": 1, "state": "embedding_ready", "vision_key": vision_key({}), "embedding_key": vector_key}
        (ROOT / "index-checkpoint.json").write_text(json.dumps(receipt), encoding="utf-8")
        before = (await qdrant.post(f"{collection}/points/count", json={"exact": True})).raise_for_status().json()["result"]["count"]
        started = time.perf_counter()
        for _ in range(2):  # Second delivery simulates interruption before recording the first response.
            (await qdrant.put(f"{collection}/points", params={"wait": "true"}, json={"points": [
                {"id": 1, "vector": point["vector"], "payload": {"revision": 1, "embedding_key": vector_key}},
            ]})).raise_for_status()
        recovered = (await qdrant.get(f"{collection}/points/1")).raise_for_status().json()["result"]
        after = (await qdrant.post(f"{collection}/points/count", json={"exact": True})).raise_for_status().json()["result"]["count"]
        assert before == after and recovered["payload"] == {"revision": 1, "embedding_key": vector_key}
        receipt["state"] = "indexed"
        (ROOT / "index-checkpoint.json").write_text(json.dumps(receipt), encoding="utf-8")
        result = {
            "real_scratch_upsert": {"same_id_count_before": before, "same_id_count_after": after,
                                    "two_deliveries_and_readback_ms": round((time.perf_counter() - started) * 1000, 3)},
            "identity_simulation": {"no_context_reused_after_title_edit": vision_key({}) == receipt["vision_key"],
                                    "title_context_invalidates": vision_key({"title": "edited"}) != receipt["vision_key"],
                                    "embedding_invalidates_on_text_edit": key([model_plan["qwen3-embedding:0.6b"],
                                        "A", "revision-2 text"]) != vector_key},
            "total_index_job_measured": False,
        }
        (ROOT / "index-replay.json").write_text(json.dumps(result, indent=2), encoding="utf-8")


if __name__ == "__main__":
    asyncio.run(main())
