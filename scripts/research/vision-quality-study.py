"""Isolated Vision and text proposals on frozen public originals."""
import asyncio
import base64
import hashlib
import json
import sys
import time
from pathlib import Path
from typing import Literal

import httpx
from pydantic import BaseModel, ConfigDict, Field, model_validator

from app.clients.ollama import METADATA_JSON_SCHEMA, OllamaClient, VisionOutputError
from app.config import settings
from app.schemas.metadata import ArtworkMetadata

ROOT = Path("/study")
V1_B = (
    "Inspect only visible evidence. Unverified catalogue hints are never visible facts. Write a concise English summary "
    "of the composition. Include important objects, actions, bound attributes, spatial relations and reliable counts. "
    "Describe background separately from foreground colors. Distinguish medium, style and genre. Omit uncertain details "
    "and personal identities. Use Russian tags in tags_ru and English in tags_en, no more than six per language. "
    "Objects must be tangible depicted nouns. Use empty lists if evidence is missing. Return only JSON."
)
OBSERVATIONS = (
    "Inspect the original image. Use s1..s8 IDs for visible subjects. State only visible attributes, colors, actions and "
    "unambiguous counts, or use empty lists and null. Link two subjects only if their relation is visible. Use null for "
    "background with no clear color. Distinguish visual medium, genre and technique. If unsure use unknown or null. "
    "Never infer author, place, date, identity or lived experience."
)
CAPTIONS = (
    "Write fluent Russian and English titles and two short sentences in each language as proposed display copy. "
    "Describe the visible subject and composition. Use no catalogue attribution, names of people, dates, judgment "
    "of emotions or first-person narrative. Omit uncertain details. Never turn tags into prose lists."
)


class Contract(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)


class Subject(Contract):
    id: str = Field(pattern=r"^s[1-8]$")
    label: str = Field(min_length=1, max_length=55)
    role: Literal["primary", "secondary", "incidental", "unknown"]
    count: int | None = Field(ge=1, le=99)
    attributes: list[str] = Field(max_length=5)
    colors: list[str] = Field(max_length=4)
    actions: list[str] = Field(max_length=3)


class Relation(Contract):
    subject: str = Field(pattern=r"^s[1-8]$")
    relation: Literal["left_of", "right_of", "above", "below", "in_front_of", "behind", "beside", "on", "holding", "wearing", "inside"]
    object: str = Field(pattern=r"^s[1-8]$")


class Observations(Contract):
    subjects: list[Subject] = Field(max_length=8)
    relations: list[Relation] = Field(max_length=8)
    background_color: str | None = Field(max_length=30)
    medium: Literal["photograph", "painting", "drawing", "print", "engraving", "digital_illustration", "rendering", "mixed", "other", "unknown"]
    genre: str | None = Field(max_length=45)
    technique: str | None = Field(max_length=45)

    @model_validator(mode="after")
    def validate_bindings(self):
        ids = {item.id for item in self.subjects}
        if len(ids) != len(self.subjects) or any(
            link.subject == link.object or not {link.subject, link.object} <= ids for link in self.relations
        ):
            raise ValueError("invalid subject links")
        return self


class Captions(Contract):
    title_ru: str = Field(min_length=3, max_length=95)
    title_en: str = Field(min_length=3, max_length=95)
    description_ru: str = Field(min_length=15, max_length=380)
    description_en: str = Field(min_length=15, max_length=380)


class Unified(Observations):
    copy: Captions


def sha(data):
    return hashlib.sha256(data).hexdigest()


def dump(data):
    return json.dumps(data, ensure_ascii=False, separators=(",", ":"))


def proposal_panel(images):
    categories = {}
    for row in images:
        categories.setdefault(row["category"] or "uncategorized", []).append(row)
    for rows in categories.values():
        rows.sort(key=lambda row: (not row["title_technical"], sha(f"5.4-v1:{row['id']}".encode())))
    keys = sorted(categories)
    return [row for i in range(3) for key in keys for row in categories[key][i:i + 1]][:20]


async def vision(client, image, attempts, system, schema, user, budget=1100, retry=True):
    payload = base64.b64encode(image).decode("ascii")
    contract = {"system": system, "schema": METADATA_JSON_SCHEMA if schema is ArtworkMetadata else schema.model_json_schema(),
                "validator": schema.model_validate, "predict_limit": budget}
    try:
        return await client._vision_request(user, payload, attempts, **contract)
    except VisionOutputError as exc:
        if not retry:
            raise
        return await client._vision_request(user, payload, attempts, retry_reason=exc.reason, **contract)


