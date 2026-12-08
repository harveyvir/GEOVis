#!/usr/bin/env python3
"""Capture Doubao consumer-web answers and displayed reference-panel links.

Uses the authenticated Chrome profile through Playwright/CDP. Search-summary
entries are expanded and scoped reference cards are captured with count checks.
"""
from __future__ import annotations

import argparse
import json
import os
import re
import shutil
import subprocess
import sys
import time
import uuid
from collections import Counter
from datetime import datetime, timezone
from pathlib import Path
from doubao_references import collect_references
from doubao_answer_structure import capture_answer

DEFAULT_BB = Path("/home/mhd0528/.nvm/versions/node/v22.22.2/lib/node_modules/@chhsiching/doubao-cli/node_modules/.bin/bb-browser")


def now() -> str:
    return datetime.now(timezone.utc).isoformat()


def parse_json(value: str) -> dict:
    start, end = value.find("{"), value.rfind("}")
    if start < 0 or end < start:
        raise ValueError(f"No JSON object in browser output: {value[-500:]}")
    result = json.loads(value[start:end + 1])
    if not isinstance(result, dict):
        raise ValueError("Expected JSON object")
    return result


def prompts(path: Path) -> list[dict]:
    rows, seen = [], set()
    for line_no, line in enumerate(path.read_text(encoding="utf-8").splitlines(), 1):
        if not line.strip() or line.lstrip().startswith("#"):
            continue
        try:
            item = json.loads(line)
        except json.JSONDecodeError as error:
            raise ValueError(f"{path}:{line_no}: {error.msg}") from error
        prompt_id, text = str(item.get("id", "")).strip(), str(item.get("text", "")).strip()
        if not prompt_id or not text:
            raise ValueError(f"{path}:{line_no}: id and text are required")
        if prompt_id in seen:
            raise ValueError(f"{path}:{line_no}: duplicate prompt id {prompt_id!r}")
        seen.add(prompt_id)
        rows.append({"id": prompt_id, "text": text, "intent": item.get("intent"), "purpose": item.get("purpose")})
    if not rows:
        raise ValueError(f"{path}: no prompts")
    return rows


def command(bb: Path, args: list[str], env: dict, timeout: int = 45, check: bool = True) -> subprocess.CompletedProcess:
    result = subprocess.run([str(bb), *args], text=True, capture_output=True, env=env, timeout=timeout)
    if check and result.returncode:
        raise RuntimeError(f"browser command failed ({result.returncode}): {result.stderr[-800:] or result.stdout[-800:]}")
    return result


def browser_json(bb: Path, args: list[str], env: dict, timeout: int = 45) -> dict:
    result = command(bb, args, env, timeout)
    return parse_json(result.stdout + result.stderr)


