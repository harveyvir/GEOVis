"""Discover brand names in answer tables and explicit brand lists.

No catalogue is needed for discovery. Shared spellings in bilingual brand cells
provide provisional alias groups; human review is still required for identity.
Offsets always refer to answer text, and table evidence refers to Markdown.
"""
import hashlib
import json
import re


def key(name):
    return re.sub(r'\s+', '', name).casefold()


def _names(cell, brand_column=False):
    cell = re.sub(r'\[([^]]+)\]\([^)]*\)', r'\1', cell).replace('**', '').strip()
    cell = re.sub(r'^[\s\d]+[.、]\s*', '', cell)
    cell = re.sub(r'(?:空气净化器|行车记录仪|基础款|薄针织|开放式|动态护膝|护膝|髌骨带).*$', '', cell).strip()
    match = re.match(r'(\d+\s*[\u4e00-\u9fff]+|[\u4e00-\u9fff]+|[A-Za-z][A-Za-z&.-]*|\d{3,})(?=\s|[（(]|$)', cell)
    if not match:
        return []
    name = match.group(1).strip()
    if name in {'品牌', '型号', '名称', '机型', '无品牌', '其他', '杂牌', '通用'}:
        return []
    names = [name]
    tail = cell[match.end():].strip()
    # A Chinese/Latin name pair in an explicit brand list is alias evidence.
    # Product/model columns only contribute the leading brand, never a model.
    if brand_column:
        pair = re.match(r'([A-Za-z][A-Za-z&.-]*|[\u4e00-\u9fff]{2,8})(?=\s|[（(]|$)', tail)
        if pair and not re.search(r'护膝|系列|款|专业|德国|美国|国产', pair.group(1)):
            names.append(pair.group(1))
        parentheses = re.search(r'[（(]([^）)]+)[）)]', tail)
        if parentheses:
            alternate = re.split(r'[，,]', parentheses.group(1))[0].strip()
            if re.fullmatch(r'[\u4e00-\u9fff]{2,6}|[A-Za-z][A-Za-z&.-]+', alternate) and alternate not in {'德国', '美国', '中国', '日本', '国产', '进口'}:
                names.append(alternate)
    return list(dict.fromkeys(names))


def discover(answer):
    """Return evidence-bearing name groups from supported textual structures."""
    if answer.get('state') != 'extracted':
        return []
    markdown = answer.get('markdown') or ''
    lines = markdown.splitlines()
    groups, headers, table_index, row_index = [], None, -1, 0
    brand_section = False
    for line in lines:
        if re.match(r'^#{1,6}\s', line):
            heading = re.sub(r'^#+\s*', '', line)
            if len(re.match(r'^#+', line).group()) <= 2:
                brand_section = bool(re.search(r'品牌|专业高端|中端性价比|入门平价', heading))
        if line.strip().startswith('|'):
            cells = [c.strip().replace(r'\|', '|') for c in re.split(r'(?<!\\)\|', line.strip().strip('|'))]
            if all(re.fullmatch(r':?-+:?', c) for c in cells):
                continue
            if headers is None:
                headers, table_index, row_index = cells, table_index + 1, 0
                continue
            row_index += 1
            brand_cols = [i for i, h in enumerate(headers) if h in {'品牌', '推荐品牌', '品牌名称'}]
            model_cols = [i for i, h in enumerate(headers) if h in {'型号', '机型', '名称', '产品', '产品名称', '推荐型号'}]
            for col in brand_cols or model_cols:
                if col >= len(cells):
                    continue
                for part in re.split(r'[、,，;；]', cells[col]) if brand_cols else [cells[col]]:
                    names = _names(part, bool(brand_cols))
                    if names:
                        groups.append({'names': names, 'method': 'table_brand_column' if brand_cols else 'table_model_column',
                                       'table_index': table_index, 'row_index': row_index,
                                       'column': headers[col], 'cell': cells[col], 'evidence': line})
            continue
        headers = None
        bullet = re.match(r'^\s*[-*]\s+\*\*(.+?)\*\*\s*[：:]', line)
        if brand_section and bullet:
            names = _names(bullet.group(1), True)
            if names:
                groups.append({'names': names, 'method': 'explicit_brand_list', 'evidence': line})
    return groups


