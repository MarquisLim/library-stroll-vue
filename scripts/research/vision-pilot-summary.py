"""Summarize paired attempts and render the manifest and proposals for review."""
import argparse
import hashlib
import html
import json
import math
from collections import Counter
from pathlib import Path
from urllib.parse import urlparse


ROOT = Path("/study")
PREVIOUS = Path("/previous")


def rows(name):
    return [json.loads(line) for line in (ROOT / name).read_text(encoding="utf-8-sig").splitlines() if line.strip()]


def percentiles(values):
    sequence = sorted(values)
    return {"n": len(sequence), **{f"p{p}": sequence[math.ceil(p * len(sequence) / 100) - 1]
                                  if sequence else None for p in (50, 95)}}


def h(value):
    return html.escape(str(value if value is not None else "Не указано"))


def link(url, name):
    return f'<a href="{h(url)}">{h(name)}</a>' if url and urlparse(url).scheme == "https" else h(name)


def html_page(name, title, note, body):
    (ROOT / name).write_text(f"""<!doctype html><html lang="ru"><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1"><title>{h(title)}</title>
<style>body{{font:16px system-ui;margin:24px auto;padding:0 16px;max-width:1040px;color:#1e293b;background:#faf9f6}}
article{{background:white;padding:16px;margin:14px 0;border:1px solid #d6d3d1;border-radius:12px;overflow-wrap:anywhere}}
img{{max-width:min(100%,360px);max-height:240px;object-fit:contain}} a{{color:#06449b}}code{{overflow-wrap:anywhere}}
</style><h1>{h(title)}</h1><p>{h(note)}</p>{body}</html>""", encoding="utf-8")


def main():
    original_attempts = rows("vision.ndjson")
    effective = {tuple(row["key"]): row for row in original_attempts}
    measures = {}
    for _, prompt, graphic, context, _, _ in effective:
        key = ":".join([prompt, graphic, context])
        if key in measures:
            continue
        segment = [r for k, r in effective.items() if k[1:4] == (prompt, graphic, context)]
        measures[key] = {"n": len(segment), "valid": sum(row["result"] is not None for row in segment),
                         "errors": Counter(row["error"] for row in segment if row["error"]),
                         "valid_ms": percentiles(row["elapsed_ms"] for row in segment if row["result"]),
                         "vision_requests": sum(len(row["attempts"]) for row in segment)}
    source = ROOT / "pilot-manifest.json"
    manifest_bytes = source.read_bytes()
    manifest = json.loads(manifest_bytes)
    groups = Counter(x["category"] for x in manifest["entries"].values())
    manifest_rows = []
    for entry in manifest["entries"].values():
        item = entry["item"]
        manifest_rows.append(f'<article><h2>{h(entry["category"])} · {h(item["original_title"])}</h2>'
                             f'<p>{link(item["source_url"], item["source"])} · {link(item["license_url"], item["license"])}'
                             f' · {h(item["creator_name"])}</p><p>{h(item["attribution_text"])}</p>'
                             f'<p>{link(item["media_url"], "Оригинал")} · {h(entry["dimensions"])} · '
                             f'критерий темы {h(entry["query"])} · AI-индексация ожидает решения</p>'
                             f'<code>{h(entry["sha256"])}</code></article>')
    manifest_sha = hashlib.sha256(manifest_bytes).hexdigest()
    html_page("manifest-review.html", "Пилот Vision · источники для согласования",
              f"{len(manifest_rows)}/50. Снимок SHA-256 {manifest_sha}. Импорт не выполнялся.", "\n".join(manifest_rows))

    panel = {r["id"]: r for r in json.loads((PREVIOUS / "panel.json").read_bytes())["images"]}
    chat = {row["artwork_id"]: row for row in rows("proposals.ndjson")}
    reviewed = {row["artwork_id"]: row for row in rows("proposals-reviewed.ndjson")}
    proposals = {**chat, **reviewed, **{key: row for key, row in chat.items() if row["proposal"]}}
    preview = []
    for artwork_id, record in proposals.items():
        original = panel[artwork_id]
        proposal = record["proposal"]
        photo = f'../5.4-v1/{h(original["file"])}'
        image = f'<img src="{photo}" loading="lazy" alt="Оригинал №{artwork_id}">' if photo else ""
        preview.append(f'<article><h2>№{artwork_id} · {h(original["title"])}</h2>{image}'
                       f'<p>{h(original["description"])}</p><p>Наблюдения · {h(record["observations"]["ru"])}</p>'
                       + (f'<p>{h(proposal["display_title"]["ru"])} · {h(proposal["description"]["ru"])}</p>'
                          f'<p lang="en">{h(proposal["display_title"]["en"])} · {h(proposal["description"]["en"])}</p>'
                          f'<p>{h(", ".join(proposal["tags_ru"]))} · {h(", ".join(proposal["tags_en"]))}</p>'
                          f'<p>Метод · {h(record.get("method", "chat"))}</p>'
                          if proposal else f'<p>Черновик отклонён · {h(record["error"])}</p>') + "</article>")
    html_page("proposal-review.html", "Пилот Vision · черновики публикаций",
              "Development-примеры. Публичные поля и сведения об источниках сохранены.", "\n".join(preview))
    result = {
        "vision": measures, "raw_vision_attempts": len(original_attempts),
        "raw_vision_timeouts": sum(row["error"] == "TimeoutError" for row in original_attempts),
        "proposals": {"rows": len(proposals), "pending_review": sum(r["status"] == "pending_review" for r in proposals.values()),
                      "methods": Counter(r.get("method", "chat") for r in proposals.values() if r["proposal"]),
                      "chat_failures": Counter(r["error"] for r in chat.values() if r["error"]),
                      "successful_chat_ms": percentiles(r["ms"] for r in chat.values() if r["proposal"])},
        "manifest": {"size": sum(groups.values()), "groups": groups, "sha256": manifest_sha,
                     "download_ms": percentiles(r["download_ms"] for r in manifest["entries"].values()),
                     "rejected": Counter(row["reason"] for row in manifest["rejected"].values()),
                     "source_errors": len(manifest["source_errors"]), "dedup_scope": manifest["dedup_scope"]},
    }
    (ROOT / "summary.json").write_text(json.dumps(result, ensure_ascii=False, indent=2), encoding="utf-8")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--output", type=Path, default=ROOT)
    parser.add_argument("--v1", type=Path, default=PREVIOUS)
    arguments = parser.parse_args()
    ROOT, PREVIOUS = arguments.output, arguments.v1
    main()
