"""Exercise stage receipts with SQLite and real upserts in the scratch Qdrant."""
import asyncio
import hashlib
import json
import runpy
import sqlite3
import sys
import time
from contextlib import closing
from pathlib import Path

import httpx

from app.clients.ollama import OllamaClient


ROOT = Path("/study")
COLLECTION = "/collections/vision_pilot_checkpoints"
FULL_JOB_COLLECTION = "/collections/vision_pilot_full_job"
POINT = 1


def identity(value):
    return hashlib.sha256(json.dumps(value, ensure_ascii=False, sort_keys=True).encode()).hexdigest()


def value(db, stage, key):
    row = db.execute("SELECT payload FROM stages WHERE stage = ? AND key = ?", (stage, key)).fetchone()
    return json.loads(row[0]) if row else None


def remember(db, stage, key, payload):
    with db:
        db.execute("INSERT INTO stages VALUES (?, ?, ?) ON CONFLICT(stage, key) DO UPDATE SET payload=excluded.payload",
                   (stage, key, json.dumps(payload, ensure_ascii=False)))


def eligible(db, revision):
    return db.execute("SELECT revision, visible FROM artwork WHERE id=?", (POINT,)).fetchone() == (revision, 1)


async def publish(db, qdrant, revision, embedding_key, vector, *, lose_receipt=False):
    if not eligible(db, revision):
        return "outdated_or_hidden"
    payload = {"revision": revision, "embedding_key": embedding_key}
    reply = await qdrant.put(f"{COLLECTION}/points", params={"wait": "true"},
                             json={"points": [{"id": POINT, "vector": vector, "payload": payload}]})
    reply.raise_for_status()
    if lose_receipt:
        return "interrupted_after_upsert"
    if not eligible(db, revision):
        return "reconcile_current_revision"
    remember(db, "upsert", str(revision), payload)
    return "indexed"


async def time_full_lab_job(client, qdrant, sample, draft):
    vision = runpy.run_path("/audit/vision-pilot-run.py")["ARCHIVED"]
    copy = runpy.run_path("/audit/vision-pilot-proposals.py")
    started = time.perf_counter()
    boundary = started
    stages = {}

    def elapsed(name):
        nonlocal boundary
        end = time.perf_counter()
        stages[name] = round((end - boundary) * 1000, 3)
        boundary = end

    image = (ROOT / sample["inputs"]["normalized"]["file"]).read_bytes()
    assert hashlib.sha256(image).hexdigest() == sample["inputs"]["normalized"]["sha256"]
    elapsed("read_normalized_input_ms")
    result = await vision["vision"](client, image, [], vision["V1_B"], vision["ArtworkMetadata"], "Extract visible metadata.")
    elapsed("vision_ms")
    proposal = await client._assistant_plan(draft["observations"], copy["PROMPT"], copy["Copy"], {},
                                             input_tokens=1840, output_tokens=350)
    assert copy["output_valid"](proposal)
    elapsed("proposal_ms")
    text = " ".join([sample["title"] or "", result.summary, *result.objects])
    elapsed("assemble_ms")
    vector = await client.embed(text)
    elapsed("embedding_ms")
    payload = {"lab_only": True, "source_input_sha256": sample["inputs"]["normalized"]["sha256"]}
    put = await qdrant.put(f"{FULL_JOB_COLLECTION}/points", params={"wait": "true"},
                           json={"points": [{"id": POINT, "vector": vector, "payload": payload}]})
    put.raise_for_status()
    elapsed("upsert_ms")
    return {"artwork_id": sample["id"], **stages, "full_lab_ms": round((time.perf_counter() - started) * 1000, 3)}


