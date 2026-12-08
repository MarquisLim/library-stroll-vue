"""Annotate isolated frame samples, with no video indexing or audio processing."""

import asyncio
import hashlib
import json
import time
from pathlib import Path

import httpx

from app.clients.ollama import OllamaClient
from app.config import settings


async def main():
    root = Path("/video-study")
    frames = json.loads((root / "frames.json").read_bytes())["clips"]
    expected = json.loads(Path("/study/inputs.json").read_bytes())["models"]
    async with httpx.AsyncClient(base_url=settings.ollama_base_url) as monitor:
        actual = {row["name"]: row["digest"] for row in (await monitor.get("/api/tags")).raise_for_status().json()["models"]}
    if actual.get(settings.ollama_vision_model) != expected.get(settings.ollama_vision_model):
        raise RuntimeError("Vision model digest changed")
    client = OllamaClient()
    try:
        results = {}
        for key, clip in frames.items():
            methods = {}
            for method, samples in clip["frames"].items():
                observations = []
                for sample in samples:
                    payload = (root / sample["file"]).read_bytes()
                    if hashlib.sha256(payload).hexdigest() != sample["sha256"]:
                        raise RuntimeError("Frame bytes changed")
                    start = time.perf_counter()
                    analysis = error = None
                    try:
                        analysis = (await client.analyze_image(payload)).model_dump()
                    except (ValueError, TimeoutError, httpx.HTTPError) as exc:
                        error = type(exc).__name__
                    observations.append({**sample, "origin": "vision_on_single_frame", "analysis": analysis,
                                         "error": error, "vision_ms": round((time.perf_counter() - start) * 1000, 3)})
                methods[method] = observations
            results[key] = {"source_sha256": clip["source_sha256"], "methods": methods}
        (root / "observations.json").write_text(json.dumps(results, ensure_ascii=False, indent=2), encoding="utf-8")
    finally:
        await client.close()


if __name__ == "__main__":
    asyncio.run(main())
