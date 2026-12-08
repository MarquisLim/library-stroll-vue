"""Development-only text and indexing comparison using a temporary Qdrant container."""

import asyncio
import hashlib
import json
import re
import runpy
import time
import uuid
from pathlib import Path

import httpx
import numpy as np

from app.clients.ollama import OllamaClient
from app.config import settings


ROOT = Path("/study")
QA = "http://library-stroll-expansion-qdrant:6333"
COLLECTION = "/collections/expansion_pilot_only"
TEXT = runpy.run_path("/audit/vision-pilot-retrieval.py")["variants"]
AUTHORING = runpy.run_path("/audit/vision-pilot-proposals.py")
DEVELOPMENT_QUERIES = [
    ("bird perched on a branch", "birds"), ("птица рядом с водой", "birds"),
    ("portrait of a man", "men"), ("портрет женщины", "women"),
    ("a train or railway locomotive", "vehicles"), ("спорт и движение", "sports"),
    ("ceramic bowl or vase", "objects"),
]


def stable_digest(text):
    return hashlib.sha256(text.encode()).hexdigest()


def write_json(path, value):
    tmp = path.with_suffix(".tmp")
    tmp.write_text(json.dumps(value, ensure_ascii=False, indent=2), encoding="utf-8")
    tmp.replace(path)


def make_row(image, item, visual):
    title = item["original_title"]
    categories = item["original_tags"][:12]
    legacy_description = "\n".join(filter(None, [
        title,
        "Автор оригинала: " + item["creator_name"] if item["creator_name"] else "",
        "Дата: " + item["creation_date"] if item["creation_date"] else "",
        "Техника: " + item["medium"] if item["medium"] else "",
        "Предметы и классификация: " + ", ".join(categories) if categories else "",
        "Источник: " + item["source_url"], "Лицензия: " + item["license"], item["attribution_text"],
    ]))
    technical = bool(re.search(r"\b(?:IMG|DSC|PXL)[-_ ]?\d+\b|\.[a-z]{2,4}$", title, re.I))
    row = {"title": title, "description": legacy_description, "tags": item["original_tags"], "metadata": visual,
           "title_technical": technical, "provenance": {"attribution_text": item["attribution_text"],
           "creator_name": item["creator_name"], "original_date": item["creation_date"], "original_medium": item["medium"]}}
    variants = TEXT(row, None)
    return {"A": variants["A"], "B": variants["C"], "C": variants["D"]}, technical


async def embed_one(ollama, text, cache):
    key = stable_digest(text)
    if key not in cache:
        started = time.perf_counter()
        vector = await ollama.embed(text)
        cache[key] = {"vector": vector, "embed_ms": round((time.perf_counter() - started) * 1000, 3)}
    return cache[key]


async def draft(ollama, image, item, visual, technical):
    notes = {"observations": str(visual["summary"] or "")[:350], "objects": (visual["objects"] or [])[:6]}
    usage = {}
    start = time.perf_counter()
    result = None
    failure = None
    try:
        async with asyncio.timeout(8):
            copy = await ollama._assistant_plan(notes, AUTHORING["PROMPT"], AUTHORING["Copy"], usage,
                                                input_tokens=1840, output_tokens=350)
        if not AUTHORING["output_valid"](copy):
            raise ValueError("copy validation")
        board = item["source"] in {"met", "artic", "smithsonian"}
        result = {"display_title": {"ru": copy.title_ru, "en": copy.title_en} if technical and not board
                  else {"ru": item["original_title"], "en": item["original_title"]},
                  "description": {"ru": copy.description_ru, "en": copy.description_en},
                  "tags_ru": copy.tags_ru, "tags_en": copy.tags_en}
    except (ValueError, TimeoutError, httpx.HTTPError) as error:
        failure = type(error).__name__
    return {"id": image["id"], "input_sha256": image["inputs"]["normalized"]["sha256"],
            "prompt": "publication-proposal-v1", "status": "pending_review" if result else "rejected",
            "ms": round((time.perf_counter() - start) * 1000, 3), "failure": failure, "proposal": result}


