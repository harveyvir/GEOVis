#!/usr/bin/env python3
"""Collect textual metadata from stored Douyin reference URLs via Playwright."""
from __future__ import annotations

import argparse
from datetime import datetime, timezone
import hashlib
import json
from pathlib import Path
import re
import sys
from urllib.parse import urlsplit


def now():
    return datetime.now(timezone.utc).isoformat()


def video_id(url):
    parsed = urlsplit(url)
    if parsed.scheme != 'https' or parsed.hostname not in {'www.iesdouyin.com', 'iesdouyin.com', 'www.douyin.com', 'douyin.com'}:
        return None
    match = re.fullmatch(r'/(?:share/)?video/(\d+)/?', parsed.path)
    return match.group(1) if match else None


def source_rows(path, limit=None):
    grouped = {}
    for line in path.read_text(encoding='utf-8').splitlines():
        if not line.strip():
            continue
        row = json.loads(line)
        url = row.get('canonical_url') or row.get('url')
        vid = video_id(url or '')
        if not vid or not row.get('source_id'):
            continue
        source = grouped.setdefault(vid, {'video_id': vid, 'url': url, 'source_ids': set(), 'observation_ids': set()})
        source['source_ids'].add(row['source_id'])
        if row.get('observation_id'):
            source['observation_ids'].add(row['observation_id'])
        source['observation_ids'].update(row.get('observation_ids') or [])
    result = [{**item, 'source_ids': sorted(item['source_ids']), 'observation_ids': sorted(item['observation_ids'])} for item in grouped.values()]
    return result[:limit] if limit is not None else result


def pending_sources(sources, snapshots):
    latest = {}
    for line in snapshots.read_text(encoding='utf-8').splitlines():
        if line.strip():
            record = json.loads(line)
            latest[record['video_id']] = record
    done = {vid for vid, record in latest.items()
            if record.get('state') == 'partial' and (record.get('title') or record.get('description'))}
    return [source for source in sources if source['video_id'] not in done]