async def main():
    # Use an existing verified Vision receipt. No model inference is needed to
    # reuse it after a text-only edit when the Visual prompt consumes no text.
    rows = [json.loads(line) for line in (ROOT / "vision.ndjson").read_text(encoding="utf-8").splitlines()]
    vision = next(row for row in rows if row["key"][1:4] == ["B", "normalized", "none"] and row["result"])
    image_id, _, _, _, pixel_hash, context_hash = vision["key"]
    plan = json.loads((ROOT / "inputs.json").read_bytes())
    models = plan["models"]
    vision_identity = identity([pixel_hash, "oriented-jpeg-1024-v1", 1, "visible-v1-b1",
                                models["qwen3-vl:4b-instruct"], context_hash])
    old_title, updated_title = "Pilot fixture", "Pilot fixture with edited public text"
    embedding_model = models["qwen3-embedding:0.6b"]
    database = ROOT / "checkpoint-lab.sqlite"
    client = OllamaClient()
    events = []
    try:
        drafts = {}
        for artifact in ("proposals-reviewed.ndjson", "proposals.ndjson"):
            for line in (ROOT / artifact).read_text(encoding="utf-8").splitlines():
                row = json.loads(line)
                if row["proposal"]:
                    drafts[row["artwork_id"]] = row
        async with httpx.AsyncClient(base_url="http://library-stroll-vision-pilot-scratch:6333", timeout=10) as qdrant:
            with closing(sqlite3.connect(database)) as db:
                db.executescript("CREATE TABLE IF NOT EXISTS stages (stage TEXT, key TEXT, payload TEXT, PRIMARY KEY(stage,key));"
                                 "CREATE TABLE IF NOT EXISTS artwork (id INT PRIMARY KEY, revision INT, visible INT);"
                                 "INSERT INTO artwork VALUES (1,1,1) ON CONFLICT(id) DO UPDATE SET revision=1, visible=1;")
                remember(db, "vision", vision_identity, vision["result"])
                proposal = drafts.get(image_id)
                if proposal:
                    remember(db, "proposal", identity([proposal["source_sha256"], proposal["observations_sha256"],
                        proposal["model_digest"], proposal["prompt"]]), proposal)
                evidence = value(db, "vision", vision_identity)
                text = old_title + " " + evidence["summary"]
                first_key = identity([embedding_model, "evidence-and-title-v1", text])
                started = time.perf_counter()
                first_vector = await client.embed(text)
                events.append({"stage": "embedding_original", "ms": round((time.perf_counter() - started) * 1000, 3)})
                remember(db, "embedding", first_key, first_vector)
                existing = await qdrant.get(COLLECTION)
                if existing.status_code == 404:
                    (await qdrant.put(COLLECTION, json={"vectors": {"size": len(first_vector), "distance": "Cosine"}})).raise_for_status()
                with db:
                    db.execute("DELETE FROM stages WHERE stage='upsert' AND key='1'")
                events.append(await publish(db, qdrant, 1, first_key, first_vector, lose_receipt=True))
            with closing(sqlite3.connect(database)) as db:
                assert value(db, "upsert", "1") is None
                assert value(db, "embedding", first_key) == first_vector
                events.append(await publish(db, qdrant, 1, first_key, first_vector))
                with db:
                    db.execute("UPDATE artwork SET revision=2 WHERE id=1")
                incremental_started = time.perf_counter()
                assert value(db, "vision", vision_identity) == evidence
                text = updated_title + " " + evidence["summary"]
                second_key = identity([embedding_model, "evidence-and-title-v1", text])
                assert second_key != first_key
                started = time.perf_counter()
                second_vector = await client.embed(text)
                events.append({"stage": "embedding_after_text_edit", "ms": round((time.perf_counter() - started) * 1000, 3)})
                remember(db, "embedding", second_key, second_vector)
                events.append(await publish(db, qdrant, 2, second_key, second_vector))
                incremental_ms = round((time.perf_counter() - incremental_started) * 1000, 3)
                events.append(await publish(db, qdrant, 1, first_key, first_vector))
                with db:
                    db.execute("UPDATE artwork SET revision=3, visible=0 WHERE id=1")
                events.append(await publish(db, qdrant, 3, second_key, second_vector))
                point = (await qdrant.get(f"{COLLECTION}/points/{POINT}")).raise_for_status().json()["result"]
                assert point["payload"] == value(db, "upsert", "2")
                count = (await qdrant.post(f"{COLLECTION}/points/count", json={"exact": True})).raise_for_status().json()["result"]["count"]
                assert count == 1
                assert not eligible(db, point["payload"]["revision"])
                (await qdrant.post(f"{COLLECTION}/points/delete", params={"wait": "true"},
                                   json={"points": [POINT]})).raise_for_status()
                remaining = (await qdrant.post(f"{COLLECTION}/points/count", json={"exact": True})).raise_for_status().json()["result"]["count"]
                assert remaining == 0
        summary = {"source_vision_artwork_id": image_id, "events": events, "point_count": count,
                   "last_point_revision": point["payload"]["revision"], "vision_calls_after_text_edit": 0,
                   "stale_point_excluded_by_sql_guard": True, "points_after_reconcile": remaining,
                   "incremental_text_edit_ms": incremental_ms,
                   "real": ["embedding", "isolated_upsert_and_readback", "sqlite_reopen"],
                   "simulated": ["interruption_after_upsert", "revision_change", "visibility_change"]}
        (ROOT / "checkpoint-results.json").write_text(json.dumps(summary, indent=2), encoding="utf-8")
        sample = next((row for row in plan["images"] if row["id"] in drafts), None)
        if sample and "--replay-only" not in sys.argv:
            async with httpx.AsyncClient(base_url="http://library-stroll-vision-pilot-scratch:6333", timeout=10) as qdrant:
                existing = await qdrant.get(FULL_JOB_COLLECTION)
                if existing.status_code == 404:
                    (await qdrant.put(FULL_JOB_COLLECTION,
                                      json={"vectors": {"size": len(first_vector), "distance": "Cosine"}})).raise_for_status()
                full_job = await time_full_lab_job(client, qdrant, sample, drafts[sample["id"]])
            (ROOT / "full-job.json").write_text(json.dumps(full_job, indent=2), encoding="utf-8")
    finally:
        await client.close()


if __name__ == "__main__":
    asyncio.run(main())
