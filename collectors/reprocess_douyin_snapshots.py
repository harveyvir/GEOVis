#!/usr/bin/env python3
"""Recover supported note text from saved HTML, without revisiting Douyin."""
import argparse
from datetime import datetime, timezone
import hashlib
from html.parser import HTMLParser
import json
from pathlib import Path
from urllib.parse import urlsplit

from douyin_metadata import PAGE_JS


class Canonical(HTMLParser):
    url = None

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == 'link' and attrs.get('rel') == 'canonical':
            self.url = attrs.get('href')


def reprocess(snapshots, output):
    if output.exists():
        raise FileExistsError(output)
    records = [json.loads(line) for line in snapshots.read_text(encoding='utf-8').splitlines() if line.strip()]
    from playwright.sync_api import sync_playwright
    recovered = 0
    with sync_playwright() as pw:
        browser = pw.chromium.launch(channel='chrome', headless=True, args=['--no-sandbox'])
        context = browser.new_context(java_script_enabled=False)
        for record in records:
            if record.get('title') or record.get('description') or record.get('state') != 'unavailable':
                continue
            metadata = record.get('meta_data') or {}
            filename = metadata.get('html_file')
            if not filename:
                continue
            path = (snapshots.parent / filename).resolve()
            if path.parent != snapshots.parent.resolve():
                raise ValueError('HTML must be in the snapshot directory')
            payload = path.read_bytes()
            if hashlib.sha256(payload).hexdigest() != metadata.get('html_sha256'):
                raise ValueError(f'HTML hash mismatch: {path}')
            html = payload.decode('utf-8')
            canonical = Canonical()
            canonical.feed(html)
            url = urlsplit(canonical.url or '')
            if url.hostname not in {'www.douyin.com', 'douyin.com'} or url.path.rstrip('/') != '/note/' + record['video_id']:
                continue
            page = context.new_page()
            try:
                page.route('**/*', lambda route: route.fulfill(status=200, content_type='text/html; charset=utf-8', body=html)
                           if route.request.is_navigation_request() else route.abort())
                page.goto(canonical.url, wait_until='domcontentloaded')
                data = page.evaluate(PAGE_JS, record['video_id'])
                if not data['dom_description'] or data['detail_video_id'] != record['video_id']:
                    continue
                lines = data['dom_description'].splitlines()
                record.update(title=lines[0].strip(), description='\n'.join(lines[1:]).strip(), state='partial',
                              author={'name': data['author_name'], 'followers': data['followers'], 'likes_received': data['likes_received']},
                              engagement=data['engagement'], reprocessed_from='saved_note_html',
                              reprocessed_at=datetime.now(timezone.utc).isoformat())
                record['meta_data']['error'] = None
                recovered += 1
            finally:
                page.close()
        browser.close()
    with output.open('x', encoding='utf-8') as handle:
        for record in records:
            handle.write(json.dumps(record, ensure_ascii=False) + '\n')
    return {'snapshot_count': len(records), 'recovered_notes': recovered, 'output': str(output)}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--snapshots', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    print(json.dumps(reprocess(args.snapshots, args.output)))


if __name__ == '__main__':
    main()