PAGE_JS = r'''videoId => {
 const attr = (sel, key) => document.querySelector(sel)?.getAttribute(key) || null;
 const norm = n => (n?.innerText || n?.textContent || '').trim();
 const visible = n => {const s=getComputedStyle(n), r=n.getBoundingClientRect(); return s.display!=='none'&&s.visibility!=='hidden'&&r.width>0&&r.height>0};
 const note = location.pathname.replace(/\/$/,'')==='/note/'+videoId ? document.querySelector('[data-e2e="note-detail"]') : null;
 const detail = Array.from(document.querySelectorAll('[data-e2e="detail-video-info"]')).find(n => n.getAttribute('data-e2e-aweme-id')===videoId) || document.querySelector('[data-e2e="detail-video-info"]');
 const desc = note?.querySelector('.Bfj9rfeR') || (detail && detail.querySelector('h1')) || Array.from(document.querySelectorAll('[data-e2e="video-desc"],[data-e2e="browse-video-desc"],[data-e2e="video-detail-desc"],[class*="video-info-detail"]')).find(visible);
 // Scope creator panels to the matching detail container; duplicates of the
 // same profile are normal, while different profiles or names are ambiguous.
 const post = note || (detail?.getAttribute('data-e2e-aweme-id')===videoId ? detail.closest('[data-e2e="video-detail"]') : null);
 const candidates = Array.from(post?.querySelectorAll(note ? '[data-e2e="user-info"]' : '[data-e2e="related-video"] [data-e2e="user-info"]') || []).map(n => {
   const links=Array.from(n.querySelectorAll('a[href]')).filter(a=>{try{return new URL(a.href,location.href).pathname.startsWith('/user/')}catch{return false}});
   const named=links.find(a=>norm(a.querySelector('[data-click-from="title"]')))||links.find(a=>norm(a));
   if (!named) return null;
   const name=norm(named.querySelector('[data-click-from="title"]'))||norm(named);
   const profile=new URL(named.href,location.href).pathname.replace(/\/$/,'');
   return {name,profile,text:norm(n)};
 }).filter(Boolean);
 const identities=new Set(candidates.map(c=>c.profile+'\n'+c.name));
 const meta=attr('meta[name="description"]','content')||'';
 const metaTail=meta.includes(' - ')?meta.slice(meta.lastIndexOf(' - ')+3):'';
 const metaName=metaTail.match(/^(.+?)于\d{8}发布在抖音/)?.[1]||null;
 const author=identities.size===1 && (!metaName || metaName===candidates[0].name) ? (candidates.find(c=>/粉丝/.test(c.text)&&/获赞/.test(c.text)) || candidates[0]) : null;
 const authorText = author?.text || '';
 function count(label) {
   const m=authorText.match(new RegExp(label+'\\s*([\\d,.]+(?:\\s*[万亿wW])?)'));
   return m ? m[1].replace(/\s+/g,'') : null;
 }
 // Only read controls from the same detail container as the requested post.
 // These are passive reads: never click the like, comment, save or share UI.
 function engagement(selector) {
   const value=norm(post?.querySelector(selector)).replace(/\s+/g,'');
   return /^[\d,.]+(?:[万亿wW])?$/.test(value) ? value : null;
 }
 const body = document.body?.innerText || '';
 const loginPanel=document.querySelector('#douyin_login_comp_flat_panel');
 // A login dialog may contain “验证码登录”; that is not itself a security challenge.
 const outsideLogin=loginPanel && visible(loginPanel) ? body.replace(norm(loginPanel),'') : body;
 return {dom_description:norm(desc)||null,
   detail_video_id:note ? videoId : detail?.getAttribute('data-e2e-aweme-id')||null,
   post_type:note ? 'note' : 'video',
   author_name:author?.name||null, followers:count('粉丝'), likes_received:count('获赞'),
   engagement:{likes:engagement('[data-e2e="video-player-digg"]'),
     comments:engagement('[data-e2e="feed-comment-icon"]'),
     favorites:engagement('[data-e2e="video-player-collect"]'),
     shares:engagement('[data-e2e="video-player-share"]')},
   og_description:attr('meta[property="og:description"]','content'),
   challenge:/安全验证|人机验证|访问过于频繁|请完成验证|滑块验证|拖动滑块/.test(body) || /请输入验证码/.test(outsideLogin),
   login_required:!!(loginPanel && visible(loginPanel)) || /^\s*(?:请先)?登录后(?:查看|观看)\s*$/.test(body) || Array.from(document.querySelectorAll('[role="dialog"], [class*="login"]')).some(n=>visible(n)&&/扫码登录|手机登录|手机号登录|登录抖音/.test(norm(n))),
   loading:body.includes('视频数据加载中')};
}'''


