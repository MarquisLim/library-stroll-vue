"""Paired V1 tests, with a resumable ledger of exact accepted/rejected inputs."""
import asyncio
import hashlib
import json
import runpy
import time
from pathlib import Path

import httpx

from app.clients.ollama import OllamaClient, VisionOutputError
from app.config import settings
from app.schemas.metadata import ArtworkMetadata


ROOT = Path("/study")
ARCHIVED = runpy.run_path("/audit/vision-quality-study.py")


def digest(value):
    return hashlib.sha256(value).hexdigest()


def encode_context(image, kind):
    if kind == "none":
        return {}
    title = image["title"] or ""
    data = {"title": title} if kind == "title" else {
        "title": title, "description": image["description"] or "", "existing_tags": image["tags"],
    }
    return data


async def main():
    plan = json.loads((ROOT / "inputs.json").read_bytes())
    if plan["holdout_executed"] or settings.ollama_vision_model != "qwen3-vl:4b-instruct":
        raise RuntimeError("Expected frozen development setup")
    client = OllamaClient()
    output = ROOT / "vision.ndjson"
    done = set()
    if output.exists():
        done = {tuple(row["key"]) for row in map(json.loads, output.read_text(encoding="utf-8").splitlines())
                if row["error"] != "TimeoutError"}
    try:
        async with httpx.AsyncClient(base_url=settings.ollama_base_url, timeout=10) as monitor:
            models = (await monitor.get("/api/tags")).raise_for_status().json()["models"]
            actual = {m["name"]: m["digest"] for m in models}
            if any(actual.get(name) != identity for name, identity in plan["models"].items()):
                raise RuntimeError("Model digest mismatch")
            with output.open("a", encoding="utf-8") as out:
                for ordinal, image in enumerate(plan["images"]):
                    variants = [("A", "normalized", "none"), ("B", "normalized", "none")]
                    if ordinal % 2:
                        variants.reverse()
                    variants += [("B", "thumb", "none"), ("B", "original", "none")]
                    if image["id"] in plan["context_ids"]:
                        variants += [("B", "normalized", "title"), ("B", "normalized", "full"),
                                     ("A", "normalized", "full")]
                    if "variants" in plan:
                        variants = [tuple(variant) for variant in plan["variants"]]
                        if ordinal % 2:
                            variants.reverse()
                    invalid_image = set()
                    for prompt, input_kind, context_kind in variants:
                        if input_kind not in image["inputs"]:
                            continue
                        item = image["inputs"][input_kind]
                        context = encode_context(image, context_kind)
                        context_bytes = json.dumps(context, ensure_ascii=False, separators=(",", ":")).encode()
                        key = (image["id"], prompt, input_kind, context_kind, item["sha256"], digest(context_bytes))
                        if key in done:
                            continue
                        payload = (ROOT / item["file"]).read_bytes()
                        if digest(payload) != item["sha256"]:
                            raise RuntimeError("Input bytes changed")
                        result = error = None
                        attempts = []
                        started = time.perf_counter()
                        try:
                            if item["sha256"] in invalid_image:
                                error = "known_invalid_input"
                            elif prompt == "A":
                                result = await client.analyze_image(payload, attempts=attempts, **context)
                            else:
                                instructions = "Extract visible metadata."
                                if context:
                                    instructions += "\nUnverified hints: " + context_bytes.decode()
                                result = await ARCHIVED["vision"](client, payload, attempts, ARCHIVED["V1_B"], ArtworkMetadata, instructions)
                        except httpx.HTTPStatusError as exc:
                            status = exc.response.status_code
                            error = "http_" + str(status)
                            if status == 400 and "context size" in exc.response.text.lower():
                                error = "input_context_limit"
                                if not context:
                                    invalid_image.add(item["sha256"])
                        except (VisionOutputError, httpx.HTTPError, TimeoutError, ValueError) as exc:
                            error = exc.reason if isinstance(exc, VisionOutputError) else type(exc).__name__
                        elapsed = round((time.perf_counter() - started) * 1000, 3)
                        record = {"key": key, "dimensions": item["dimensions"], "error": error, "elapsed_ms": elapsed,
                                  "attempts": attempts, "result": result.deduplicated().model_dump() if result else None}
                        out.write(json.dumps(record, ensure_ascii=False) + "\n")
                        out.flush()
                        print(image["id"], prompt, input_kind, context_kind, error or "ok", elapsed, flush=True)
    finally:
        await client.close()


if __name__ == "__main__":
    asyncio.run(main())
