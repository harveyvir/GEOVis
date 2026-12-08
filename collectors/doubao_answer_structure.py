"""Capture answer text and Markdown without saving the full DOM or images."""
from __future__ import annotations

from datetime import datetime, timezone


ANSWER_SELECTOR = '[class*="markdown-body"], [data-testid="message_text_content"]'

# Render from the answer root, including text in generic container elements.
# Table UI and elements outside the answer body are deliberately not included.
MARKDOWN_JS = r'''root => {
 const norm = n => (n.innerText || n.textContent || '').trim();
 const last = root.lastElementChild;
 const lastText = last ? norm(last) : '';
 // These are explicit, trailing invitations in the observed Doubao answers,
 // not all divs with this class and not ordinary questions in the answer.
 const followup = last && /^(?:你可以告诉我|如果你告诉我)/.test(lastText)
   && /我(?:可以|能|会|帮你)/.test(lastText) ? last : null;
 function render(n) {
   if (n === followup) return '';
   if (n.nodeType === Node.TEXT_NODE) return n.nodeValue.replace(/\s+/g, ' ');
   if (n.nodeType !== Node.ELEMENT_NODE) return '';
   const tag = n.tagName.toLowerCase();
   if (['script','style','svg','canvas','button'].includes(tag) ||
       n.matches('[class*="table-header-"], [aria-hidden="true"]')) return '';
   if (tag === 'br') return '\n';
   if (tag === 'table') {
     const rows=Array.from(n.rows).map(r=>Array.from(r.cells).map(c=>norm(c).replace(/\|/g,'\\|').replace(/\s*\n\s*/g,' ')));
     if (!rows.length) return '';
     const width=Math.max(...rows.map(r=>r.length));
     const line=r=>'| '+Array.from({length:width},(_,i)=>r[i]||'').join(' | ')+' |';
     return '\n\n'+line(rows[0])+'\n'+line(Array(width).fill('---'))+rows.slice(1).map(r=>'\n'+line(r)).join('')+'\n\n';
   }
   if (tag === 'ul' || tag === 'ol') {
     const items=Array.from(n.children).filter(c=>c.tagName.toLowerCase()==='li');
     return '\n\n'+items.map((item,i)=>(tag==='ol'?(i+1)+'. ':'- ')+Array.from(item.childNodes).map(render).join('').trim()).join('\n')+'\n\n';
   }
   const content=Array.from(n.childNodes).map(render).join('');
   if (/^h[1-6]$/.test(tag)) return '\n\n'+'#'.repeat(Number(tag[1]))+' '+content.trim()+'\n\n';
   if (tag === 'blockquote') return '\n\n'+content.trim().split('\n').map(s=>'> '+s).join('\n')+'\n\n';
   if (tag === 'strong' || tag === 'b') return content.trim() ? '**'+content.trim()+'**' : '';
   if (tag === 'em' || tag === 'i') return content.trim() ? '*'+content.trim()+'*' : '';
   if (tag === 'a' && n.getAttribute('href')) return '['+content.trim()+']('+n.getAttribute('href')+')';
   if (tag === 'pre') return '\n\n```\n'+norm(n)+'\n```\n\n';
   if (tag === 'code') return '`'+content+'`';
   if (tag === 'img') return n.getAttribute('alt') ? '!['+n.getAttribute('alt')+']('+ (n.getAttribute('src')||'') +')' : '';
   if (['div','p','section','article','figure'].includes(tag)) return '\n\n'+content.trim()+'\n\n';
   return content;
 }
 let text=root.innerText;
 if (followup && text.trimEnd().endsWith(lastText)) text=text.trimEnd().slice(0,-lastText.length).trimEnd();
 return {text, markdown:render(root).replace(/\n[ \t]*\n(?:[ \t]*\n)+/g,'\n\n').trim(),
         followup_excluded:!!followup};
}'''


def capture_answer(page, prompt=None):
    """Use the last visible answer body; never fall back to the entire page."""
    try:
        candidates = page.locator(ANSWER_SELECTOR)
        visible = [candidates.nth(i) for i in range(candidates.count()) if candidates.nth(i).is_visible()]
        roots = [candidate for candidate in visible if not candidate.evaluate('(n) => !!n.parentElement.closest(\'[class*="markdown-body"], [data-testid="message_text_content"]\')')]
        if prompt:
            compact = lambda value: ' '.join(value.split())
            roots = [candidate for candidate in roots if compact(candidate.inner_text()) != compact(prompt)]
        if not roots:
            return {'state': 'unavailable', 'reason': 'answer_body_selector_not_found', 'captured_at': datetime.now(timezone.utc).isoformat()}
        data = roots[-1].evaluate(MARKDOWN_JS)
        warnings = ['multiple_answer_bodies_last_selected'] if len(roots) > 1 else []
        data.update({'version': 'doubao-answer-structure-v2', 'prompt': prompt, 'state': 'partial' if warnings else 'captured',
                     'warnings': warnings, 'captured_at': datetime.now(timezone.utc).isoformat(),
                     'conversation_url': page.url, 'boundary_review_required': True,
                     'visible_answer_body_count': len(roots)})
        return data
    except Exception as error:
        return {'state': 'failed', 'reason': f'{type(error).__name__}: {error}', 'captured_at': datetime.now(timezone.utc).isoformat()}
