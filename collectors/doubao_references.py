"""Collect displayed Doubao search-material cards, never generic page links."""
from __future__ import annotations

import re
from urllib.parse import urlsplit

SUMMARY_RE = re.compile(r"搜索\s*(\d+)\s*个关键词[，,、\s]*参考\s*(\d+)\s*篇资料")

# Prefer the innermost matching element. The summary itself is commonly a div,
# not a button, and its entire text need not be present in a single text node.
ENTRY_JS = r"""() => {
  const pattern = /搜索\s*(\d+)\s*个关键词[，,、\s]*参考\s*(\d+)\s*篇资料/;
  const visible = n => { const s=getComputedStyle(n), r=n.getBoundingClientRect(); return s.display!=='none' && s.visibility!=='hidden' && r.width>0 && r.height>0; };
  const nodes = Array.from(document.querySelectorAll('body *')).filter(n => visible(n) && pattern.test(n.innerText||'') && (n.innerText||'').length<200);
  const leaves = nodes.filter(n => !Array.from(n.children).some(c => pattern.test(c.innerText||'')));
  return leaves.map(n => {const m=(n.innerText||'').match(pattern); return {text:n.innerText.trim(),keyword_count:Number(m[1]),expected_count:Number(m[2]),tag:n.tagName};});
}"""

MARK_ENTRY_JS = r"""index => {
  const pattern = /搜索\s*(\d+)\s*个关键词[，,、\s]*参考\s*(\d+)\s*篇资料/;
  const visible = n => {const s=getComputedStyle(n),r=n.getBoundingClientRect();return s.display!=='none'&&s.visibility!=='hidden'&&r.width>0&&r.height>0;};
  const nodes=Array.from(document.querySelectorAll('body *')).filter(n=>visible(n)&&pattern.test(n.innerText||'')&&(n.innerText||'').length<200);
  const leaves=nodes.filter(n=>!Array.from(n.children).some(c=>pattern.test(c.innerText||'')));
  document.querySelectorAll('[data-geoflow-reference-entry]').forEach(n=>n.removeAttribute('data-geoflow-reference-entry'));
  const entry=leaves[index]; if(!entry)return false;
  entry.setAttribute('data-geoflow-reference-entry','active'); return true;
}"""

