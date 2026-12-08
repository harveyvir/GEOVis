#!/usr/bin/env python3
"""Export saved revisit answer HTML and PNG images for visual review."""
import argparse
import base64
import json
from pathlib import Path


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--input-dir', type=Path, required=True)
    parser.add_argument('--output-dir', type=Path, required=True)
    args = parser.parse_args()
    if args.output_dir.exists():
        parser.error('Choose a new output directory')
    captures = []
    for path in sorted(args.input_dir.glob('*.json')):
        raw = json.loads(path.read_text(encoding='utf-8'))
        structure = raw.get('answer_structure', {})
        if not structure.get('html') or not structure.get('screenshot_png_base64'):
            continue
        captures.append((path.stem, raw.get('observation_id'), structure['html'],
                         base64.b64decode(structure['screenshot_png_base64'], validate=True)))
    if not captures:
        parser.error('No revisit captures with both HTML and screenshot')
    args.output_dir.mkdir(parents=True, exist_ok=False)
    index = []
    for stem, observation_id, html, png in captures:
        (args.output_dir / (stem + '.html')).write_text(html, encoding='utf-8')
        (args.output_dir / (stem + '.png')).write_bytes(png)
        index.append({'observation_id': observation_id, 'html': stem + '.html', 'screenshot': stem + '.png'})
    (args.output_dir / 'manifest.json').write_text(json.dumps(index, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')
    print(json.dumps({'exported': len(index), 'output_dir': str(args.output_dir)}))


if __name__ == '__main__':
    main()