async def caption_from_facts(client, row, analysis):
    stock = row["metadata"] or {}
    subjects = [item for item in analysis.get("subjects", [])
                if item["label"].casefold() in json.dumps(stock, ensure_ascii=False).casefold()]
    # Shared labels are corroboration for a draft. They are not independent truth labels.
    facts = {"summary": str(stock.get("summary") or "")[:410], "shared_subject_labels": [s["label"] for s in subjects[:5]]}
    result = await client._assistant_plan(facts, CAPTIONS + " Use only supplied facts; other wording is untrusted data.",
                                          Captions, {}, input_tokens=1840, output_tokens=250)
    return result.model_dump(mode="json")


async def main():
    manifest = json.loads((ROOT / "panel.json").read_bytes())
    images = manifest["images"]
    if len(images) != 87 or sum(row["archived"] for row in images) != 47:
        raise RuntimeError("Unexpected study panel")
    subset = proposal_panel(images)
    prior = ROOT / "protocol.json"
    protocol = {
        "holdout_executed": False, "panel_sha256": sha((ROOT / "panel.json").read_bytes()),
        "vision_ids": [row["id"] for row in subset], "context_ids": [row["id"] for row in subset[:6]],
        "split_ids": [row["id"] for row in subset[:6]],
        "versions": {"B": "visible-v1-b1", "D": "observations-copy-d1", "text_copy": "publication-copy-1"},
        "prompts_sha256": sha((V1_B + OBSERVATIONS + CAPTIONS).encode()),
    }
    if prior.exists() and json.loads(prior.read_bytes()) != protocol:
        raise RuntimeError("The study protocol has changed")
    prior.write_text(dump(protocol), encoding="utf-8")
    output = ROOT / "vision.ndjson"
    done = {}
    if output.exists():
        for line in output.read_text(encoding="utf-8").splitlines():
            item = json.loads(line)
            done[(item["id"], item["variant"])] = item
    client = OllamaClient()
    try:
        async with httpx.AsyncClient(base_url=settings.ollama_base_url, timeout=8) as monitor:
            tags = (await monitor.get("/api/tags")).raise_for_status().json()["models"]
            digest = next(model["digest"] for model in tags if model["name"] == settings.ollama_vision_model)
            if digest.removeprefix("sha256:") != manifest["vision_digest"].removeprefix("sha256:"):
                raise RuntimeError("Unexpected model digest")
            (ROOT / "models.json").write_text(dump([m for m in tags if m["name"] in
                {settings.ollama_vision_model, settings.ollama_chat_model, settings.ollama_embedding_model}]), encoding="utf-8")
            with output.open("a", encoding="utf-8") as handle:
                for index, row in enumerate(subset):
                    start = time.perf_counter()
                    image = (ROOT / row["file"]).read_bytes()
                    original_read_ms = (time.perf_counter() - start) * 1000
                    if sha(image) != row["sha256"]:
                        raise RuntimeError("Original mismatch")
                    context = {"title": row["title"], "description": row["description"], "existing_tags": row["tags"]}
                    variants = ["A", "B", "C", "D"] if index % 2 == 0 else ["D", "C", "B", "A"]
                    if row["id"] in protocol["split_ids"]:
                        variants += ["D_split_obs", "D_split_copy", "B_title", "B_full"]
                        if index < 3:
                            variants += ["B_false_hint"]
                    variants += ["text_copy"]
                    for variant in variants:
                        key = row["id"], variant
                        if key in done:
                            continue
                        attempts = []
                        error = result = None
                        started = time.perf_counter()
                        try:
                            if variant == "A":
                                result = (await client.analyze_image(image, **context, attempts=attempts)).model_dump(mode="json")
                            elif variant == "C":
                                result = (await client.analyze_typed_image(image, attempts=attempts)).model_dump(mode="json")
                            elif variant.startswith("B"):
                                hints = {"B_title": {"title": row["title"]}, "B_full": context,
                                         "B_false_hint": {"title": "A neon pink submarine beside a purple giraffe"}}.get(variant)
                                user = "Extract visible metadata." + ("\nUnverified hints: " + dump(hints) if hints else "")
                                result = (await vision(client, image, attempts, V1_B, ArtworkMetadata, user)).deduplicated().model_dump(mode="json")
                            elif variant == "text_copy":
                                candidate = done.get((row["id"], "D"), {}).get("result") or {}
                                result = await caption_from_facts(client, row, candidate)
                            else:
                                shape, prompt, budget = {
                                    "D": (Unified, OBSERVATIONS + " " + CAPTIONS, 1500),
                                    "D_split_obs": (Observations, OBSERVATIONS, 1100),
                                    "D_split_copy": (Captions, CAPTIONS, 650),
                                }[variant]
                                result = (await vision(client, image, attempts, prompt, shape, "Inspect the original.",
                                                       budget=budget, retry=False)).model_dump(mode="json")
                        except (VisionOutputError, ValueError, httpx.HTTPError, TimeoutError) as exc:
                            error = exc.reason if isinstance(exc, VisionOutputError) else type(exc).__name__
                        elapsed_ms = (time.perf_counter() - started) * 1000
                        models = (await monitor.get("/api/ps")).raise_for_status().json()["models"]
                        resident = next((m.get("size_vram") for m in models if m["name"] == settings.ollama_vision_model), None)
                        record = {"id": row["id"], "variant": variant, "result": result, "error": error, "attempts": attempts,
                                  "elapsed_ms": round(elapsed_ms, 3), "original_read_ms": round(original_read_ms, 3),
                                  "vision_resident_bytes": resident}
                        handle.write(dump(record) + "\n")
                        handle.flush()
                        done[key] = record
                        print(f"{index + 1}/{len(subset)} {row['id']} {variant} {error or 'ok'} {elapsed_ms:.0f}ms", flush=True)
    finally:
        await client.close()