# A panel may be inline next to the entry, or rendered through a portal. Only
# scoped panel links are collected; sidebar/navigation/answer links are excluded.
PANEL_JS = r"""() => {
  const tidy=x=>(x||'').replace(/\s+/g,' ').trim();
  const visible=n=>{const s=getComputedStyle(n),r=n.getBoundingClientRect();return s.display!=='none'&&s.visibility!=='hidden'&&r.width>0&&r.height>0;};
  const external=n=>{try{const u=new URL(n.getAttribute('href'),location.href);return /^https?:$/.test(u.protocol)&&!/(^|\.)doubao\.com$/.test(u.hostname);}catch{return false;}};
  const entry=document.querySelector('[data-geoflow-reference-entry="active"]');
  const candidates=[];
  for(let n=entry&&entry.parentElement,i=0;n&&i<7&&n!==document.body;i++,n=n.parentElement){
    if(n.querySelector('[class*="markdown"]')||n.querySelector('textarea,[contenteditable="true"]'))break;
    if(Array.from(n.querySelectorAll('a[href]')).some(a=>external(a)&&visible(a))){candidates.push(n);break;}
  }
  const selectors='[role="dialog"],[role="listbox"],[data-reference-panel],[class*="reference-panel"],[class*="referencePanel"],[class*="search-material"],[class*="searchMaterial"],[class*="source-list"],[class*="sourceList"]';
  for(const n of document.querySelectorAll(selectors)){
    if(!visible(n))continue;
    if(n.matches('[role="dialog"],[role="listbox"]')&&!/参考|资料|来源/.test(n.innerText||''))continue;
    if(!candidates.some(p=>p.contains(n)))candidates.push(n);
  }
  // Unknown CSS classes: recognize links newly exposed by this entry click.
  // Their smallest shared container becomes the extraction scope.
  const exposed=Array.from(document.querySelectorAll('a[href]')).filter(n=>external(n)&&visible(n)&&!n.hasAttribute('data-geoflow-preexisting-link'));
  if(exposed.length){
    let root=exposed[0].parentElement;
    while(root&&root!==document.body&&!exposed.every(n=>root.contains(n)))root=root.parentElement;
    // Single visible card in a virtual list: include its scrolling ancestor.
    for(let parent=root&&root.parentElement,i=0;parent&&parent!==document.body&&i<5;i++,parent=parent.parentElement){
      if(parent.querySelector('textarea,[contenteditable="true"],[class*="markdown"]'))break;
      if(parent.scrollHeight>parent.clientHeight+4&&/(auto|scroll)/.test(getComputedStyle(parent).overflowY)){root=parent;break;}
    }
    if(root&&root!==document.body&&!root.querySelector('textarea,[contenteditable="true"],[class*="markdown"]'))candidates.push(root);
  }
  document.querySelectorAll('[data-geoflow-reference-panel]').forEach(n=>n.removeAttribute('data-geoflow-reference-panel'));
  let root=candidates.find(n=>Array.from(n.querySelectorAll('a[href]')).some(external))||candidates[0];
  if(!root)return {panel_found:false,items:[],text:'',html:'',scrollable:false};
  root.setAttribute('data-geoflow-reference-panel','active');
  const items=[]; const seen=new Set();
  for(const a of root.querySelectorAll('a[href]')){
    if(!external(a)||!visible(a))continue;
    const href=new URL(a.getAttribute('href'),location.href).href;
    if(seen.has(href))continue; seen.add(href);
    const card=a.closest('[data-reference-card],[data-material-index],li,[role="listitem"]')||a;
    const indexAttr=card.getAttribute('data-material-index');
    const text=tidy(card.innerText||card.textContent);
    const number=indexAttr||((text.match(/^(\d+)[.、\s]/)||[])[1]);
    items.push({position:number?Number(number):null,title:tidy(a.getAttribute('title')||a.innerText||a.textContent),href,card_text:text,html:card.outerHTML});
  }
  // Preserve visible link-less cards as evidence, never fabricate URLs.
  for(const card of root.querySelectorAll('[data-reference-card],[data-material-index],li,[role="listitem"]')){
    if(card.querySelector('a[href]')||!visible(card))continue;
    const text=tidy(card.innerText||card.textContent);if(!text)continue;
    const number=card.getAttribute('data-material-index')||((text.match(/^(\d+)[.、\s]/)||[])[1]);
    items.push({position:number?Number(number):null,title:text,href:null,card_text:text,html:card.outerHTML});
  }
  const scrolls=[root,...root.querySelectorAll('*')].filter(n=>n.scrollHeight>n.clientHeight+4&&/(auto|scroll)/.test(getComputedStyle(n).overflowY));
  return {panel_found:true,items,text:root.innerText||'',html:root.outerHTML,scrollable:scrolls.length>0};
}"""

SCROLL_JS = r"""() => {
  const root=document.querySelector('[data-geoflow-reference-panel="active"]');if(!root)return false;
  const nodes=[root,...root.querySelectorAll('*')].filter(n=>n.scrollHeight>n.clientHeight+4&&/(auto|scroll)/.test(getComputedStyle(n).overflowY));
  const node=nodes[0];if(!node)return false;const before=node.scrollTop;
  node.scrollTop=Math.min(node.scrollTop+Math.max(150,node.clientHeight*0.8),node.scrollHeight);
  node.dispatchEvent(new Event('scroll',{bubbles:true}));return node.scrollTop>before;
}"""


def valid_reference_url(value):
    if not value:
        return False
    parts = urlsplit(value)
    return parts.scheme in ('http', 'https') and bool(parts.hostname) and not (
        parts.hostname == 'doubao.com' or parts.hostname.endswith('.doubao.com')
    )