def collect_metadata(page, source, wait_ms=30000, manual_verification=None):
    """Capture only post text and creator's displayed aggregate counts."""
    requested = source['url']
    output = {'schema_version': 'douyin-source-v4', **source, 'captured_at': now(),
              'state': 'failed', 'title': None, 'description': None,
              'author': {'name': None, 'followers': None, 'likes_received': None},
              'engagement': {'likes': None, 'comments': None, 'favorites': None, 'shares': None},
              'meta_data': {'error': None}}
    try:
        # Avoid fetching video media while retaining normal page resources.
        page.route('**/*', lambda route: route.abort() if route.request.resource_type == 'media' else route.fallback())
        page.goto(requested, wait_until='domcontentloaded', timeout=45000)
        try:
            page.wait_for_function('''id => {
              const body=document.body?.innerText || '';
              if (/安全验证|验证码|访问过于频繁|人机验证|登录后查看|登录后观看|扫码登录|手机登录|手机号登录|登录抖音/.test(body)) return true;
              const d=Array.from(document.querySelectorAll('[data-e2e="detail-video-info"]')).find(n=>n.getAttribute('data-e2e-aweme-id')===id);
              const n=d?.querySelector('h1') || document.querySelector('[data-e2e="note-detail"] .Bfj9rfeR, [data-e2e="video-desc"], [data-e2e="browse-video-desc"], [data-e2e="video-detail-desc"], [class*="video-info-detail"]');
              return !!(n && (n.innerText || n.textContent || '').trim());
            }''', arg=source['video_id'], timeout=wait_ms)
        except Exception:
            pass
        final = urlsplit(page.url)
        if final.hostname not in {'www.iesdouyin.com', 'iesdouyin.com', 'www.douyin.com', 'douyin.com'}:
            output.update(state='unsupported', meta_data={'error': 'redirect_outside_douyin'})
            return output, None
        if video_id(page.url) not in (None, source['video_id']):
            output.update(state='failed', meta_data={'error': 'redirect_video_id_mismatch'})
            return output, None
        dismiss_attempted = False
        def inspect():
            nonlocal dismiss_attempted
            result = page.evaluate(PAGE_JS, source['video_id'])
            if result['login_required'] and not result['challenge'] and not dismiss_attempted:
                dismiss_attempted = True
                # Only the observed close icon adjacent to the login panel title.
                # Do not click generic X buttons or security challenges.
                panel = page.locator('#douyin_login_comp_flat_panel')
                close = panel.locator('#douyin_login_comp_flat_panel_title + div')
                try:
                    if panel.is_visible() and close.count() == 1 and close.locator('svg').count() == 1 and close.is_visible():
                        close.click(timeout=3000)
                        page.wait_for_timeout(300)
                except Exception:
                    pass
                result = page.evaluate(PAGE_JS, source['video_id'])
            return result
        data = inspect()
        if (data['challenge'] or data['login_required']) and manual_verification:
            reason = 'challenge' if data['challenge'] else 'login_required'
            if manual_verification(page, reason):
                page.wait_for_timeout(1000)
                data = inspect()
                if not data['challenge'] and not data['login_required'] and not data['dom_description']:
                    try:
                        page.wait_for_selector('[data-e2e="detail-video-info"] h1', timeout=wait_ms)
                    except Exception:
                        pass
                    data = inspect()
                final = urlsplit(page.url)
                if final.hostname not in {'www.iesdouyin.com', 'iesdouyin.com', 'www.douyin.com', 'douyin.com'}:
                    output.update(state='unsupported', meta_data={'error': 'redirect_outside_douyin'})
                    return output, None
                if video_id(page.url) not in (None, source['video_id']):
                    output.update(state='failed', meta_data={'error': 'redirect_video_id_mismatch'})
                    return output, None
        if data['challenge'] or data['login_required']:
            state = 'challenge' if data['challenge'] else 'login_required'
            output.update(state=state, meta_data={'error': 'challenge_visible' if state == 'challenge' else 'login_required'})
            return output, page.content()
        if not data['dom_description']:
            try:
                page.wait_for_selector('[data-e2e="detail-video-info"] h1', timeout=wait_ms)
            except Exception:
                pass
            data = inspect()
        expand = page.locator('[data-e2e="note-detail"] .RMlWQIcN, [data-e2e="detail-video-info"], [data-e2e="video-desc"], [data-e2e="browse-video-desc"], [data-e2e="video-detail-desc"], [class*="video-info-detail"]').get_by_text('展开', exact=True)
        if not data['challenge'] and not data['login_required'] and expand.count() and expand.first.is_visible():
            expand.first.click(timeout=3000)
            page.wait_for_timeout(300)
        data = inspect()
        if data['dom_description'] and data['post_type'] != 'note' and not data['challenge'] and not data['login_required'] and not (data['followers'] and data['likes_received']):
            # The creator panel can load after the post itself. Wait briefly for
            # identity-linked counts; retain null if the page never exposes them.
            try:
                page.wait_for_function(r'''id => {
                    const detail=Array.from(document.querySelectorAll('[data-e2e="detail-video-info"]')).find(n=>n.getAttribute('data-e2e-aweme-id')===id);
                    const post=detail?.closest('[data-e2e="video-detail"]') || (location.pathname.replace(/\/$/,'')==='/note/'+id ? document.querySelector('[data-e2e="note-detail"]') : null);
                    return Array.from(post?.querySelectorAll('[data-e2e="related-video"] [data-e2e="user-info"]')||[]).some(n=>n.innerText.includes('粉丝')&&n.innerText.includes('获赞'));
                }''', arg=source['video_id'], timeout=min(wait_ms, 10000))
                data = inspect()
            except Exception:
                pass
        if data['dom_description'] and not data['challenge'] and not data['login_required'] and not all(data['engagement'].values()):
            try:
                page.wait_for_function(r'''id => {
                    const detail=Array.from(document.querySelectorAll('[data-e2e="detail-video-info"]')).find(n=>n.getAttribute('data-e2e-aweme-id')===id);
                    const post=detail?.closest('[data-e2e="video-detail"]') || (location.pathname.replace(/\/$/,'')==='/note/'+id ? document.querySelector('[data-e2e="note-detail"]') : null);
                    return !!post && ['video-player-digg','feed-comment-icon','video-player-collect','video-player-share'].every(k=>/^[\d,.]+(?:[万亿wW])?$/.test((post.querySelector('[data-e2e="'+k+'"]')?.innerText||'').replace(/\s+/g,'')));
                }''', arg=source['video_id'], timeout=min(wait_ms, 10000))
            except Exception:
                pass
            data = inspect()
        # A prompt can appear while the creator/counter panels are loading.
        if (data['challenge'] or data['login_required']) and manual_verification:
            reason = 'challenge' if data['challenge'] else 'login_required'
            if manual_verification(page, reason):
                page.wait_for_timeout(1000)
                data = inspect()
                final = urlsplit(page.url)
                if final.hostname not in {'www.iesdouyin.com', 'iesdouyin.com', 'www.douyin.com', 'douyin.com'}:
                    output.update(state='unsupported', meta_data={'error': 'redirect_outside_douyin'})
                    return output, None
                if video_id(page.url) not in (None, source['video_id']):
                    output.update(state='failed', meta_data={'error': 'redirect_video_id_mismatch'})
                    return output, None
        html = page.content()
        if data['detail_video_id'] and data['detail_video_id'] != source['video_id']:
            output.update(state='failed', meta_data={'error': 'page_video_id_mismatch'})
            return output, html
        if data['challenge']:
            output.update(state='challenge', meta_data={'error': 'challenge_visible'})
            return output, html
        if data['login_required']:
            output.update(state='login_required', meta_data={'error': 'login_required'})
            return output, html
        desc = data['dom_description'] or data['og_description']
        if desc:
            lines = desc.splitlines()
            output['title'] = lines[0].strip()
            output['description'] = '\n'.join(lines[1:]).strip()
            output['author'] = {'name': data['author_name'], 'followers': data['followers'], 'likes_received': data['likes_received']}
            output['engagement'] = data['engagement']
            # DOM or OG content may still be truncated or incomplete: keep this
            # partial until audited, even if all requested fields are visible.
            output['state'] = 'partial'
            output['meta_data']['error'] = None if data['dom_description'] else 'description_from_preview_may_be_truncated'
        else:
            output['state'] = 'unavailable'
            output['meta_data']['error'] = 'page_still_loading' if data['loading'] else 'description_not_exposed'
        return output, html
    except Exception as error:
        output.update(state='failed', meta_data={'error': f'{type(error).__name__}: {error}'})
        return output, None
    finally:
        try:
            page.unroute_all(behavior='ignoreErrors')
        except Exception:
            pass


