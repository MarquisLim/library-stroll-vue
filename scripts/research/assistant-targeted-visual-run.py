import asyncio
import hashlib
import json
import secrets
import sys
import time
from datetime import datetime, timezone
from pathlib import Path

import httpx
from fastapi import FastAPI, HTTPException, Request
import uvicorn

from app.clients.ollama import OllamaClient, VisionOutputError
from app.config import settings
from app.prompts.targeted_visual import PROMPT_VERSION


def encode(value):
    return json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode()


def sha(data):
    return hashlib.sha256(data).hexdigest()


def emit(row):
    print(encode(row).decode(), flush=True)


def integrity():
    headers = {"api-key": settings.qdrant_api_key} if settings.qdrant_api_key else {}
    points = []
    with httpx.Client(base_url=settings.qdrant_url, headers=headers, timeout=10) as client:
        offset = None
        while True:
            payload = {"limit": 100, "with_payload": True, "with_vector": True}
            if offset is not None:
                payload["offset"] = offset
            result = client.post(f"/collections/{settings.qdrant_collection}/points/scroll", json=payload).raise_for_status().json()["result"]
            points.extend(result["points"])
            offset = result["next_page_offset"]
            if offset is None:
                break
    tags = httpx.get(settings.ollama_base_url + "/api/tags", timeout=8).raise_for_status().json()["models"]
    models = {row["name"]: row["digest"] for row in tags}
    digests = {name: models[getattr(settings, "ollama_" + name + "_model")] for name in ("chat", "embedding", "vision")}
    data = json.dumps(sorted(points, key=lambda point: str(point["id"])), sort_keys=True, separators=(",", ":")).encode()
    print(json.dumps({"models": digests, "points": len(points), "qdrant_sha256": sha(data)}))


