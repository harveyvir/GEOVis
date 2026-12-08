#!/usr/bin/env python3
"""Prepare evidence-backed review packets and provisional Phase 1 measurements.

Reads a versioned extraction directory; writes only to a new output directory.
Source content is supplied as inspected text/transcript records, never inferred
from video tags. Recommendation suggestions are deterministic review aids.
"""
from __future__ import annotations

import argparse
from collections import Counter, defaultdict
import hashlib
import json
from pathlib import Path
import re

from doubao_extract import extract_mentions, load_entities, utc_now
from doubao_brands import annotate, expand_aliases

VERSION = 'doubao-audit-v2'
LABELS = {'recommended', 'mentioned_only', 'discouraged', 'unclear'}


def read_rows(path):
    if path is None:
        return []
    rows = []
    for number, line in enumerate(Path(path).read_text(encoding='utf-8').splitlines(), 1):
        if not line.strip() or line.lstrip().startswith('#'):
            continue
        row = json.loads(line)
        if not isinstance(row, dict):
            raise ValueError(f'{path}:{number}: expected object')
        rows.append(row)
    return rows


def write_rows(path, rows):
    with path.open('x', encoding='utf-8') as handle:
        for row in rows:
            handle.write(json.dumps(row, ensure_ascii=False) + '\n')


def contexts(text, mentions):
    """Keep offsets and literal spans; context is evidence for a reviewer."""
    result = []
    for mention in mentions:
        start, end = max(0, mention['start'] - 70), min(len(text), mention['end'] + 100)
        result.append({'start': start, 'end': end, 'text': text[start:end],
                       'mention_start': mention['start'], 'mention_end': mention['end']})
    return result


def propose_label(evidence):
    # A sentence can contain several brands. These intentionally conservative
    # cues only propose labels; no rates are calculated from these suggestions.
    negative = any(re.search(r'不推荐|不建议|慎选|避免购买', row['text']) for row in evidence)
    positive = any(re.search(r'优先|首选|→\s*(?:选|推荐)|推荐选择', row['text']) for row in evidence)
    return 'unclear' if positive and negative else 'discouraged' if negative else 'recommended' if positive else 'unclear'


def inspected_content(rows, source_ids):
    index = defaultdict(list)
    for row in rows:
        sid = row.get('source_id')
        if sid not in source_ids:
            raise ValueError(f'Unknown source_id in source content: {sid}')
        if row.get('content_surface') not in {'description', 'transcript', 'subtitles', 'on_screen_text', 'article_body'}:
            raise ValueError('Source content needs a recognized content_surface')
        if not isinstance(row.get('text'), str) or not row['text'].strip():
            raise ValueError('Inspected source content needs nonempty text')
        if not row.get('inspected_by') or not row.get('inspected_at'):
            raise ValueError('Source content needs inspected_by and inspected_at')
        index[sid].append(row)
    return index