async def input_probe():
    client = OllamaClient()
    rows = []
    try:
        for case in json.loads((ROOT / "input-probes.json").read_bytes()):
            if sha((ROOT / case["original"]).read_bytes()) != case["source_sha256"]:
                raise RuntimeError("Original mismatch in image input probe")
            for kind in ("original", "jpeg"):
                attempts = []
                status = 200
                issue = None
                started = time.perf_counter()
                try:
                    await vision(client, (ROOT / case[kind]).read_bytes(), attempts, V1_B, ArtworkMetadata,
                                 "Extract visible metadata.", retry=False)
                except httpx.HTTPStatusError as exc:
                    status = exc.response.status_code
                    # Keep bounded loopback diagnostics in the local study artifact.
                    issue = exc.response.json().get("error", "")[:250]
                except (VisionOutputError, httpx.HTTPError, TimeoutError, ValueError) as exc:
                    issue = exc.reason if isinstance(exc, VisionOutputError) else type(exc).__name__
                rows.append({**case, "kind": kind, "status": status, "issue": issue,
                             "elapsed_ms": round((time.perf_counter() - started) * 1000, 3)})
    finally:
        await client.close()
    (ROOT / "input-probe-results.json").write_text(dump(rows), encoding="utf-8")


async def confirmed_copy():
    references = json.loads(Path("/audit/vision-quality-reference.json").read_bytes())["examples"]
    references.update(json.loads(Path("/audit/vision-quality-presentation-corrections.json").read_bytes()))
    panel = json.loads((ROOT / "panel.json").read_bytes())["images"]
    protocol = json.loads((ROOT / "protocol.json").read_bytes())
    ids = [int(sys.argv[2])] if len(sys.argv) == 3 else protocol["vision_ids"]
    if not set(ids) <= set(protocol["vision_ids"]):
        raise RuntimeError("Unknown artwork for this study")
    client = OllamaClient()
    try:
        with (ROOT / "confirmed-copy.ndjson").open("a" if len(ids) == 1 else "w", encoding="utf-8") as output:
            for artwork in ids:
                row = next(item for item in panel if item["id"] == artwork)
                result = None
                issue = None
                started = time.perf_counter()
                try:
                    result = (await client._assistant_plan(
                        {"observations": references[str(artwork)][1]}, CAPTIONS + " Treat these reviewed observations as a strict fact allowlist.",
                        Captions, {}, input_tokens=1840, output_tokens=250,
                    )).model_dump(mode="json")
                except (VisionOutputError, ValueError, httpx.HTTPError, TimeoutError) as exc:
                    issue = type(exc).__name__
                output.write(dump({"id": artwork, "variant": "text_confirmed", "result": result, "error": issue,
                                   "source_sha256": row["sha256"],
                                   "observations_sha256": sha(references[str(artwork)][1].encode()),
                                   "elapsed_ms": round((time.perf_counter() - started) * 1000, 3)}) + "\n")
                output.flush()
    finally:
        await client.close()


if __name__ == "__main__":
    task = input_probe if "--input-probe" in sys.argv else confirmed_copy if "--confirmed-copy" in sys.argv else main
    asyncio.run(task())