def write_json(path: Path, value: object) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(value, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")


def append_jsonl(path: Path, value: object) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    with path.open("a", encoding="utf-8") as output:
        output.write(json.dumps(value, ensure_ascii=False, separators=(",", ":")) + "\n")


SNAPSHOT_JS = r'''JSON.stringify((() => {
 const tidy=x=>(x||'').replace(/\s+/g,' ').trim();
 const abs=x=>{try{return new URL(x||'',location.href).href}catch{return x||''}};
 const visible=n=>{if(!n)return false;const s=getComputedStyle(n),r=n.getBoundingClientRect();return s.display!=='none'&&s.visibility!=='hidden'&&r.width>0&&r.height>0};
 const path=n=>{const p=[];for(let i=0;n&&i<6;i++,n=n.parentElement){let x=n.tagName.toLowerCase();if(n.id)x+='#'+n.id;else if(typeof n.className==='string'&&n.className.trim())x+='.'+n.className.trim().split(/\s+/).slice(0,2).join('.');p.push(x)}return p.join(' < ')};
 const link=(n,index)=>({index,text:tidy(n.innerText||n.textContent),title:n.getAttribute('title')||'',href:abs(n.getAttribute('href')),visible:visible(n),context_text:tidy((n.parentElement&&n.parentElement.innerText)||'').slice(0,1000),node_path:path(n),class_name:typeof n.className==='string'?n.className.slice(0,500):''});
 const anchors=Array.from(document.querySelectorAll('a[href]')).map(link).filter(x=>x.href);
 const pattern=/参考资料|参考来源|搜索来源|信息来源|来源|引用|相关链接/;
 const labels=Array.from(document.querySelectorAll('body *')).filter(n=>{const t=tidy(n.innerText);return visible(n)&&t&&t.length<120&&pattern.test(t)});
 const panels=[],seen=new Set();
 for(const label of labels){let panel=label;for(let i=0;panel&&i<6;i++,panel=panel.parentElement){const links=Array.from(panel.querySelectorAll('a[href]')).map(link).filter(x=>x.href);const sig=links.map(x=>x.href).join('|')+'|'+tidy(panel.innerText).slice(0,300);if(links.length||pattern.test(tidy(panel.innerText))){if(!seen.has(sig)){seen.add(sig);panels.push({label:tidy(label.innerText||label.textContent),text:tidy(panel.innerText).slice(0,5000),node_path:path(panel),links})}break}}}
 return {url:location.href,title:document.title,visible_text:tidy(document.body.innerText),anchors,source_label_count:labels.length,reference_panels:panels,captured_at:new Date().toISOString()};
})())'''

EXPAND_JS = r'''JSON.stringify((() => {const tidy=x=>(x||'').replace(/\s+/g,' ').trim(),pattern=/展开|查看全部|全部.{0,4}(来源|参考|资料|引用)|更多.{0,4}(来源|参考|资料|引用)/,clicked=[];for(const n of Array.from(document.querySelectorAll('button,[role="button"],a'))){const t=tidy(n.innerText||n.textContent),r=n.getBoundingClientRect(),s=getComputedStyle(n);if(pattern.test(t)&&s.display!=='none'&&s.visibility!=='hidden'&&r.width&&r.height){n.click();clicked.push(t.slice(0,200))}}return {clicked}})())'''


def snapshot(bb: Path, env: dict, tab: str) -> dict:
    return browser_json(bb, ["eval", SNAPSHOT_JS, "--tab", tab], env)


def reference_capture(page: dict) -> dict:
    panels = page.get("reference_panels") if isinstance(page.get("reference_panels"), list) else []
    links, seen = [], set()
    for panel_index, panel in enumerate(panels):
        if not isinstance(panel, dict):
            continue
        for link in panel.get("links", []):
            if not isinstance(link, dict):
                continue
            key = (str(link.get("href", "")), str(link.get("text", "")))
            if key[0] and key not in seen:
                seen.add(key)
                links.append({"panel_index": panel_index, **link})
    state = "captured" if panels else ("captured_empty" if page.get("source_label_count") else "unavailable")
    return {"state": state, "panels": panels, "links": links, "unique_link_count": len(links)}


def wait_for_answer(bb: Path, env: dict, tab: str, prompt: str, seconds: int) -> tuple[str, dict]:
    deadline, old_length, stable, last = time.monotonic() + seconds, None, 0, {}
    while time.monotonic() < deadline:
        last = snapshot(bb, env, tab)
        text = str(last.get("visible_text", ""))
        has_answer = (prompt in text or prompt[:30] in text) and len(text) > len(prompt) + 80
        stable = stable + 1 if has_answer and old_length == len(text) else 0
        if has_answer and stable >= 2:
            expanded = browser_json(bb, ["eval", EXPAND_JS, "--tab", tab], env)
            if expanded.get("clicked"):
                time.sleep(1)
                last = snapshot(bb, env, tab)
            last["expansion"] = expanded
            return "complete", last
        old_length = len(text)
        time.sleep(3)
    return "timeout", last


def run_collection(args: argparse.Namespace) -> int:
    bank = prompts(args.prompts)[:args.limit or None]
    if not args.bb.exists():
        raise FileNotFoundError(f"bb-browser not found: {args.bb}")
    run_dir = args.run_dir.resolve()
    metadata = {"run_id": args.run_id or datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%SZ"), "assistant":"doubao", "surface":"consumer_web_ui", "account_id":args.account_id, "prompt_count":len(bank), "created_at":now(), "collector_version":1}
    write_json(run_dir / "run.json", metadata)
    if args.dry_run:
        write_json(run_dir / "dry-run.json", {**metadata, "prompt_ids":[row["id"] for row in bank]})
        print(json.dumps({"status":"dry_run","run_dir":str(run_dir),"prompt_count":len(bank)}, ensure_ascii=False))
        return 0
    env=os.environ.copy()
    if args.home_dir: env["HOME"]=str(args.home_dir.resolve())
    opened=command(args.bb,["open","https://www.doubao.com/chat/"],env)
    found=re.search(r"tab:\s*([0-9a-fA-F]+)",opened.stdout)
    if not found: raise RuntimeError(f"Could not determine browser tab: {opened.stdout[-500:]}")
    tab=found.group(1)
    status=browser_json(args.bb,["site","doubao/check-login","--tab",tab],env,30)
    if not status.get("input_ready"): raise RuntimeError("Doubao chat input is not ready; use the existing login flow for this profile first")
    counts=Counter()
    for item in bank:
        observation_id=f"{metadata['run_id']}--{args.account_id}--{item['id']}--{uuid.uuid4().hex[:8]}"
        record={"observation_id":observation_id,**metadata,"prompt":item,"started_at":now()}
        try:
            command(args.bb,["goto","https://www.doubao.com/chat/","--tab",tab],env)
            time.sleep(1)
            sent=browser_json(args.bb,["site","doubao/send",item["text"],"--tab",tab],env)
            answer_state,page=wait_for_answer(args.bb,env,tab,item["text"],args.max_wait)
            record.update({"status":"complete" if answer_state=="complete" else "answer_timeout","answer_state":answer_state,"sent":sent,"page_snapshot":page,"reference_capture":reference_capture(page)})
        except Exception as error:
            record.update({"status":"failed","error":f"{type(error).__name__}: {error}"})
        record["completed_at"]=now()
        raw=run_dir/"raw"/f"{observation_id}.json"; write_json(raw,record)
        manifest={"observation_id":observation_id,"run_id":metadata["run_id"],"account_id":args.account_id,"prompt_id":item["id"],"status":record["status"],"answer_state":record.get("answer_state"),"reference_state":record.get("reference_capture",{}).get("state"),"reference_count":record.get("reference_capture",{}).get("unique_link_count"),"raw_file":str(raw.relative_to(run_dir)),"started_at":record["started_at"],"completed_at":record["completed_at"]}
        append_jsonl(run_dir/"observations.jsonl",manifest); counts[record["status"]]+=1; print(json.dumps(manifest,ensure_ascii=False))
        if record["status"]=="failed":
            print("Stopped after a failed observation; inspect its raw capture before retrying.",file=sys.stderr); break
        time.sleep(args.delay)
    write_json(run_dir/"summary.json",{**metadata,"finished_at":now(),"status_counts":dict(counts)})
    return 1 if counts["failed"] else 0


MAC_CHROME = "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome"
WINDOWS_CHROME_PATHS = (
    "/mnt/c/Program Files/Google/Chrome/Application/chrome.exe",
    "/mnt/c/Program Files (x86)/Google/Chrome/Application/chrome.exe",
)


def resolve_chrome() -> str | None:
    """Locate a Chrome binary: CHROME_PATH, PATH, macOS bundle, WSL Windows Chrome."""
    chrome = (
        os.environ.get("CHROME_PATH")
        or shutil.which("google-chrome")
        or shutil.which("google-chrome-stable")
    )
    if chrome:
        return chrome
    if os.path.exists(MAC_CHROME):
        return MAC_CHROME
    for candidate in WINDOWS_CHROME_PATHS:
        if os.path.exists(candidate):
            return candidate
    return None


def windows_profile_dir(profile: Path) -> str:
    """Translate a /mnt/<drive>/... profile dir to a Windows path for Windows Chrome.

    Windows Chrome cannot use a WSL-native path (e.g. /home/...); profiles
    must live on a Windows drive.
    """
    parts = profile.parts
    if len(parts) >= 3 and parts[0] == "/" and parts[1] == "mnt" and len(parts[2]) == 1:
        drive = parts[2].upper()
        rest = "\\".join(parts[3:])
        return f"{drive}:\\{rest}" if rest else f"{drive}:\\"
    raise RuntimeError(
        f"Profile dir {profile} is not on a Windows drive; Windows Chrome cannot use it. "
        "Put the profile under /mnt/c/... (e.g. /mnt/c/Users/<you>/doubao/account-0) "
        "or start Chrome manually with --remote-debugging-port and --user-data-dir."
    )


def run_collection_playwright(args: argparse.Namespace) -> int:
    """Phase 1 path: reuse the existing Chrome user-data-dir over CDP."""
    from playwright.sync_api import sync_playwright
    import urllib.request

    bank = prompts(args.prompts)[:args.limit or None]
    run_dir = args.run_dir.resolve()
    profile = args.profile_dir.resolve()
    port = args.cdp_port
    profile.mkdir(parents=True, exist_ok=True)
    meta = {"run_id": args.run_id or datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%SZ"), "assistant":"doubao", "surface":"consumer_web_ui", "account_id":args.account_id, "profile_dir":str(profile), "cdp_port":port, "prompt_count":len(bank), "collector_version":3, "created_at":now()}
    write_json(run_dir / "run.json", meta)
    if args.dry_run:
        write_json(run_dir / "dry-run.json", {**meta, "prompt_ids":[row["id"] for row in bank]})
        print(json.dumps({"status":"dry_run","run_dir":str(run_dir),"prompt_count":len(bank)}, ensure_ascii=False))
        return 0
    try:
        urllib.request.urlopen(f"http://127.0.0.1:{port}/json/version", timeout=1)
    except Exception:
        chrome = resolve_chrome()
        if not chrome:
            raise RuntimeError("Chrome not found; set CHROME_PATH")
        launch_profile = str(profile)
        if chrome.lower().endswith(".exe"):
            # Windows Chrome launched from WSL: it needs a Windows-style profile path.
            launch_profile = windows_profile_dir(profile)
        command_line = [chrome, "--no-sandbox", "--disable-dev-shm-usage", f"--remote-debugging-port={port}", f"--user-data-dir={launch_profile}", "--disable-extensions"]
        if not args.headed: command_line += ["--headless=new", "--disable-gpu"]
        subprocess.Popen(command_line, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        for _ in range(30):
            try: urllib.request.urlopen(f"http://127.0.0.1:{port}/json/version", timeout=1); break
            except Exception: time.sleep(1)
        else: raise RuntimeError(f"Chrome CDP did not start on port {port}")
    counts = Counter()
    with sync_playwright() as pw:
        browser = pw.chromium.connect_over_cdp(f"http://127.0.0.1:{port}", timeout=15000)
        context = browser.contexts[0]
        page = next((p for p in context.pages if "doubao.com" in p.url), None) or context.new_page()
        page.goto("https://www.doubao.com/chat/", wait_until="domcontentloaded", timeout=45000); page.wait_for_timeout(2000)
        input_locator = page.locator("textarea:visible, [contenteditable='true']:visible").first
        if login_visible(page) or not input_locator.is_visible(): raise RuntimeError(f"Doubao is not authenticated in profile {profile}; log in with this same profile first")
        for item in bank:
            oid=f"{meta['run_id']}--{args.account_id}--{item['id']}--{uuid.uuid4().hex[:8]}"; record={"observation_id":oid,**meta,"prompt":item,"started_at":now()}
            try:
                page.goto("https://www.doubao.com/chat/", wait_until="domcontentloaded", timeout=45000); page.wait_for_timeout(1000)
                field=page.locator("textarea:visible, [contenteditable='true']:visible").first
                field.fill(item["text"]); field.press("Enter")
                deadline=time.monotonic()+args.max_wait; old=None; stable=0; captured={}
                while time.monotonic()<deadline:
                    raw=page.evaluate(SNAPSHOT_JS); captured=json.loads(raw) if isinstance(raw,str) else raw; text=str(captured.get("visible_text","")); ready=(item["text"] in text or item["text"][:30] in text) and len(text)>len(item["text"])+80; stable=stable+1 if ready and old==len(text) else 0
                    if ready and stable>=2:
                        break
                    old=len(text); page.wait_for_timeout(3000)
                state="complete" if stable>=2 else "timeout"
                structure = capture_answer(page, item['text']) if state == 'complete' else {'state': 'unavailable', 'reason': 'answer_not_complete'}
                references = collect_references(page, args.reference_max_scrolls) if state == 'complete' else {'state': 'unavailable', 'links': [], 'unique_link_count': 0}
                record.update({"status":"complete" if state=="complete" else "answer_timeout","answer_state":state,"page_snapshot":captured,"answer_structure":structure,"reference_capture":references})
            except Exception as error: record.update({"status":"failed","error":f"{type(error).__name__}: {error}"})
            record["completed_at"]=now(); raw_path=run_dir/"raw"/f"{oid}.json"; write_json(raw_path,record)
            row={"observation_id":oid,"run_id":meta["run_id"],"account_id":args.account_id,"prompt_id":item["id"],"status":record["status"],"answer_state":record.get("answer_state"),"reference_state":record.get("reference_capture",{}).get("state"),"reference_count":record.get("reference_capture",{}).get("unique_link_count"),"raw_file":str(raw_path.relative_to(run_dir)),"started_at":record["started_at"],"completed_at":record["completed_at"]}; append_jsonl(run_dir/"observations.jsonl",row); counts[record["status"]]+=1; print(json.dumps(row,ensure_ascii=False))
            if record["status"]=="failed": break
            time.sleep(args.delay)
    write_json(run_dir/"summary.json",{**meta,"finished_at":now(),"status_counts":dict(counts)})
    return 1 if counts["failed"] else 0


def login_visible(page):
    controls = page.get_by_text('登录', exact=True)
    return any(controls.nth(index).is_visible() for index in range(controls.count()))


def capture_current_references(args):
    """Capture the selected already-open conversation without sending a prompt."""
    from playwright.sync_api import sync_playwright
    if args.out.exists():
        raise FileExistsError(f'Reference audit already exists: {args.out}')
    with sync_playwright() as pw:
        browser = pw.chromium.connect_over_cdp(f'http://127.0.0.1:{args.cdp_port}', timeout=15000)
        pages = [page for context in browser.contexts for page in context.pages
                 if 'doubao.com/chat' in page.url]
        if args.conversation_url:
            pages = [page for page in pages if page.url.rstrip('/') == args.conversation_url.rstrip('/')]
        if len(pages) != 1:
            raise RuntimeError('Select exactly one open Doubao conversation using --conversation-url')
        page = pages[0]
        if login_visible(page):
            raise RuntimeError('The selected Doubao page is not logged in')
        capture = collect_references(page, args.reference_max_scrolls)
        output = {'collector_version': 3, 'account_id': args.account_id,
                  'conversation_url': page.url, 'captured_at': now(),
                  'reference_capture': capture}
        # Never overwrite a previous reference audit.
        args.out.parent.mkdir(parents=True, exist_ok=True)
        with args.out.open('x', encoding='utf-8') as destination:
            json.dump(output, destination, ensure_ascii=False, indent=2)
            destination.write('\n')
        print(json.dumps({'state': capture['state'], 'expected_count': capture['expected_count'],
                          'captured_count': capture['captured_count'], 'link_count': capture['link_count'],
                          'out': str(args.out)}, ensure_ascii=False))
        return 0 if capture['state'] in ('captured', 'captured_empty') else 1


def revisit_answer(args):
    """Reopen an existing observation's conversation, without sending a prompt."""
    from playwright.sync_api import sync_playwright
    from urllib.parse import urlsplit
    if args.out.exists():
        raise FileExistsError(f'Output already exists: {args.out}')
    raw = json.loads(args.raw.read_text(encoding='utf-8'))
    url = raw.get('page_snapshot', {}).get('url', '')
    parsed = urlsplit(url)
    if parsed.scheme != 'https' or parsed.hostname not in ('www.doubao.com', 'doubao.com') or not re.fullmatch(r'/chat/[^/]+/?', parsed.path):
        raise ValueError('Raw capture does not contain a specific Doubao conversation URL')
    with sync_playwright() as pw:
        browser = pw.chromium.connect_over_cdp(f'http://127.0.0.1:{args.cdp_port}', timeout=15000)
        page = browser.contexts[0].new_page()
        try:
            page.goto(url, wait_until='domcontentloaded', timeout=45000)
            page.wait_for_timeout(3000)
            prompt = raw.get('prompt', {}).get('text', '')
            if login_visible(page) or urlsplit(page.url).path.rstrip('/') != parsed.path.rstrip('/'):
                raise RuntimeError('Conversation unavailable or profile is not authenticated')
            if not prompt or not page.get_by_text(prompt, exact=False).count():
                raise RuntimeError('Original prompt was not found in the reopened conversation')
            output = {'observation_id': raw.get('observation_id'), 'original_raw_file': str(args.raw),
                      'original_raw_sha256': __import__('hashlib').sha256(args.raw.read_bytes()).hexdigest(),
                      'account_id': raw.get('account_id'), 'revisit': True, 'answer_structure': capture_answer(page, prompt)}
            args.out.parent.mkdir(parents=True, exist_ok=True)
            with args.out.open('x', encoding='utf-8') as destination:
                json.dump(output, destination, ensure_ascii=False, indent=2)
                destination.write('\n')
            print(json.dumps({'observation_id': output['observation_id'], 'state': output['answer_structure']['state'], 'out': str(args.out)}, ensure_ascii=False))
            return 0 if output['answer_structure']['state'] == 'captured' else 1
        finally:
            page.close()


# Keep the old bb-browser implementation above for historical reference; all
# Phase 1 collection now goes through the Playwright/CDP profile path.
run_collection = run_collection_playwright


def main() -> int:
    parser=argparse.ArgumentParser(description=__doc__); subs=parser.add_subparsers(dest="command",required=True)
    validate=subs.add_parser("validate-prompts"); validate.add_argument("--prompts",type=Path,required=True)
    refs = subs.add_parser('capture-references', help='Capture references from an existing open conversation')
    refs.add_argument('--account-id', required=True)
    refs.add_argument('--cdp-port', type=int, default=18800)
    refs.add_argument('--conversation-url', help='Select the exact tab if several Doubao conversations are open')
    refs.add_argument('--out', type=Path, required=True)
    refs.add_argument('--reference-max-scrolls', type=int, default=20)
    revisit = subs.add_parser('revisit-answer', help='Reopen an existing conversation without sending a prompt')
    revisit.add_argument('--raw', type=Path, required=True)
    revisit.add_argument('--cdp-port', type=int, default=18800)
    revisit.add_argument('--out', type=Path, required=True)
    collect=subs.add_parser("collect"); collect.add_argument("--prompts",type=Path,required=True); collect.add_argument("--run-dir",type=Path,required=True); collect.add_argument("--account-id",required=True); collect.add_argument("--profile-dir",type=Path,required=True,help="Chrome user-data-dir for this account"); collect.add_argument("--cdp-port",type=int,default=18800); collect.add_argument("--run-id"); collect.add_argument("--limit",type=int); collect.add_argument("--max-wait",type=int,default=180); collect.add_argument("--delay",type=float,default=3); collect.add_argument("--reference-max-scrolls",type=int,default=20); collect.add_argument("--headed",action="store_true"); collect.add_argument("--dry-run",action="store_true")
    args=parser.parse_args()
    if args.command == 'capture-references':
        return capture_current_references(args)
    if args.command == 'revisit-answer':
        return revisit_answer(args)
    if args.command=="validate-prompts":
        bank=prompts(args.prompts); print(json.dumps({"valid":True,"prompt_count":len(bank),"prompt_ids":[row["id"] for row in bank]},ensure_ascii=False)); return 0
    return run_collection(args)


if __name__ == "__main__": raise SystemExit(main())
