"""Build a reviewable manifest using only bytes that still match the discovery receipt."""

import argparse
import hashlib
import html
import json
import re
from collections import Counter
from pathlib import Path
from urllib.parse import urlsplit


def sha_file(path):
    with path.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def url(value):
    parsed = urlsplit(value or "")
    return html.escape(value, quote=True) if parsed.scheme == "https" and parsed.hostname else "#"


def review(manifest, held, previous, output=None, receipt=None, previous_batches=None):
    discovery_bytes = manifest.read_bytes()
    state = json.loads(discovery_bytes)
    if output is None:
        output = manifest.parent / ("video-review.json" if state["media_type"] == "video" else "image-review.json")
    if output.parent.resolve() != manifest.parent.resolve():
        raise ValueError("Keep the review alongside the discovery manifest and its media cache")
    if previous and previous.resolve() == output.resolve():
        raise ValueError("Write the extended review to a different file")
    if previous_batches and receipt and previous_batches.resolve() == receipt.resolve():
        raise ValueError("Write the extended batch receipt to a different file")
    ready = {}
    holds = {
        key: {"category": row["entry"]["category"], "sha256": row["entry"]["sha256"], "reason": row["reason"]}
        for key, row in (state.get("held_entries") or {}).items()
    }
    for key, entry in (state["entries"] or {}).items():
        digest = entry["sha256"]
        path = manifest.parent / "media" / digest
        if re.fullmatch("[a-f0-9]{64}", digest) and path.is_file() and not path.is_symlink() and sha_file(path) == digest:
            ready[key] = {**entry, "bytes_state": "cached"}
        else:
            holds[key] = {"category": entry["category"], "sha256": entry["sha256"],
                          "reason": held.get(key, "original_not_verified")}
    if previous:
        past = json.loads(previous.read_bytes())
        if past["preset"] != state["preset"] or any(ready.get(key) != item for key, item in (past["entries"] or {}).items()):
            raise ValueError("An earlier reviewed entry is missing or changed")
        ready = {**past["entries"], **ready}
    counts = Counter(entry["category"] for entry in ready.values())
    source_counts = Counter(entry["item"]["source"] for entry in ready.values())
    license_counts = Counter(entry["item"]["license"] for entry in ready.values())
    payload = {**state, "entries": ready, "counts": {theme: counts[theme] for theme in state["targets"]},
               "shortfall": {theme: quota - counts[theme] for theme, quota in state["targets"].items()},
               "source_counts": source_counts, "license_counts": license_counts, "held": holds,
               "discovery_sha256": hashlib.sha256(discovery_bytes).hexdigest()}
    document = json.dumps(payload, ensure_ascii=False, indent=2).encode("utf-8")
    digest = hashlib.sha256(document).hexdigest()
    if receipt:
        keys = list(ready)
        batches = []
        unchanged = len(past["entries"]) if previous else 0
        groups = []
        if previous_batches:
            original = json.loads(previous_batches.read_bytes())
            if not previous or original["approval_sha256"] != sha_file(previous):
                raise ValueError("The earlier batch receipt does not match its reviewed manifest")
            cursor = 0
            for batch in original["batches"]:
                start, take = batch["start"], batch["take"]
                if start != cursor or not 1 <= take <= 200 or batch["source_ids"] != keys[start:start + take]:
                    raise ValueError("The earlier batch boundaries or source IDs do not match")
                groups.append((start, take))
                cursor += take
            if cursor != unchanged:
                raise ValueError("The earlier receipt does not cover its reviewed manifest")
        elif unchanged:
            groups = [(start, min(200, unchanged - start)) for start in range(0, unchanged, 200)]
        groups.extend((start, min(50, len(keys) - start)) for start in range(unchanged, len(keys), 50))
        for start, take in groups:
            batch = keys[start:start + take]
            batches.append({"start": start, "take": take, "source_ids": batch,
                            "sources": dict(Counter(ready[key]["item"]["source"] for key in batch))})
        receipt.write_text(json.dumps({"review": output.name, "approval_sha256": digest,
                                       "status": "pending", "batches": batches}, ensure_ascii=False, indent=2),
                           encoding="utf-8")
    output.write_bytes(document)
    totals = "<table><thead><tr><th>Тема</th><th>Проверено</th><th>Квота</th></tr></thead><tbody>"
    totals += "".join(f"<tr><td>{html.escape(theme)}</td><td>{counts[theme]}</td><td>{quota}</td></tr>"
                      for theme, quota in state["targets"].items())
    totals += "</tbody></table>"
    cards = []
    for key, entry in ready.items():
        item = entry["item"]
        asset = "media/" + entry["sha256"]
        preview = (f'<video controls preload="none"><source src="{asset}" type="{html.escape(entry["original_mime"])}"></video>'
                   if state["media_type"] == "video" else f'<img loading="lazy" src="{asset}" alt="">')
        credit = item["attribution_text"] or item["creator_name"] or "Авторство отсутствует в записи"
        description = item.get("original_description") or ""
        fact = item.get("original_metadata", {}).get("description_provenance", {})
        cards.append(
            f'<article>{preview}<h2>{html.escape(item["original_title"])}</h2>'
            f'<p>{html.escape(entry["category"])} · {html.escape(key)}</p><p>{html.escape(credit)}</p>'
            f'<p><a href="{url(item["source_url"])}">Карточка источника</a> · '
            f'<a href="{url(item["license_url"])}">{html.escape(item["license"])}</a></p>'
            f'<p>Описание · {html.escape(str(fact.get("reuse", "unverified")))}</p>'
            + (f'<p>{html.escape(description)}</p><p>{html.escape(fact.get("license") or "")} · {html.escape(fact.get("attribution") or "")}</p>' if description else "")
            + f'<details><summary>SHA-256 и проверка</summary><code>{entry["sha256"]}</code>'
              f'<p>{html.escape(entry["duplicate_review"])} · AI-индексация ожидает согласования</p></details></article>'
        )
    page = f"""<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>LibraryStroll · Проверка корпуса</title>
<style>
  body{{font:1rem system-ui,sans-serif;margin:2rem auto;padding:0 1rem;max-width:78rem;background:#f7f7f9;color:#21202a}}
  code{{overflow-wrap:anywhere}} table{{border-collapse:collapse}} th,td{{text-align:left;padding:.35rem .8rem;border-bottom:1px solid #d6d3de}}
  section{{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,19rem),1fr));gap:1rem}}
  article{{background:white;border:1px solid #d6d3de;border-radius:.75rem;padding:1rem;min-width:0}}
  img,video{{display:block;width:100%;height:14rem;object-fit:contain;background:#eeeef3}}
  h2{{font-size:1rem;overflow-wrap:anywhere}} a{{color:#473284}} summary{{cursor:pointer}}
</style><main><h1>Проверка корпуса · {html.escape(state["preset"])}</h1>
<p>Доступны {len(ready)} из {sum(state["targets"].values())}. В отложенной группе {len(holds)}. Согласование ожидается.</p>
<p>SHA-256 · <code>{digest}</code></p>{totals}<h2>Работы с проверенными байтами</h2><section>{''.join(cards)}</section></main></html>"""
    output.with_suffix(".html").write_text(page, encoding="utf-8")
    print(json.dumps({"manifest": str(output), "verified": len(ready), "held": len(holds), "counts": counts,
                      "discovery_sha256": payload["discovery_sha256"],
                      "sources": source_counts, "licenses": license_counts, "rejected": Counter((state["rejected"] or {}).values()),
                      "sha256": digest}, ensure_ascii=False))


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("manifest", type=Path)
    parser.add_argument("--pilot-inputs", type=Path)
    parser.add_argument("--previous-review", type=Path)
    parser.add_argument("--previous-batches", type=Path)
    parser.add_argument("--output", type=Path)
    parser.add_argument("--batch-receipt", type=Path)
    args = parser.parse_args()
    held = json.loads(args.pilot_inputs.read_bytes())["skipped"] if args.pilot_inputs else {}
    review(args.manifest, held, args.previous_review, args.output, args.batch_receipt, args.previous_batches)
