#!/usr/bin/env python3
"""Rebuild compact answer structures from existing revisit HTML, offline."""
from __future__ import annotations

import argparse
from datetime import datetime, timezone
import hashlib
import json
from pathlib import Path
import re

from playwright.sync_api import sync_playwright
from doubao_answer_structure import capture_answer


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--input-dir', type=Path, required=True)
    parser.add_argument('--output-dir', type=Path, required=True)
    args = parser.parse_args()
    files = sorted(args.input_dir.glob('*.json'))
    if not files:
        parser.error('No revisit JSON files found')
    records = []
    for path in files:
        payload = path.read_bytes()
        record = json.loads(payload)
        structure = record.get('answer_structure', {})
        if not structure.get('html') or 'text' not in structure:
            parser.error(f'{path} has no saved answer HTML and text')
        original_path = Path(record.get('original_raw_file', ''))
        if not original_path.is_file():
            parser.error(f'{path}: original raw file not found: {original_path}')
        original_bytes = original_path.read_bytes()
        if hashlib.sha256(original_bytes).hexdigest() != record.get('original_raw_sha256'):
            parser.error(f'{path}: original raw file hash mismatch')
        prompt = json.loads(original_bytes).get('prompt', {}).get('text')
        if not prompt:
            parser.error(f'{path}: original prompt is missing')
        records.append((path, payload, record, prompt))
    args.output_dir.mkdir(parents=True, exist_ok=False)
    with sync_playwright() as pw:
        browser = pw.chromium.launch(channel='chrome', headless=True, args=['--no-sandbox', '--disable-dev-shm-usage'])
        page = browser.new_page()
        page.route('**/*', lambda route: route.abort())
        try:
            for path, payload, record, prompt in records:
                old = record['answer_structure']
                page.set_content(old['html'], wait_until='domcontentloaded')
                new = capture_answer(page)
                if new['state'] not in ('captured', 'partial'):
                    raise RuntimeError(f'{path}: {new}')
                # Keep the original browser's rendered text, not the appearance
                # of this unstyled offline HTML fragment.
                text = old['text']
                if new['followup_excluded']:
                    matches = list(re.finditer(r'(?:你可以告诉我|如果你告诉我)', text))
                    if matches:
                        text = text[:matches[-1].start()].rstrip()
                new['text'] = text
                new['prompt'] = prompt
                new['captured_at'] = old.get('captured_at')
                new['conversation_url'] = old.get('conversation_url')
                new['visible_answer_body_count'] = old.get('visible_answer_body_count')
                new['warnings'] = [w for w in old.get('warnings', []) if not w.startswith(('screenshot_', 'long_answer_screenshot_'))]
                new['state'] = 'partial' if new['warnings'] else 'captured'
                new['reprocessed_at'] = datetime.now(timezone.utc).isoformat()
                record['answer_structure'] = new
                record['reprocessed_from'] = {'file': str(path), 'sha256': hashlib.sha256(payload).hexdigest()}
                with (args.output_dir / path.name).open('x', encoding='utf-8') as output:
                    json.dump(record, output, ensure_ascii=False, indent=2)
                    output.write('\n')
                print(path.name, new['state'], flush=True)
        finally:
            browser.close()


if __name__ == '__main__':
    main()
