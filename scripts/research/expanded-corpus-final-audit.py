"""Reconcile completed expansion ranges against read-only catalog and Qdrant snapshots."""

import argparse
import csv
import json
import math
from collections import Counter
from pathlib import Path
from urllib.parse import urlsplit


def read(path):
    return json.loads(path.read_bytes())


def percentile(sorted_values, fraction):
    return sorted_values[math.ceil(len(sorted_values) * fraction) - 1] if sorted_values else None


def reconcile(study, after_path):
    path = study / "live-4r3"
    baseline = read(study / "live-acceptance-corpus-before.json")
    after = read(after_path)
    before_works = {row["id"]: row for row in baseline["works"]}
    after_works = {row["id"]: row for row in after["works"]}
    before_points = {row["id"]: row for row in baseline["vectors"]}
    after_points = {row["id"]: row for row in after["vectors"]}
    changed_works = [key for key, row in before_works.items() if after_works.get(key) != row]
    changed_points = [key for key, row in before_points.items() if after_points.get(key) != row]
    checkpoint = read(path / "checkpoint.json")
    approved = read(study / checkpoint["manifest"])
    decisions = [json.loads(line) for line in (path / "decisions.ndjson").read_text(encoding="utf-8").splitlines()]
    ranges = {event["detail"]["start"]: event["detail"] for event in decisions if event["event"] == "batch_complete"}
    accepted = dict(list(approved["entries"].items())[:checkpoint["done"]])
    accounted = {}
    discrepancies = {"old_works": changed_works, "old_points": changed_points, "new_works": [], "duplicate_ids": []}
    discrepancies["baseline_configuration"] = [
        field for field in ("balanced_42", "archive_sha256") if baseline[field] != after[field]
    ]
    if baseline["collection"]["parameters"] != after["collection"]["parameters"]:
        discrepancies["baseline_configuration"].append("collection_parameters")
    latencies = []
    vision_latencies = []
    vision_outcomes = Counter()
    vision_retries = 0
    new_points = set()
    media_bytes = 0
    analysis = Counter()
    statuses = Counter()
    versions = Counter()

    for start in sorted(ranges):
        batch = ranges[start]
        audit = read(path / f"audit-{start}.json")
        media_bytes += audit["original_bytes"]
        analysis.update(audit["analysis_sources"])
        statuses.update(audit["journal_statuses"])
        for row in audit["works"]:
            artwork_id = row["artwork_id"]
            source_id = row["source_id"]
            work = after_works.get(artwork_id)
            metadata = (work or {}).get("metadata") or {}
            point_id = row.get("qdrant_point_id") or metadata.get("qdrant_point_id")
            point = after_points.get(point_id)
            expected = accepted.get(source_id)
            if (not work or not point or not expected or work["original_sha256"] != expected["sha256"]
                    or work["type"] != "image" or metadata.get("status") != "indexed"
                    or point["payload"]["artwork_id"] != artwork_id
                    or point["payload"]["content_hash"] != metadata.get("content_hash")):
                discrepancies["new_works"].append(source_id)
            else:
                new_points.add(point_id)
            if source_id in accounted:
                discrepancies["duplicate_ids"].append(source_id)
            accounted[source_id] = artwork_id
            if row.get("job_latency_ms") is not None:
                latencies.append(row["job_latency_ms"])
            attempts = row.get("vision_attempts", [])
            if attempts:
                vision_retries += max(0, len(attempts) - 1)
                vision_outcomes.update(attempt["outcome"] for attempt in attempts if "outcome" in attempt)
                durations = [attempt["elapsed_ms"] for attempt in attempts if attempt.get("elapsed_ms") is not None]
                if len(durations) == len(attempts):
                    vision_latencies.append(sum(durations))
            if metadata:
                versions[(metadata["metadata_schema_version"], metadata["prompt_version"])] += 1

    discrepancies["unaccounted"] = sorted(set(accepted).symmetric_difference(accounted))
    discrepancies["unexpected_points"] = sorted(set(after_points) - set(before_points) - new_points)
    discrepancies["other_new_images"] = sorted(
        key for key, row in after_works.items()
        if row["type"] == "image" and key not in before_works and key not in accounted.values()
    )
    discrepancies["collection_size"] = after["collection"]["points_count"] != len(before_points) + len(new_points)
    if len(set(accounted.values())) != len(accounted):
        discrepancies["duplicate_ids"].append("duplicate_artwork_ids")
    hashes = Counter(row["original_sha256"] for row in before_works.values())
    discrepancies["duplicate_originals"] = []
    for source_id, item in accepted.items():
        digest = item["sha256"]
        if hashes[digest]:
            discrepancies["duplicate_originals"].append(source_id)
        hashes[digest] += 1
    latencies.sort()
    vision_latencies.sort()
    usage = []
    for log in [study / "live-4r3-gpu.csv", *sorted(study.glob("live-4r3-gpu-resumed-*.csv"))]:
        with log.open(encoding="utf-8-sig", newline="") as handle:
            for row in csv.DictReader(handle, skipinitialspace=True):
                used = row.get("memory.used [MiB]")
                if used:
                    usage.append(int(used.split()[0]))
    licenses = Counter(row["item"]["license"] for row in accepted.values())
    original_hosts = Counter(urlsplit(row["item"]["source_url"]).hostname for row in accepted.values())
    return {
        "accepted_new_images": len(accepted), "catalog_images": sum(row["type"] == "image" for row in after["works"]),
        "catalog_videos": sum(row["type"] == "video" for row in after["works"]),
        "qdrant_points": after["collection"]["points_count"], "unchanged_legacy_points": len(before_points) - len(changed_points),
        "new_media_bytes": media_bytes, "analysis": dict(analysis), "journal_statuses": dict(statuses),
        "metadata_versions": [{"schema": k[0], "prompt": k[1], "count": v} for k, v in sorted(versions.items())],
        "complete_job_latency": {"sample": len(latencies), "p50_ms": percentile(latencies, .5), "p95_ms": percentile(latencies, .95)},
        "vision_request_latency": {"sample": len(vision_latencies), "p50_ms": percentile(vision_latencies, .5),
                                   "p95_ms": percentile(vision_latencies, .95)},
        "vision_attempt_outcomes": dict(vision_outcomes), "vision_retries": vision_retries,
        "vram_samples": len(usage), "vram_peak_mib": max(usage) if usage else None,
        "by_theme": dict(Counter(row["category"] for row in accepted.values())),
        "by_source": dict(Counter(row["item"]["source"] for row in accepted.values())),
        "by_original_host": dict(original_hosts), "by_license": dict(licenses),
        "source_descriptions_available": sum(bool(row.get("description_available")) for row in accepted.values()),
        "batch_wall_seconds": round(sum(row["seconds"] for row in ranges.values()), 3),
        "artwork_ids": accounted, "discrepancies": discrepancies,
    }


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("study", type=Path)
    parser.add_argument("after", type=Path)
    parser.add_argument("output", type=Path)
    arguments = parser.parse_args()
    result = reconcile(arguments.study, arguments.after)
    arguments.output.write_text(json.dumps(result, ensure_ascii=False, indent=2), encoding="utf-8")
    print(json.dumps({key: value for key, value in result.items() if key != "artwork_ids"}, ensure_ascii=False))
    raise SystemExit(1 if any(result["discrepancies"].values()) else 0)