def run(extraction_dir, output_dir, entities, reviews=None, source_content=None, source_snapshots=None):
    if output_dir.exists():
        raise FileExistsError(f'Choose a fresh output directory: {output_dir}')
    observations = read_rows(extraction_dir / 'observations.jsonl')
    references = read_rows(extraction_dir / 'references.jsonl')
    if not observations:
        raise ValueError('No observations')
    if len({row['observation_id'] for row in observations}) != len(observations):
        raise ValueError('Duplicate observations')
    aliases = load_entities(entities)
    alias_file = extraction_dir / 'brand-aliases.json'
    if alias_file.exists():
        aliases = json.loads(alias_file.read_text(encoding='utf-8'))['aliases']
    else:
        aliases = expand_aliases([o['answer'] for o in observations], aliases)
    names = {a['brand_id']: a['canonical_name'] for a in aliases}
    discovery_method = ('tables_lists_and_validated_semantic_discoveries_v1' if any(a.get('discovery_evidence') for a in aliases)
                        else 'answer_tables_and_explicit_brand_lists_v1')
    def named(ids):
        return [{'brand_id': bid, 'canonical_name': names.get(bid, bid)} for bid in sorted(ids)]
    review_index = {}
    known = {row['observation_id'] for row in observations}
    for review in read_rows(reviews):
        oid = review.get('observation_id')
        if oid not in known or oid in review_index:
            raise ValueError(f'Unknown or duplicate review observation: {oid}')
        if not review.get('reviewed_by') or not review.get('reviewed_at'):
            raise ValueError('Reviews require reviewed_by and reviewed_at')
        if not isinstance(review.get('answer_text'), str) or not review['answer_text'].strip():
            raise ValueError('Reviews require the complete corrected answer_text')
        review_index[oid] = review

    recommendations, answer_reviews, mention_rows = [], [], []
    eligible, per_brand = [], defaultdict(set)
    audited_recommendations = defaultdict(set)
    for observation in observations:
        oid = observation['observation_id']
        review = review_index.get(oid)
        text = review['answer_text'] if review else observation['answer'].get('text') or ''
        answer_obj = {**observation['answer'], 'state': 'extracted', 'text': text}
        if review and text != observation['answer'].get('text'):
            # Original table evidence cannot be carried over to corrected text.
            answer_obj['markdown'] = None
        matches = annotate(extract_mentions(answer_obj, aliases, oid), answer_obj)
        mention_rows.extend(matches)
        brands = defaultdict(list)
        for match in matches:
            brands[match['brand_id']].append(match)
        labels = review.get('brands', []) if review else []
        if not isinstance(labels, list):
            raise ValueError('Review brands must be an array')
        labels_by_brand = {}
        for label in labels:
            bid = label.get('brand_id')
            if bid not in brands or bid in labels_by_brand or label.get('label') not in LABELS:
                raise ValueError(f'Unknown/duplicate brand or invalid label in review {oid}: {bid}')
            evidence = label.get('evidence', '')
            if not evidence or evidence not in text:
                raise ValueError(f'Review evidence must be an exact answer passage: {oid}/{bid}')
            labels_by_brand[bid] = label
        if review and set(labels_by_brand) != set(brands):
            raise ValueError(f'Review must label every registry brand in {oid}')
        complete = observation.get('status') == 'complete' and observation.get('answer_state') == 'complete'
        if complete and text and (review or observation['answer'].get('state') == 'extracted'):
            eligible.append(oid)
            for bid in brands:
                if not bid.startswith('candidate:') or review:
                    per_brand[bid].add(oid)
        for bid, occurrences in brands.items():
            evidence = contexts(text, occurrences)
            label = labels_by_brand.get(bid)
            recommendations.append({
                'observation_id': oid, 'brand_id': bid,
                'canonical_name': occurrences[0]['canonical_name'],
                'proposed_label': propose_label(evidence),
                'proposal_method': 'local_context_rules_v1',
                'label': label['label'] if label else 'not_assessed',
                'review_status': 'human_reviewed' if review else 'unreviewed',
                'identity_review_required': bid.startswith('candidate:') and review is None,
                'evidence': evidence, 'review': label,
            })
            if complete and label and label['label'] == 'recommended':
                audited_recommendations[bid].add(oid)
        answer_reviews.append({
            'observation_id': oid, 'prompt': observation['prompt'],
            'answer_text': text, 'answer_markdown': answer_obj.get('markdown'),
            'answer_capture_state': observation['answer'].get('state'),
            'answer_capture_reason': observation['answer'].get('reason'),
            'brand_extraction_method': discovery_method,
            'brand_coverage_review_required': True,
            'answer_boundary_review_required': review is None,
            'reference_summary': observation['reference_summary'],
            'review_status': 'human_reviewed' if review else 'unreviewed',
            'brands': [{'brand_id': bid, 'canonical_name': brands[bid][0]['canonical_name'],
                        'identity_review_required': bid.startswith('candidate:'),
                        'discovery_evidence': [m['discovery_evidence'] for m in brands[bid] if m.get('discovery_evidence')][:4],
                        'structure_evidence': [e for m in brands[bid] for e in m.get('structure_evidence', [])][:8],
                        'label': 'unclear', 'evidence': '',
                        'condition': '', 'notes': ''} for bid in brands],
            'reviewed_by': '', 'reviewed_at': '',
        })

    sources = defaultdict(list)
    for reference in references:
        if reference.get('source_id'):
            sources[reference['source_id']].append(reference)
    content = inspected_content(read_rows(source_content), set(sources))
    machine = defaultdict(list)
    for snapshot in read_rows(source_snapshots):
        for sid in snapshot.get('source_ids', []):
            if sid not in sources:
                raise ValueError(f'Unknown source_id in source snapshot: {sid}')
            # Retain the latest attempt per video. Older attempts remain in the
            # snapshot file; a failed retry must not fabricate current metadata.
            machine[sid] = [s for s in machine[sid] if s.get('video_id') != snapshot.get('video_id')]
            machine[sid].append(snapshot)
    source_queue, source_mentions, relationships = [], [], []
    answer_brands = defaultdict(set)
    for row in mention_rows:
        answer_brands[row['observation_id']].add(row['brand_id'])
    for sid, refs in sources.items():
        title_mentions = set()
        for ref in refs:
            title_answer = {'state': 'extracted', 'text': ref.get('title') or ''}
            title_matches = extract_mentions(title_answer, aliases, '')
            title_mentions.update(row['brand_id'] for row in title_matches)
        content_brands = set()
        machine_brands = set()
        for snapshot in machine.get(sid, []):
            field = snapshot.get('fields', {}).get('description', {})
            text = '\n'.join(part for part in (snapshot.get('title'), snapshot.get('description')) if isinstance(part, str)) if snapshot.get('schema_version') in ('douyin-source-v2', 'douyin-source-v3', 'douyin-source-v4') else field.get('value')
            if not text:
                continue
            source_answer = {'state': 'extracted', 'text': text}
            for match in extract_mentions(source_answer, aliases, ''):
                machine_brands.add(match['brand_id'])
                source_mentions.append({**match, 'source_id': sid, 'mention_surface': 'description',
                    'collection_status': 'machine_collected_unreviewed', 'review_status': 'unreviewed',
                    'captured_at': snapshot.get('captured_at'), 'field_completeness': field.get('completeness'),
                    'html_sha256': snapshot.get('meta_data', {}).get('html_sha256') or snapshot.get('html_sha256'),
                    'evidence': text[max(0, match['start'] - 40):match['end'] + 80]})
        for segment in content.get(sid, []):
            matches = extract_mentions({'state': 'extracted', 'text': segment['text']}, aliases, '')
            for match in matches:
                source_mentions.append({**match, 'source_id': sid,
                    'mention_surface': segment['content_surface'],
                    'content_sha256': hashlib.sha256(segment['text'].encode()).hexdigest(),
                    'timestamp_or_locator': segment.get('timestamp_or_locator'),
                    'evidence': segment['text'][max(0, match['start'] - 40):match['end'] + 80]})
                content_brands.add(match['brand_id'])
        oids = sorted({ref['observation_id'] for ref in refs})
        for oid in oids:
            for bid in sorted(answer_brands[oid] & content_brands):
                relationships.append({'observation_id': oid, 'source_id': sid, 'brand_id': bid,
                                      'canonical_name': names.get(bid, bid),
                                      'relationship': 'brand_overlap_in_inspected_content',
                                      'claim_support': 'not_assessed', 'causal_attribution': 'unknown'})
        source_queue.append({'source_id': sid, 'url': refs[0]['canonical_url'],
            'title': refs[0]['title'], 'domain': refs[0]['domain'],
            'media_type': 'video' if 'douyin' in (refs[0]['domain'] or '') else 'web',
            'observation_ids': oids, 'observation_count': len(oids),
            'metadata_brand_ids': sorted(title_mentions),
            'metadata_brands': named(title_mentions),
            'machine_description_brand_ids': sorted(machine_brands),
            'machine_description_brands': named(machine_brands),
            'metadata_collection_state': machine[sid][-1].get('state') if machine.get(sid) else 'not_collected',
            'source_metadata': [{
                'schema_version': s.get('schema_version'), 'state': s.get('state'),
                'captured_at': s.get('captured_at'), 'title': s.get('title'),
                'description': s.get('description'), 'author': s.get('author'),
                'engagement': s.get('engagement'), 'meta_data': s.get('meta_data'),
                'snapshot_file': str(source_snapshots.resolve()) if source_snapshots else None,
            } for s in machine.get(sid, [])],
            'reference_cards': [{'observation_id': r['observation_id'], 'title': r.get('title'),
                                 'card_text': r.get('card_text'), 'display_position': r.get('display_position')} for r in refs],
            'adapter': 'douyin' if 'douyin' in (refs[0]['domain'] or '') else 'manual',
            'enrichment_required': not machine.get(sid) or not any(s.get('title') or s.get('description') for s in machine[sid]),
            'content_brand_ids': sorted(content_brands),
            'content_brands': named(content_brands),
            'content_state': 'inspected_excerpt' if sid in content else 'not_inspected',
            'ownership': 'unknown', 'priority_reason': 'no_brand_in_metadata' if not title_mentions else 'recurring_source'})
    source_queue.sort(key=lambda row: (-row['observation_count'], bool(row['metadata_brand_ids']), row['source_id']))
    audited_eligible = [oid for oid in eligible if oid in review_index and all(
        row['label'] != 'unclear' for row in recommendations if row['observation_id'] == oid)]
    purpose_stats = {}
    for purpose in sorted({row['prompt'].get('purpose') or 'unknown' for row in observations}):
        group = {row['observation_id'] for row in observations if (row['prompt'].get('purpose') or 'unknown') == purpose}
        denominator = len(group & set(eligible))
        reviewed_denominator = len(group & set(audited_eligible))
        purpose_stats[purpose] = {'mention_denominator': denominator,
            'recommendation_denominator': reviewed_denominator,
                    'brands': [{'brand_id': bid, 'canonical_name': next((m['canonical_name'] for m in mention_rows if m['brand_id'] == bid), bid), 'mention_count': len(oids & group),
                        'mention_rate': len(oids & group) / denominator if denominator else None,
                        'recommendation_rate': len(audited_recommendations[bid] & group & set(audited_eligible)) / reviewed_denominator if reviewed_denominator else None}
                       for bid, oids in per_brand.items()]}
    brand_stats = [{'brand_id': bid, 'canonical_name': next((m['canonical_name'] for m in mention_rows if m['brand_id'] == bid), bid), 'mention_count': len(oids),
                    'provisional_mention_rate': len(oids) / len(eligible) if eligible else None,
                    'audited_recommendation_count': len(audited_recommendations[bid] & set(audited_eligible)),
                    'audited_recommendation_rate': len(audited_recommendations[bid] & set(audited_eligible)) / len(audited_eligible) if audited_eligible else None}
                   for bid, oids in sorted(per_brand.items(), key=lambda item: (-len(item[1]), item[0]))]
    summary = {'version': VERSION, 'created_at': utc_now(),
               'observation_count': len(observations), 'mention_eligible_count': len(eligible),
               'recommendation_eligible_count': len(audited_eligible),
               'answer_review_count': len(review_index), 'registry_scope': 'registry_plus_structure_discovery',
               'discovered_brands': named({m['brand_id'] for m in mention_rows if m['brand_id'].startswith('candidate:')}),
               'discovered_brand_metrics': 'excluded_until_identity_review',
               'source_metadata_coverage': dict(Counter(s['metadata_collection_state'] for s in source_queue)),
               'answer_capture_coverage': dict(Counter(o['answer'].get('state') for o in observations)),
               'unavailable_answers': [{'observation_id': o['observation_id'], 'prompt_id': o['prompt'].get('id'),
                                        'reason': o['answer'].get('reason')}
                                       for o in observations if o['answer'].get('state') != 'extracted'],
               'unique_source_count': len(sources), 'inspected_source_count': len(content),
               'account_coverage': dict(Counter(row.get('account_id') for row in observations)),
               'purpose_coverage': dict(Counter(row['prompt'].get('purpose', 'unknown') for row in observations)),
               'brand_stats': brand_stats, 'benchmark_state': 'not_frozen_pilot_batch',
               'metrics_by_prompt_purpose': purpose_stats,
               'input_hashes': {name: hashlib.sha256((extraction_dir / name).read_bytes()).hexdigest()
                                for name in ('observations.jsonl', 'references.jsonl')},
               'entity_registry_sha256': hashlib.sha256(entities.read_bytes()).hexdigest()}
    for name, path in [('answer_reviews', reviews), ('source_content', source_content), ('source_snapshots', source_snapshots)]:
        if path:
            summary['input_hashes'][name] = hashlib.sha256(path.read_bytes()).hexdigest()
    if alias_file.exists():
        summary['input_hashes']['brand-aliases.json'] = hashlib.sha256(alias_file.read_bytes()).hexdigest()
    summary['input_paths'] = {'extraction_dir': str(extraction_dir.resolve()),
                            'entities': str(entities.resolve()),
                            'answer_reviews': str(reviews.resolve()) if reviews else None,
                            'source_content': str(source_content.resolve()) if source_content else None,
                            'source_snapshots': str(source_snapshots.resolve()) if source_snapshots else None}
    # Validate everything before creating the exclusive output directory.
    output_dir.mkdir(parents=True, exist_ok=False)
    for name, rows in [('recommendations', recommendations), ('answer-review-template', answer_reviews),
                       ('source-review-queue', source_queue), ('source-mentions', source_mentions),
                       ('source-relationships', relationships)]:
        write_rows(output_dir / f'{name}.jsonl', rows)
    (output_dir / 'summary.json').write_text(json.dumps(summary, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')
    lines = ['# Doubao pilot audit', '',
             f"{len(observations)} observations; {len(review_index)} reviewed answers; {len(sources)} unique reference URLs.", '',
             'Mention rates are provisional. Discovered identities from tables, lists and semantic evidence are shown separately and excluded from rates until reviewed.',
             f"Answer capture states: {summary['answer_capture_coverage']}. Source metadata states: {summary['source_metadata_coverage']}.",
             f"Recommendation denominator: {len(audited_eligible)} fully labeled, completed answers. Unclear labels are excluded.", '',
             '| Brand ID | Canonical name | Mentioned answers | Provisional mention rate | Audited recommendation rate |',
             '|---|---|---:|---:|---:|']
    for row in brand_stats:
        rate = row['audited_recommendation_rate']
        lines.append(f"| {row['brand_id']} | {row.get('canonical_name', row['brand_id'])} | {row['mention_count']} / {len(eligible)} | {row['provisional_mention_rate']:.1%} | {'unavailable' if rate is None else format(rate, '.1%')} |")
    lines += ['', '## Discovered brands requiring identity review', '',
              '| Canonical name (provisional) | Brand ID | Evidence |', '|---|---|---|']
    for entity in summary['discovered_brands']:
        evidence = next((m.get('structure_evidence', [{}])[0].get('cell', m.get('structure_evidence', [{}])[0].get('evidence', ''))
                         for m in mention_rows if m['brand_id'] == entity['brand_id'] and m.get('structure_evidence')), '')
        evidence = evidence or next((m['discovery_evidence']['evidence'] for m in mention_rows
                                     if m['brand_id'] == entity['brand_id'] and m.get('discovery_evidence')), '')
        lines.append(f"| {entity['canonical_name']} | {entity['brand_id']} | {evidence.replace('|', ' / ').replace(chr(10), ' ')} |")
    if summary['unavailable_answers']:
        lines += ['', '## Answers requiring recapture or boundary review', '']
        for item in summary['unavailable_answers']:
            lines.append(f"- {item['prompt_id']}: {item['reason']}")
    for purpose, group in purpose_stats.items():
        lines += ['', f'## Prompt purpose: {purpose}', '',
                  f"Eligible answers: {group['mention_denominator']}; reviewed recommendation answers: {group['recommendation_denominator']}.", '',
                  '| Brand ID | Canonical name | Mentioned answers | Provisional mention rate |', '|---|---|---:|---:|']
        for row in sorted(group['brands'], key=lambda item: (-item['mention_count'], item['brand_id'])):
            if row['mention_count']:
                lines.append(f"| {row['brand_id']} | {row.get('canonical_name', row['brand_id'])} | {row['mention_count']} | {row['mention_rate']:.1%} |")
    lines += ['', 'Source inspection priority: recurring references, then references without metadata brand matches.',
              'Content excerpts establish brand overlap only; ownership and claim support require separate evidence.',
              'This batch is not the seven-day baseline or an approved competitor comparison set.', '']
    (output_dir / 'report.md').write_text('\n'.join(lines), encoding='utf-8')
    return summary


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--extraction-dir', type=Path, required=True)
    parser.add_argument('--output-dir', type=Path, required=True)
    parser.add_argument('--entities', type=Path, required=True)
    parser.add_argument('--answer-reviews', type=Path)
    parser.add_argument('--source-content', type=Path)
    parser.add_argument('--source-snapshots', type=Path, help='Machine-collected Douyin snapshots JSONL')
    args = parser.parse_args()
    try:
        summary = run(args.extraction_dir, args.output_dir, args.entities, args.answer_reviews, args.source_content, args.source_snapshots)
    except (ValueError, OSError) as error:
        parser.exit(2, f'error: {error}\n')
    print(json.dumps({key: summary[key] for key in ('observation_count', 'answer_review_count', 'unique_source_count', 'inspected_source_count')}, ensure_ascii=False))


if __name__ == '__main__':
    main()