def expand_aliases(answers, aliases):
    """Learn provisional aliases across this batch, retaining stable registry IDs."""
    groups = []
    for answer in answers:
        groups.extend(discover(answer))
    clusters = []
    for group in groups:
        names = list(group['names'])
        hits = [c for c in clusters if {key(n) for n in c} & {key(n) for n in names}]
        merged = []
        for cluster in hits:
            merged.extend(cluster)
            clusters.remove(cluster)
        clusters.append(list(dict.fromkeys(merged + names)))
    result = list(aliases)
    for names in clusters:
        registered = {a['brand_id']: a for a in aliases if key(a['alias']) in {key(n) for n in names}}
        if len(registered) > 1:
            # Do not silently merge two registry entities because of one cell.
            continue
        entity = next(iter(registered.values())) if registered else {
            'brand_id': 'candidate:' + hashlib.sha256(key(names[0]).encode()).hexdigest()[:16],
            'canonical_name': re.sub(r'\s+', '', names[0])}
        existing = {(a['brand_id'], a['alias']) for a in result}
        for name in names:
            if (entity['brand_id'], name) not in existing:
                result.append({'brand_id': entity['brand_id'], 'canonical_name': entity['canonical_name'],
                               'alias': name, 'resolution_confidence': 'structure_discovered_unreviewed'})
            compact = re.sub(r'\s+', '', name)
            if compact != name and (entity['brand_id'], compact) not in existing:
                result.append({'brand_id': entity['brand_id'], 'canonical_name': entity['canonical_name'],
                               'alias': compact, 'resolution_confidence': 'structure_discovered_unreviewed'})
    return sorted(result, key=lambda a: len(a['alias']), reverse=True)


def annotate(matches, answer):
    groups = discover(answer)
    for mention in matches:
        evidence = [g for g in groups if any(key(n) == key(mention['raw_span']) for n in g['names'])]
        if evidence:
            mention['structure_evidence'] = evidence
    return matches


def add_semantic_discoveries(aliases, answers, path):
    """Accept model/reviewer discoveries only with literal answer evidence.

    This is a validation boundary, not a call to an external model service.
    The supplied file records how the names were recognized after capture.
    """
    if path is None:
        return aliases
    result = list(aliases)
    for line in path.read_text(encoding='utf-8').splitlines():
        if not line.strip() or line.lstrip().startswith('#'):
            continue
        row = json.loads(line)
        answer = answers.get(row.get('observation_id'), {})
        evidence = row.get('evidence', '')
        canonical = row.get('canonical_name', '')
        spellings = row.get('aliases') or [canonical]
        if not canonical or not evidence or answer.get('state') != 'extracted' or evidence not in (answer.get('text') or ''):
            raise ValueError('Semantic discovery requires a known answer and an exact evidence passage')
        if not all(isinstance(name, str) and name and name in evidence for name in spellings):
            raise ValueError('Every discovered spelling must occur in its evidence passage')
        matches = {a['brand_id']: a for a in result if key(a['alias']) in {key(n) for n in spellings}}
        if len(matches) > 1:
            raise ValueError('Semantic discovery would merge conflicting brand identities')
        identity = next(iter(matches.values())) if matches else {
            'brand_id': 'candidate:' + hashlib.sha256(key(canonical).encode()).hexdigest()[:16],
            'canonical_name': canonical}
        for name in spellings:
            if any(a['brand_id'] == identity['brand_id'] and a['alias'] == name for a in result):
                continue
            result.append({**identity, 'alias': name, 'resolution_confidence': 'semantic_discovery_unreviewed',
                           'discovery_evidence': row})
    return sorted(result, key=lambda a: len(a['alias']), reverse=True)
