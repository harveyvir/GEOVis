#!/usr/bin/env python3
"""Process saved captures: extract, enrich supported references, build audit."""
import argparse
import json
from pathlib import Path
import subprocess
import sys

from doubao_extract import extract
from doubao_audit import run
from douyin_metadata import source_rows


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--raw-dir', type=Path, required=True)
    parser.add_argument('--output-dir', type=Path, required=True, help='New directory for extraction, snapshots and audit')
    parser.add_argument('--entities', type=Path, default=Path('data/doubao-phase1/entities.example.json'))
    parser.add_argument('--brand-discoveries', type=Path)
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument('--cdp-port', type=int)
    mode.add_argument('--headless', action='store_true')
    parser.add_argument('--manual-verification', action='store_true')
    parser.add_argument('--wait-ms', type=int, default=30000)
    args = parser.parse_args()
    if args.manual_verification and (not args.cdp_port or not sys.stdin.isatty()):
        parser.error('--manual-verification needs --cdp-port and an interactive terminal')
    if args.wait_ms <= 0:
        parser.error('--wait-ms must be positive')
    if args.output_dir.exists():
        parser.error('Choose a fresh --output-dir')
    extraction = args.output_dir / 'extraction'
    extract(args.raw_dir, extraction, args.entities, None, brand_discoveries=args.brand_discoveries)
    sources = source_rows(extraction / 'references.jsonl')
    snapshots = None
    if sources:
        snapshot_dir = args.output_dir / 'source-snapshots' / 'douyin'
        command = [sys.executable, str(Path(__file__).with_name('douyin_metadata.py')),
                   '--references', str(extraction / 'references.jsonl'),
                   '--output-dir', str(snapshot_dir), '--limit', str(len(sources)),
                   '--wait-ms', str(args.wait_ms)]
        command += ['--cdp-port', str(args.cdp_port)] if args.cdp_port else ['--headless']
        if args.manual_verification:
            command += ['--manual-verification']
        result = subprocess.run(command, check=False)
        snapshots = snapshot_dir / 'snapshots.jsonl'
        if result.returncode and not snapshots.exists():
            print('Enrichment failed; generating audit with missing collection states.', file=sys.stderr)
            snapshots = None
    summary = run(extraction, args.output_dir / 'audit', args.entities, source_snapshots=snapshots)
    print(json.dumps({'audit': str(args.output_dir / 'audit'),
                      'supported_unique_videos': len(sources),
                      'metadata_coverage': summary['source_metadata_coverage']}, ensure_ascii=False))


if __name__ == '__main__':
    main()
