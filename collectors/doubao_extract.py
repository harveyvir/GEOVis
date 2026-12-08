#!/usr/bin/env python3
"""Normalize immutable Doubao raw captures into auditable Phase 1 records.

This is deliberately an extraction layer, not a scoring layer.  In particular,
Doubao's advertised reference count is kept apart from the cards/links it
actually exposed.  A human audit can mark a mismatched panel complete as
displayed, without altering the raw evidence.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import re
import shutil
import sys
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import parse_qsl, urlencode, urlsplit, urlunsplit

from doubao_brands import add_semantic_discoveries, annotate, expand_aliases


EXTRACTOR_VERSION = "doubao-extraction-v2"
FOOTER_RE = re.compile(r"\s+对话\s+PPT\s+生成\s+图像生成(?:\s|$)")
REFERENCE_SUMMARY_RE = re.compile(r"^搜索\s*\d+\s*个关键词[，,、\s]*参考\s*\d+\s*篇资料\s*$")
TRACKING_QUERY_KEYS = {"spm", "scm", "from", "source", "share_source", "utm_source", "utm_medium", "utm_campaign", "utm_term", "utm_content"}


def utc_now() -> str:
    return datetime.now(timezone.utc).isoformat()


def read_json(path: Path) -> object:
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except json.JSONDecodeError as error:
        raise ValueError(f"{path}: invalid JSON: {error.msg}") from error


def write_json(path: Path, value: object) -> None:
    path.write_text(json.dumps(value, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")


def append_jsonl(handle, value: object) -> None:
    handle.write(json.dumps(value, ensure_ascii=False, separators=(",", ":")) + "\n")


def canonical_url(value: object) -> str | None:
    if not isinstance(value, str) or not value:
        return None
    parsed = urlsplit(value)
    if parsed.scheme not in {"http", "https"} or not parsed.hostname:
        return None
    hostname = parsed.hostname.lower()
    netloc = hostname if parsed.port is None else f"{hostname}:{parsed.port}"
    path = parsed.path or "/"
    query = urlencode([(key, item) for key, item in parse_qsl(parsed.query, keep_blank_values=True)
                       if key.lower() not in TRACKING_QUERY_KEYS], doseq=True)
    return urlunsplit((parsed.scheme.lower(), netloc, path, query, ""))


def source_id(url: str) -> str:
    return "url:" + hashlib.sha256(url.encode("utf-8")).hexdigest()[:20]


def load_entities(path: Path) -> list[dict]:
    payload = read_json(path)
    if not isinstance(payload, dict) or not isinstance(payload.get("entities"), list):
        raise ValueError(f"{path}: expected an object with an entities array")
    aliases, seen = [], {}
    for item in payload["entities"]:
        if not isinstance(item, dict):
            raise ValueError(f"{path}: every entity must be an object")
        brand_id = str(item.get("brand_id", "")).strip()
        canonical_name = str(item.get("canonical_name", "")).strip()
        values = item.get("aliases")
        if not brand_id or not canonical_name or not isinstance(values, list) or not values:
            raise ValueError(f"{path}: entity needs brand_id, canonical_name and aliases")
        for value in values:
            alias = str(value).strip()
            if not alias:
                raise ValueError(f"{path}: blank alias for {brand_id}")
            folded = alias.casefold()
            if folded in seen and seen[folded] != brand_id:
                raise ValueError(f"{path}: alias {alias!r} belongs to both {seen[folded]} and {brand_id}")
            seen[folded] = brand_id
            aliases.append({"brand_id": brand_id, "canonical_name": canonical_name, "alias": alias})
    return sorted(aliases, key=lambda row: len(row["alias"]), reverse=True)


def load_audit_overrides(path: Path | None) -> dict[str, dict]:
    if path is None:
        return {}
    rows: dict[str, dict] = {}
    for line_number, line in enumerate(path.read_text(encoding="utf-8").splitlines(), 1):
        if not line.strip() or line.lstrip().startswith("#"):
            continue
        try:
            row = json.loads(line)
        except json.JSONDecodeError as error:
            raise ValueError(f"{path}:{line_number}: {error.msg}") from error
        observation_id = str(row.get("observation_id", "")).strip() if isinstance(row, dict) else ""
        review = row.get("reference_panel_review") if isinstance(row, dict) else None
        if not observation_id or review not in {"complete_as_displayed", "incomplete", "not_reviewed"}:
            raise ValueError(f"{path}:{line_number}: observation_id and a valid reference_panel_review are required")
        if observation_id in rows:
            raise ValueError(f"{path}:{line_number}: duplicate observation_id {observation_id!r}")
        rows[observation_id] = row
    return rows


def extract_answer(visible_text: object, prompt_text: object) -> dict:
    """Remove known UI chrome while retaining provenance offsets into the snapshot."""
    if not isinstance(visible_text, str) or not isinstance(prompt_text, str) or not prompt_text:
        return {"state": "unresolved", "text": None, "snapshot_start": None, "snapshot_end": None,
                "reason": "missing_visible_text_or_prompt"}
    prompt_start = visible_text.rfind(prompt_text)
    if prompt_start < 0:
        return {"state": "unresolved", "text": None, "snapshot_start": None, "snapshot_end": None,
                "reason": "prompt_not_found_in_snapshot"}
    start = prompt_start + len(prompt_text)
    end_match = FOOTER_RE.search(visible_text, start)
    end = end_match.start() if end_match else len(visible_text)
    answer = visible_text[start:end].strip()
    # Search metadata is visible in the answer card but is not answer prose.
    lines = [line.strip() for line in answer.splitlines()]
    while lines and (REFERENCE_SUMMARY_RE.fullmatch(lines[0]) or re.fullmatch(r"今天\s+\d{1,2}:\d{2}", lines[0])):
        lines.pop(0)
    answer = "\n".join(lines).strip()
    if not answer:
        return {"state": "unresolved", "text": None, "snapshot_start": start, "snapshot_end": end,
                "reason": "empty_after_ui_chrome_removal"}
    exact_start = visible_text.find(answer, start, end)
    return {"state": "extracted", "text": answer, "snapshot_start": exact_start if exact_start >= 0 else None, "snapshot_end": end,
            "reason": None}


def extract_mentions(answer: dict, aliases: list[dict], observation_id: str) -> list[dict]:
    text = answer.get("text")
    if answer.get("state") != "extracted" or not isinstance(text, str):
        return []
    candidates = []
    for entity in aliases:
        # The alphanumeric boundary prevents the registry item "720" from
        # matching a measurement such as 7200. Chinese text intentionally has
        # no word-boundary requirement.
        escaped = re.escape(entity["alias"])
        pattern = re.compile(rf"(?<![A-Za-z0-9]){escaped}(?![A-Za-z0-9])", re.IGNORECASE)
        for match in pattern.finditer(text):
            candidates.append((match.start(), match.end(), entity, match.group(0)))
    candidates.sort(key=lambda row: (row[0], -(row[1] - row[0]), row[2]["brand_id"]))
    rows, occupied = [], []
    for start, end, entity, raw_span in candidates:
        if any(start < old_end and end > old_start for old_start, old_end in occupied):
            continue
        occupied.append((start, end))
        rows.append({
            "observation_id": observation_id,
            "brand_id": entity["brand_id"],
            "canonical_name": entity["canonical_name"],
            "matched_alias": entity["alias"],
            "raw_span": raw_span,
            "start": start,
            "end": end,
            "resolution_confidence": entity.get("resolution_confidence", "registry_exact"),
            "review_status": "unreviewed",
            "mention_surface": "answer_body",
            "recommendation_label": "not_assessed",
            **({'discovery_evidence': entity['discovery_evidence']} if entity.get('discovery_evidence') else {}),
        })
    return rows


def extract_freeform_candidates(answer: dict, aliases: list[dict], observation_id: str) -> list[dict]:
    """Compatibility API: discover from tables/lists, never guess prose nouns."""
    expanded = expand_aliases([answer], aliases)
    known = {(m['start'], m['end']) for m in extract_mentions(answer, aliases, observation_id)}
    return annotate([m for m in extract_mentions(answer, expanded, observation_id)
                     if (m['start'], m['end']) not in known], answer)


def normalized_answer(raw):
    structure = raw.get('answer_structure') or {}
    prompt = raw.get('prompt') or {}
    if structure:
        if structure.get('state') == 'captured' and isinstance(structure.get('text'), str) and structure['text'].strip():
            return {'state': 'extracted', 'text': structure['text'], 'markdown': structure.get('markdown'),
                    'source': 'answer_structure.text', 'structure_state': 'captured',
                    'snapshot_start': None, 'snapshot_end': None, 'reason': None,
                    'boundary_review_required': True}
        return {'state': 'unresolved', 'text': None, 'markdown': structure.get('markdown'),
                'structure_state': structure.get('state'), 'reason': structure.get('reason', 'structured_answer_requires_review'),
                'snapshot_start': None, 'snapshot_end': None, 'boundary_review_required': True}
    answer = extract_answer((raw.get('page_snapshot') or {}).get('visible_text'), prompt.get('text'))
    answer['structure_state'] = 'legacy_text_only'
    return answer


def reference_summary(capture: object, override: dict | None) -> dict:
    capture = capture if isinstance(capture, dict) else {}
    state = capture.get("state") if isinstance(capture.get("state"), str) else "unavailable"
    expected = capture.get("expected_count") if isinstance(capture.get("expected_count"), int) else None
    captured = capture.get("captured_count") if isinstance(capture.get("captured_count"), int) else 0
    linked = capture.get("link_count") if isinstance(capture.get("link_count"), int) else 0
    if state == "unavailable":
        reconciliation = "unavailable"
    elif state == "captured_empty":
        reconciliation = "explicit_empty"
    elif expected is None:
        reconciliation = "count_not_exposed"
    elif captured == expected:
        reconciliation = "matched"
    elif captured < expected:
        reconciliation = "displayed_count_exceeds_captured_cards"
    else:
        reconciliation = "captured_cards_exceed_displayed_count"
    audit_status = override.get("reference_panel_review", "not_reviewed") if override else "not_reviewed"
    audited_card_count = override.get("displayed_card_count") if override else None
    if audit_status == "incomplete" or state in {"unavailable", "extraction_failed"}:
        eligibility, reason = False, "reference_panel_unavailable_failed_or_reviewed_incomplete"
    elif audit_status == "complete_as_displayed" and audited_card_count != captured:
        eligibility, reason = False, "audit_card_count_does_not_match_extracted_cards"
    elif state in {"captured", "captured_empty"}:
        eligibility, reason = True, "collector_count_complete"
    elif audit_status == "complete_as_displayed":
        eligibility, reason = True, "human_verified_complete_as_displayed"
    else:
        eligibility, reason = False, "reference_panel_not_verified_complete"
    return {
        "capture_state": state,
        "displayed_reference_count": expected,
        "captured_card_count": captured,
        "linked_card_count": linked,
        "unique_link_count": capture.get("unique_link_count") if isinstance(capture.get("unique_link_count"), int) else 0,
        "count_reconciliation": reconciliation,
        "count_complete_by_collector": bool(capture.get("count_complete")),
        "link_complete_by_collector": bool(capture.get("link_complete")),
        "audit": override or {"reference_panel_review": "not_reviewed"},
        "source_metric_eligible": eligibility,
        "source_metric_eligibility_reason": reason,
    }


def reference_rows(capture: object, observation_id: str) -> list[dict]:
    capture = capture if isinstance(capture, dict) else {}
    rows = []
    for item_index, item in enumerate(capture.get("items", [])):
        if not isinstance(item, dict):
            continue
        href = item.get("href") if isinstance(item.get("href"), str) else None
        canonical = canonical_url(href)
        rows.append({
            "observation_id": observation_id,
            "item_index": item_index,
            "entry_index": item.get("entry_index"),
            "display_position": item.get("position"),
            "title": item.get("title"),
            "card_text": item.get("card_text"),
            "observed_url": href,
            "canonical_url": canonical,
            "source_id": source_id(canonical) if canonical else None,
            "domain": urlsplit(canonical).hostname if canonical else None,
            "link_state": "linked" if canonical else "linkless_card",
        })
    return rows


def raw_files(raw_dir: Path, pattern: str = "*.json") -> list[Path]:
    files = sorted(raw_dir.glob(pattern))
    if not files:
        raise ValueError(f"{raw_dir}: no raw JSON files")
    return files


def extract(raw_dir: Path, output_dir: Path, entities: Path, audit_overrides: Path | None, raw_glob: str = "*.json", brand_discoveries: Path | None = None) -> dict:
    if output_dir.exists():
        raise FileExistsError(f"Output directory already exists: {output_dir}. Choose a new extraction version directory.")
    aliases = load_entities(entities)
    overrides = load_audit_overrides(audit_overrides)
    files = raw_files(raw_dir, raw_glob)
    batch = [json.loads(path.read_bytes()) for path in files]
    answers = {raw.get('observation_id'): normalized_answer(raw) for raw in batch}
    aliases = expand_aliases(list(answers.values()), aliases)
    aliases = add_semantic_discoveries(aliases, answers, brand_discoveries)
    output_dir.mkdir(parents=True)
    observation_count = reference_count = mention_count = 0
    seen_observations = set()
    try:
        with (output_dir / "observations.jsonl").open("x", encoding="utf-8") as observations, \
             (output_dir / "references.jsonl").open("x", encoding="utf-8") as references, \
             (output_dir / "mentions.jsonl").open("x", encoding="utf-8") as mentions:
            for path in files:
                raw_bytes = path.read_bytes()
                raw = json.loads(raw_bytes)
                observation_id = str(raw.get("observation_id", "")).strip()
                if not observation_id:
                    raise ValueError(f"{path}: observation_id is required")
                if observation_id in seen_observations:
                    raise ValueError(f"{path}: duplicate observation_id {observation_id!r}")
                seen_observations.add(observation_id)
                prompt = raw.get("prompt") if isinstance(raw.get("prompt"), dict) else {}
                answer = normalized_answer(raw)
                summary = reference_summary(raw.get("reference_capture"), overrides.get(observation_id))
                observation = {
                    "schema_version": EXTRACTOR_VERSION,
                    "observation_id": observation_id,
                    "raw_file": path.name,
                    "raw_sha256": hashlib.sha256(raw_bytes).hexdigest(),
                    "assistant": raw.get("assistant"),
                    "surface": raw.get("surface"),
                    "run_id": raw.get("run_id"),
                    "account_id": raw.get("account_id"),
                    "prompt": prompt,
                    "status": raw.get("status"),
                    "answer_state": raw.get("answer_state"),
                    "completed_at": raw.get("completed_at"),
                    "answer": answer,
                    "reference_summary": summary,
                }
                append_jsonl(observations, observation)
                observation_count += 1
                for row in reference_rows(raw.get("reference_capture"), observation_id):
                    append_jsonl(references, row)
                    reference_count += 1
                answer_mentions = annotate(extract_mentions(answer, aliases, observation_id), answer)
                for row in answer_mentions:
                    append_jsonl(mentions, row)
                    mention_count += 1
        manifest = {
            "schema_version": EXTRACTOR_VERSION,
            "created_at": utc_now(),
            "raw_dir": str(raw_dir.resolve()),
            "raw_file_glob": raw_glob,
            "entity_registry": str(entities.resolve()),
            "audit_overrides": str(audit_overrides.resolve()) if audit_overrides else None,
            "observation_count": observation_count,
            "reference_count": reference_count,
            "mention_count": mention_count,
            "brand_discoveries": str(brand_discoveries.resolve()) if brand_discoveries else None,
            "brand_discoveries_sha256": hashlib.sha256(brand_discoveries.read_bytes()).hexdigest() if brand_discoveries else None,
        }
        write_json(output_dir / "manifest.json", manifest)
        write_json(output_dir / "brand-aliases.json", {
            'method': 'tables_lists_and_validated_semantic_discoveries_v1' if brand_discoveries else 'answer_tables_and_explicit_brand_lists_v1',
            'aliases': aliases})
        return manifest
    except Exception:
        shutil.rmtree(output_dir)
        raise


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--raw-dir", type=Path, required=True)
    parser.add_argument("--output-dir", type=Path, required=True)
    parser.add_argument("--entities", type=Path, default=Path("data/doubao-phase1/entities.example.json"))
    parser.add_argument("--audit-overrides", type=Path)
    parser.add_argument('--brand-discoveries', type=Path, help='Evidence-validated model/reviewer discoveries from answer prose')
    parser.add_argument("--raw-file-glob", default="*.json", help="File pattern within --raw-dir (default: *.json)")
    args = parser.parse_args()
    try:
        manifest = extract(args.raw_dir, args.output_dir, args.entities, args.audit_overrides, args.raw_file_glob, args.brand_discoveries)
    except (FileExistsError, ValueError, OSError, json.JSONDecodeError) as error:
        print(f"error: {error}", file=sys.stderr)
        return 2
    print(json.dumps(manifest, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
