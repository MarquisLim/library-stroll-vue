"""Dense comparison in temporary vectors and a throwaway Qdrant instance."""
import asyncio
import hashlib
import json
import time
from pathlib import Path

import httpx
import numpy as np

from app.clients.ollama import OllamaClient


ROOT = Path("/study")
REFERENCE = Path("/audit/vision-quality-reference.json")
TEMP_QDRANT = "http://library-stroll-vision-scratch:6333"


def text_fields(row, observations):
    meta = row["metadata"] or {}
    fields = ("tags_en", "tags_ru", "objects", "themes", "styles", "mood", "colors")
    lists = {name: " ".join(meta.get(name) or []) for name in fields}
    summary = meta.get("summary") or ""
    tags = " ".join(row["tags"])
    original = [row["title"], row["description"], summary, lists["tags_en"], lists["tags_ru"], tags,
                *[lists[name] for name in fields[2:]]]
    visual = [summary, lists["objects"], lists["styles"], lists["colors"]]
    provenance = row["provenance"] or {}
    catalog = [None if row["title_technical"] else row["title"], provenance.get("creator_name"),
               provenance.get("original_date"), provenance.get("original_medium")]
    variants = {"A": " ".join(filter(None, original)), "B": " ".join(filter(None, visual)),
                "D": " ".join(filter(None, [*visual, *catalog]))}
    if observations:
        ids = {item["id"]: item["label"] for item in observations["subjects"]}
        role_strings = [" ".join(filter(None, [s["role"], str(s["count"]) if s["count"] is not None else None, s["label"],
                         *s["attributes"], *s["colors"], *s["actions"]])) for s in observations["subjects"]]
        relation_strings = [" ".join([ids[r["subject"]], r["relation"].replace("_", " "), ids[r["object"]]])
                            for r in observations["relations"]]
        variants["C"] = " ".join(filter(None, [*role_strings, *relation_strings, observations["medium"],
            observations["genre"], observations["technique"],
            "background " + observations["background_color"] if observations.get("background_color") else None]))
    return variants


def nearest_rank(values, percent):
    if not values:
        return None
    return sorted(values)[int(np.ceil(len(values) * percent)) - 1]


async def main():
    raw_reference = REFERENCE.read_bytes()
    reference = json.loads(raw_reference)
    panel = json.loads((ROOT / "panel.json").read_bytes())["images"]
    observed = {r["id"]: r["result"] for r in map(json.loads, (ROOT / "vision.ndjson").read_text(encoding="utf-8").splitlines())
                if r["variant"] == "D" and r["result"]}
    vectors = {}
    elapsed = []
    requests = {}
    all_text = {row["id"]: text_fields(row, observed.get(row["id"])) for row in panel}
    client = OllamaClient()
    try:
        for row in panel:
            variants = {}
            for key, value in all_text[row["id"]].items():
                if value not in requests:
                    started = time.perf_counter()
                    requests[value] = await client.embed(value)
                    elapsed.append(round((time.perf_counter() - started) * 1000, 3))
                variants[key] = requests[value]
            vectors[row["id"]] = variants
        query_data = [(group, query, refs, await client.embed(query)) for group, query, refs in reference["queries"]]
    finally:
        await client.close()

    def compare(ids, variants):
        pairs = []
        per_variant = {}
        for variant in variants:
            cases = []
            matrix = np.array([vectors[work][variant] for work in ids], dtype=np.float32)
            matrix /= np.maximum(np.linalg.norm(matrix, axis=1, keepdims=True), 1e-12)
            for group, query, refs, qvector in query_data:
                judged = set(refs) & set(ids)
                if not judged:
                    continue
                q = np.array(qvector, dtype=np.float32)
                scores = matrix @ (q / np.linalg.norm(q))
                top = [ids[i] for i in np.argsort(-scores, kind="stable")[:10]]
                rank = next((i for i, artwork in enumerate(top, 1) if artwork in judged), None)
                cases.append({"group": group, "query": query, "known_positives": sorted(judged), "top10": top, "first_hit": rank})
            for group in ("image", "title", "author"):
                subset = [item for item in cases if item["group"] == group]
                per_variant.setdefault(variant, {})[group] = {
                    "queries": len(subset), "hit1": sum(x["first_hit"] == 1 for x in subset),
                    "hit5": sum(x["first_hit"] is not None and x["first_hit"] <= 5 for x in subset),
                    "hit10": sum(x["first_hit"] is not None for x in subset),
                    "mrr10": round(sum(1 / x["first_hit"] for x in subset if x["first_hit"]) / max(1, len(subset)), 4),
                }
            pairs.extend({"variant": variant, **case} for case in cases)
        return {"works": len(ids), "summary": per_variant, "rankings": pairs}

    upserts = []
    # No host URL or name from the runtime configuration is accepted for writes.
    async with httpx.AsyncClient(base_url=TEMP_QDRANT, timeout=10) as qdrant:
        created = await qdrant.put("/collections/vision_quality_benchmark",
                                   json={"vectors": {"size": len(next(iter(requests.values()))), "distance": "Cosine"}})
        created.raise_for_status()
        for index, vector in enumerate(list(requests.values())[:25], 1):
            started = time.perf_counter()
            response = await qdrant.put("/collections/vision_quality_benchmark/points",
                                        params={"wait": "true"}, json={"points": [{"id": index, "vector": vector}]})
            response.raise_for_status()
            upserts.append(round((time.perf_counter() - started) * 1000, 3))

    ids = list(vectors)
    result = {
        "reference_sha256": hashlib.sha256(raw_reference).hexdigest(), "panel_comparison": compare(ids, ["A", "B", "D"]),
        "paired_comparison": compare([i for i in ids if "C" in vectors[i]], ["A", "B", "C", "D"]),
        "embedding_ms": {"n": len(elapsed), "p50": nearest_rank(elapsed, .5), "p95": nearest_rank(elapsed, .95)},
        "isolated_upsert_ms": {"n": len(upserts), "p50": nearest_rank(upserts, .5), "p95": nearest_rank(upserts, .95)},
        "search_text_audit": {str(row["id"]): {
            key: {"bytes": len(body.encode()), "sha256": hashlib.sha256(body.encode()).hexdigest(), "words": len(body.split())}
            for key, body in all_text[row["id"]].items()} for row in panel},
    }
    (ROOT / "retrieval.json").write_text(json.dumps(result, ensure_ascii=False, indent=2), encoding="utf-8")
    print(json.dumps({k: result[k] for k in ["embedding_ms", "isolated_upsert_ms"]}), flush=True)


if __name__ == "__main__":
    asyncio.run(main())