async def main():
    root = Path("/r4")
    plan_bytes = (root / "plan.json").read_bytes()
    plan = json.loads(plan_bytes.decode("utf-8-sig"))
    gate = json.loads((root / "gate-before.json").read_text(encoding="utf-8-sig"))
    policy = plan["protocol"]
    tasks = {row["id"]: row for row in plan["tasks"]}
    if (gate["plan_sha256"] != sha(plan_bytes) or plan["holdout_executed"] or len(tasks) > policy["max_panel_calls_per_variant"]
            or policy["prompt_version"] != PROMPT_VERSION or any(len(row["chosen"]) > 3 for row in plan["cases"])):
        raise RuntimeError("Unapproved plan")
    prior = Path("/study/originals")
    client = OllamaClient()
    async with httpx.AsyncClient(base_url=settings.ollama_base_url, timeout=8.0) as monitor:
        async def model_digest():
            models = (await monitor.get("/api/tags")).raise_for_status().json()["models"]
            digest = next(m["digest"].removeprefix("sha256:") for m in models if m["name"] == settings.ollama_vision_model)
            if digest != plan["model_digest"]:
                raise RuntimeError("Model digest changed")
            return digest

        async def resident():
            try:
                models = (await monitor.get("/api/ps")).raise_for_status().json()["models"]
                model = next((m for m in models if m["name"] == settings.ollama_vision_model), None)
                return {"state": "cold" if model is None else "warm", "ram_bytes": None if model is None else model.get("size"),
                        "vram_bytes": None if model is None else model.get("size_vram")}
            except (httpx.HTTPError, ValueError, KeyError):
                return {"state": "unavailable", "ram_bytes": None, "vram_bytes": None}

        digest = await model_digest()
        emit({"kind": "manifest", "plan_sha256": gate["plan_sha256"], "prompt": PROMPT_VERSION, "model_digest": digest, "tasks": len(tasks)})

        async def assess(row, variant, timeout):
            begin = time.monotonic()
            started_at = datetime.now(timezone.utc).isoformat(timespec="milliseconds")
            record, error, attempts, observed_size = None, None, [], 0
            if gate["approved"].get(row["id"]) != sha(encode(row["identity"])):
                error = "access_gate"
            else:
                path = prior / (row["alias"] + ".image")
                image = path.read_bytes()
                observed_size = len(image)
                if sha(image) != row["identity"]["original_sha256"]:
                    error = "changed_original"
                else:
                    try:
                        async with asyncio.timeout(timeout):
                            judgment = await client.verify_visual_condition(image, row["condition"],
                                                                             hints=row["hints"] if variant == "E" else None, attempts=attempts)
                        if sha(path.read_bytes()) != row["identity"]["original_sha256"]:
                            error = "changed_original"
                        else:
                            record = {"identity":row["identity"], "condition":row["condition"], "judgment":judgment.model_dump(),
                                      "prompt_version":PROMPT_VERSION, "model_digest":digest, "mode":variant, "started_at":started_at}
                            record["sha256"] = sha(encode(record))
                    except TimeoutError:
                        error = "time_budget"
                    except (OSError, httpx.HTTPError, VisionOutputError) as exc:
                        error = exc.reason if isinstance(exc, VisionOutputError) else type(exc).__name__
            return {"id":row["id"], "variant":variant, "record":record, "error":error, "attempts":attempts, "image_bytes":observed_size,
                    "prompt_bytes":len(encode({"condition":row["condition"], **({"unverified_prior_hints":row["hints"]} if variant=="E" else {})})),
                    "elapsed_ms":round((time.monotonic()-begin)*1000, 3), "started_at":started_at}

        # One request envelope for a bounded frozen window. This route exists only in the loopback research process.
        api = FastAPI()
        token = secrets.token_urlsafe(24)
        cases = {row["id"]:row["chosen"] for row in plan["cases"]}
        for case in policy["diagnostics"]:
            cases[case["id"]] = [row["id"] for row in tasks.values() if row["case_id"] == case["id"]]

        @api.post("/verify")
        async def verify(request: Request):
            if request.client.host != "127.0.0.1" or not secrets.compare_digest(request.headers.get("X-Probe-Key", ""), token):
                raise HTTPException(404)
            body = await request.json()
            case, variant, budget = body["case"], body["variant"], body["budget"]
            if case not in policy["http_cases"] or variant not in ("D","E") or budget not in policy["budgets"]:
                raise HTTPException(422)
            start = time.monotonic()
            last = start + policy["timeout_ms_per_request"] / 1000
            checked = []
            for lookup in cases[case][:budget]:
                remaining = last - time.monotonic()
                if remaining <= 0:
                    break
                checked.append(await assess(tasks[lookup],variant,min(remaining,policy["timeout_ms_per_call"]/1000)))
            return {"rows":checked, "remaining_unchecked":min(budget,len(cases[case]))-len(checked),
                    "server_ms":round((time.monotonic()-start)*1000,3)}

        server = uvicorn.Server(uvicorn.Config(api, host="127.0.0.1", port=18047, log_level="error", lifespan="off"))
        runner = asyncio.create_task(server.serve())
        try:
            while not server.started and not runner.done():
                await asyncio.sleep(0.02)
            if not server.started:
                raise RuntimeError("Could not bind the loopback audit server")
            async with httpx.AsyncClient(base_url="http://127.0.0.1:18047",timeout=12) as wire:
                for pass_no in (0,1):
                    for case in policy["http_cases"]:
                        for variant in (("D","E") if pass_no == 0 else ("E","D")):
                            pre = await resident()
                            start = time.monotonic()
                            response = await wire.post("/verify", headers={"X-Probe-Key":token}, json={"case":case,"variant":variant,"budget":3})
                            elapsed = round((time.monotonic()-start)*1000,3)
                            emit({"kind":"http","case":case,"variant":variant,"pass":pass_no,"http":response.status_code,"wall_ms":elapsed,
                                  "first_worker_request":pass_no==0 and case==policy["http_cases"][0] and variant=="D",
                                  "model_before":pre, **response.raise_for_status().json()})
            for index,row in enumerate(tasks.values()):
                for variant in (("D","E") if index%2 == 0 else ("E","D")):
                    emit({"kind":"analysis", **await assess(row,variant,policy["timeout_ms_per_call"]/1000)})
            emit({"kind":"completed","analyses":len(tasks)*2,"digest":await model_digest(),"resident":await resident()})
        finally:
            server.should_exit = True
            await runner
            await client.close()


if __name__ == "__main__":
    if "--integrity" in sys.argv:
        integrity()
    else:
        asyncio.run(main())
