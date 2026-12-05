import asyncio
import hashlib
import json
import sys
import time
from datetime import datetime, timezone
from pathlib import Path

import httpx

from app.clients.ollama import OllamaClient, VisionOutputError
from app.config import settings
from app.prompts.typed_visual import PROMPT_VERSION


def encode(value):
    return json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode()


def sha(data):
    return hashlib.sha256(data).hexdigest()


def emit(row):
    print(encode(row).decode(), flush=True)


async def main():
    root = Path("/study")
    plan_bytes = (root / "inputs.json").read_bytes()
    plan = json.loads(plan_bytes.decode("utf-8-sig"))
    if len(plan["images"]) != 47 or plan["holdout_executed"]:
        raise RuntimeError("Invalid development panel")
    images = plan["images"][:3] if "--resource-probe" in sys.argv else plan["images"]
    client = OllamaClient()
    async with httpx.AsyncClient(base_url=settings.ollama_base_url, timeout=8.0) as monitor:
        async def digest():
            result = (await monitor.get("/api/tags")).raise_for_status().json()["models"]
            observed = next(m["digest"].removeprefix("sha256:") for m in result if m["name"] == settings.ollama_vision_model)
            if observed != plan["vision_digest"].removeprefix("sha256:"):
                raise RuntimeError("Vision model digest differs from the frozen model")
            return observed

        model_digest = await digest()
        emit({"kind": "manifest", "inputs_sha256": sha(plan_bytes), "prompt_version": PROMPT_VERSION,
              "model": settings.ollama_vision_model, "digest": model_digest, "cases": len(images)})
        try:
            for index, item in enumerate(images):
                image = (root / "originals" / (item["alias"] + ".image")).read_bytes()
                if sha(image) != item["original_sha256"]:
                    raise RuntimeError("Original bytes changed")
                for variant in (["C", "D"] if index % 2 == 0 else ["D", "C"]):
                    hints = item["hints"] if variant == "D" else None
                    attempts = []
                    started_at = datetime.now(timezone.utc).isoformat(timespec="milliseconds")
                    start = time.perf_counter()
                    record = None
                    error = None
                    try:
                        result = await client.analyze_typed_image(image, hints=hints, attempts=attempts)
                        record = {key: item[key] for key in ("artwork_id", "media_uuid", "revision", "original_sha256", "v1_sha256")}
                        record.update({"analysis_at": datetime.now(timezone.utc).isoformat(timespec="seconds"), "schema_version": 2,
                                       "prompt_version": PROMPT_VERSION, "model": settings.ollama_vision_model,
                                       "model_digest": model_digest, "source": "vision_image", "variant": variant,
                                       "facts": result.model_dump(mode="json")})
                        record["result_sha256"] = sha(encode(record))
                    except (TimeoutError, httpx.HTTPError, VisionOutputError) as exc:
                        error = exc.reason if isinstance(exc, VisionOutputError) else type(exc).__name__
                    emit({"kind": "analysis", "alias": item["alias"], "artwork_id": item["artwork_id"], "variant": variant,
                          "record": record, "error": error, "attempts": attempts, "image_bytes": len(image),
                          "base64_bytes": ((len(image) + 2) // 3) * 4, "hints_bytes": len(encode(hints)) if hints is not None else 0,
                          "started_at": started_at, "elapsed_ms": round((time.perf_counter() - start) * 1000, 3),
                          "record_bytes": len(encode(record)) if record is not None else 0})
                if (index + 1) % 10 == 0 or index + 1 == len(images):
                    try:
                        models = (await monitor.get("/api/ps")).raise_for_status().json()["models"]
                        vision = next((m for m in models if m["name"] == settings.ollama_vision_model), {})
                        emit({"kind": "resident", "after_images": index + 1, "size_bytes": vision.get("size"),
                              "size_vram_bytes": vision.get("size_vram")})
                    except (httpx.HTTPError, ValueError, KeyError):
                        emit({"kind": "resident", "after_images": index + 1, "size_bytes": None, "size_vram_bytes": None})
        finally:
            await client.close()
        emit({"kind": "completed", "analyses": 2 * len(images), "digest": await digest()})


if __name__ == "__main__":
    asyncio.run(main())