def main():
    from playwright.sync_api import sync_playwright
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--references', type=Path, required=True, help='references.jsonl or source-review-queue.jsonl')
    parser.add_argument('--output-dir', type=Path, required=True)
    browser_mode = parser.add_mutually_exclusive_group(required=True)
    browser_mode.add_argument('--cdp-port', type=int, help='Dedicated logged-in Douyin Chrome CDP port')
    browser_mode.add_argument('--headless', action='store_true', help='Use a fresh anonymous headless Chrome session')
    parser.add_argument('--limit', type=int, default=3)
    parser.add_argument('--wait-ms', type=int, default=30000, help='Wait for post content, in milliseconds (default: 30000)')
    parser.add_argument('--resume', action='store_true', help='Append missing/failed videos to an existing snapshot directory; skip videos with captured text')
    parser.add_argument('--manual-verification', action='store_true', help='Pause on login/challenge so you can resolve it in the connected Chrome window')
    args = parser.parse_args()
    if args.limit <= 0:
        parser.error('--limit must be positive')
    if args.wait_ms <= 0:
        parser.error('--wait-ms must be positive')
    if args.manual_verification and not args.cdp_port:
        parser.error('--manual-verification requires a visible Chrome connected with --cdp-port')
    if args.manual_verification and not sys.stdin.isatty():
        parser.error('--manual-verification requires an interactive terminal')
    sources = source_rows(args.references, args.limit)
    if not sources:
        parser.error('No supported Douyin video URLs')
    snapshot_file = args.output_dir / 'snapshots.jsonl'
    if args.resume:
        if not snapshot_file.is_file():
            parser.error('--resume requires an existing snapshots.jsonl')
        sources = pending_sources(sources, snapshot_file)
        if not sources:
            print('All requested videos already have captured text.')
            return
    elif args.output_dir.exists():
        parser.error('Choose a fresh --output-dir, or use --resume')
    with sync_playwright() as pw:
        if args.cdp_port:
            browser = pw.chromium.connect_over_cdp(f'http://127.0.0.1:{args.cdp_port}', timeout=15000)
            context = browser.contexts[0]
        else:
            browser = pw.chromium.launch(channel='chrome', headless=True, args=['--no-sandbox', '--disable-dev-shm-usage'])
            context = browser.new_context()
        args.output_dir.mkdir(parents=True, exist_ok=args.resume)
        with snapshot_file.open('a' if args.resume else 'x', encoding='utf-8') as output:
            for source in sources:
                page = context.new_page()
                try:
                    def ask_user(open_page, reason):
                        print(f'\n{reason} for {source["video_id"]}. Use the connected Chrome window to close the login prompt or complete verification, then return to the post.', flush=True)
                        try:
                            input('Press Enter to continue, or Ctrl+C to stop: ')
                            return True
                        except EOFError:
                            return False
                    record, html = collect_metadata(page, source, args.wait_ms, ask_user if args.manual_verification else None)
                    if html is not None:
                        name = f"{source['video_id']}.html"
                        if (args.output_dir / name).exists():
                            name = f"{source['video_id']}--{datetime.now(timezone.utc).strftime('%Y%m%dT%H%M%S%fZ')}.html"
                        payload = html.encode('utf-8')
                        (args.output_dir / name).write_bytes(payload)
                        record['meta_data']['html_file'] = name
                        record['meta_data']['html_sha256'] = hashlib.sha256(payload).hexdigest()
                    output.write(json.dumps(record, ensure_ascii=False) + '\n')
                    output.flush()
                    print(json.dumps({'video_id': source['video_id'], 'state': record['state']}, ensure_ascii=False), flush=True)
                    if record['state'] in {'challenge', 'login_required'}:
                        break
                finally:
                    page.close()
        if args.headless:
            browser.close()


if __name__ == '__main__':
    main()