def summarise_capture(entries, screens, error=None):
    """Completeness follows displayed counts; unknown/failed is never empty."""
    items, seen = [], set()
    for entry_index, entry in enumerate(entries):
        for screen in screens:
            if screen.get('entry_index') != entry_index:
                continue
            for row in screen.get('items', []):
                href = row.get('href')
                if href and not valid_reference_url(href):
                    continue
                # Keep repeated URLs in distinct displayed positions; collapse
                # copies of the same card seen during scrolling.
                key = (entry_index, row.get('position'), href, row.get('title'))
                if key in seen:
                    continue
                seen.add(key)
                items.append({'entry_index': entry_index, **row})
    expected = sum(entry['expected_count'] for entry in entries) if entries else None
    missing_by_entry = []
    for index, entry in enumerate(entries):
        rows = [row for row in items if row['entry_index'] == index]
        expected_positions = set(range(1, entry['expected_count'] + 1))
        positions = {row['position'] for row in rows if row.get('position') is not None}
        missing_by_entry.append({
            'entry_index': index,
            'expected_count': entry['expected_count'],
            'captured_count': len(rows),
            'missing_positions': sorted(expected_positions - positions) if positions else None,
        })
    complete = bool(entries) and all(
        row['captured_count'] == row['expected_count'] and not row['missing_positions']
        for row in missing_by_entry
    )
    links = [row for row in items if valid_reference_url(row.get('href'))]
    if error:
        state = 'extraction_failed'
    elif not entries:
        state = 'unavailable'
    elif expected == 0:
        state = 'captured_empty'
    elif complete and len(links) == len(items):
        state = 'captured'
    else:
        state = 'partial'
    return {
        'state': state, 'entries': entries, 'expected_count': expected,
        'items': items, 'links': links, 'captured_count': len(items),
        'unique_link_count': len({row['href'] for row in links}),
        'link_count': len(links), 'count_complete': complete,
        'link_complete': complete and len(links) == len(items),
        'missing_by_entry': missing_by_entry, 'screens': screens, 'error': error,
    }


def collect_references(page, max_scrolls=20):
    entries, screens = [], []
    try:
        entries = page.evaluate(ENTRY_JS)
        for index, entry in enumerate(entries):
            if entry['expected_count'] == 0:
                continue
            page.evaluate(MARK_ENTRY_JS, index)
            page.evaluate("""() => document.querySelectorAll('a[href]').forEach(n => {
                n.removeAttribute('data-geoflow-preexisting-link');
                if(n.getBoundingClientRect().width && n.getBoundingClientRect().height)
                    n.setAttribute('data-geoflow-preexisting-link','true');
            })""")
            before = page.evaluate(PANEL_JS)
            # Only click a collapsed entry. A pre-opened panel is preserved.
            if not before['panel_found']:
                page.locator('[data-geoflow-reference-entry="active"]').click(timeout=5000)
                page.wait_for_timeout(700)
            for step in range(max_scrolls + 1):
                screen = page.evaluate(PANEL_JS)
                screens.append({'entry_index': index, 'step': step, **screen})
                current = summarise_capture(entries, screens)
                info = current['missing_by_entry'][index]
                if info['captured_count'] == entry['expected_count'] and not info['missing_positions']:
                    break
                if step == max_scrolls or not page.evaluate(SCROLL_JS):
                    break
                page.wait_for_timeout(350)
            # Restore the panel we opened so the next entry cannot collect its
            # predecessor's portal links. Clicking an already open panel is safe.
            if not before['panel_found']:
                page.locator('[data-geoflow-reference-entry="active"]').click(timeout=5000)
                page.wait_for_timeout(150)
        return summarise_capture(entries, screens)
    except Exception as error:
        return summarise_capture(entries, screens, f'{type(error).__name__}: {error}')