def rankings(records, vectors, queries):
    output = []
    for name, vector, expected in queries:
        row = {"query": name, "known": sorted(expected), "rank": {}}
        for variant in ("A", "B", "C"):
            candidates = [item for item in records if item["variant"] == variant]
            table = np.asarray([vectors[item["text_sha256"]]["vector"] for item in candidates], dtype=np.float32)
            cosine = table @ vector / np.maximum(np.linalg.norm(table, axis=1) * np.linalg.norm(vector), 1e-9)
            order = sorted(range(len(candidates)), key=lambda index: (-float(cosine[index]), candidates[index]["id"]))
            row["rank"][variant] = [candidates[index]["id"] for index in order[:10]]
        output.append(row)
    return output


async def main():
    plan = json.loads((ROOT / "inputs.json").read_bytes())
    manifest = json.loads(Path("/corpus/manifest.json").read_bytes())
    vision_rows = [json.loads(line) for line in (ROOT / "vision.ndjson").read_text(encoding="utf-8").splitlines()]
    results = {row["key"][0]: row for row in vision_rows if row["key"][1] == "B" and row["result"] is not None}
    if not results:
        raise RuntimeError("No valid Vision B observations")
    cache_path = ROOT / "scratch-embeddings.json"
    cache = json.loads(cache_path.read_bytes()) if cache_path.exists() else {}
    ollama = OllamaClient()
    records = []
    proposals = []
    images = {row["id"]: row for row in plan["images"] if row["id"] in results}
    try:
        async with httpx.AsyncClient(base_url=settings.ollama_base_url, timeout=15) as client:
            models = (await client.get("/api/tags")).raise_for_status().json()["models"]
        actual = {row["name"]: row["digest"] for row in models}
        if any(actual.get(name) != digest for name, digest in plan["models"].items()):
            raise RuntimeError("The model configuration no longer matches the Vision pilot")
        async with httpx.AsyncClient(base_url=QA, timeout=20, trust_env=False) as scratch:
            index = await scratch.get(COLLECTION)
            if index.status_code == 404:
                (await scratch.put(COLLECTION, json={"vectors": {"size": 1024, "distance": "Cosine"}})).raise_for_status()
            else:
                index.raise_for_status()
            for image in images.values():
                key = image["id"]
                item = manifest["entries"][key]["item"]
                vision = results[key]["result"]
                variants, technical = make_row(image, item, vision)
                for variant, text in variants.items():
                    text_sha = stable_digest(text)
                    embedding = await embed_one(ollama, text, cache)
                    vector = embedding["vector"]
                    point = str(uuid.uuid5(uuid.NAMESPACE_URL, f"library-stroll-expansion:{key}:{variant}"))
                    payload = {"variant": variant, "source_id": key, "text_sha256": text_sha}
                    started = time.perf_counter()
                    (await scratch.put(COLLECTION + "/points", params={"wait": "true"},
                                       json={"points": [{"id": point, "vector": vector, "payload": payload}]})).raise_for_status()
                    records.append({"id": key, "variant": variant, "point": point, "text_sha256": text_sha,
                                    "text_bytes": len(text.encode()), "embedding_ms": embedding["embed_ms"],
                                    "upsert_ms": round((time.perf_counter() - started) * 1000, 3)})
                if len(proposals) < 5:
                    proposals.append(await draft(ollama, image, item, vision, technical))
                write_json(cache_path, cache)
                print(key, len(records), flush=True)
            count = (await scratch.post(COLLECTION + "/points/count", json={"exact": True})).raise_for_status().json()["result"]["count"]
            if count != len(records):
                raise RuntimeError("Scratch point count differs from the pilot receipt")
        queries = [(text, {key for key, image in images.items() if image["category"] == category})
                   for text, category in DEVELOPMENT_QUERIES]
        for image in list(images.values())[:4]:
            queries.append((image["title"], {image["id"]}))
            if image["author"]:
                targets = {key for key, other in images.items() if other["author"] == image["author"]}
                queries.append((image["author"], targets))
        embedded = [(text, np.array((await embed_one(ollama, text, cache))["vector"]), targets)
                    for text, targets in queries if targets]
        write_json(ROOT / "retrieval-summary.json", {"sample": len(images), "scratch_points": count,
                   "total_index_job_measured": False, "rows": records, "proposals": proposals,
                   "ranks": rankings(records, cache, embedded)})
    finally:
        await ollama.close()


if __name__ == "__main__":
    asyncio.run(main())
