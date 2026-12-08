/**
 * GEOVis dashboard interactivity (P5 — vanilla JS + axios, no framework).
 *
 * The dashboard is server-rendered; the interactive parts fetch from
 * `/api/v1` with the session cookie (Sanctum's stateful middleware
 * authenticates same-origin browser calls) and re-render in place:
 *
 * - the overview's market filter re-fetches the per-assistant metric
 *   cards for the selected market;
 * - the sources/gaps assistant switchers re-fetch their boards.
 *
 * Every control degrades to a full page load: the switcher links are
 * real links, so a failed fetch just navigates instead.
 */

const ACTIVE_CLASSES = ['border-indigo-600', 'bg-indigo-600', 'text-white'];
const INACTIVE_CLASSES = ['border-gray-300', 'bg-white', 'text-gray-700', 'hover:border-indigo-400'];
const I18N = window.GeoVisI18n || {};

function t(key, fallback, replacements = {}) {
    let text = I18N[key] || fallback;
    Object.entries(replacements).forEach(([name, value]) => {
        text = text.replaceAll(`:${name}`, String(value));
    });
    return text;
}

function label(value) {
    return I18N.labels?.[value] || value;
}

function setActiveButton(button, active) {
    const add = active ? ACTIVE_CLASSES : INACTIVE_CLASSES;
    const remove = active ? INACTIVE_CLASSES : ACTIVE_CLASSES;
    button.classList.remove(...remove);
    button.classList.add(...add);
}

function escapeHtml(value) {
    return String(value ?? '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#39;');
}

function formatPercent(rate) {
    return `${(Number(rate) * 100).toFixed(1)}%`;
}

function formatNumber(value) {
    return Number(value).toFixed(1);
}

async function apiGet(url) {
    // axios (from app.js) sends the XSRF token automatically; fetch is
    // the fallback if axios is unavailable for any reason.
    if (window.axios) {
        const response = await window.axios.get(url);
        return response.data;
    }
    const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    if (!response.ok) {
        throw new Error(`API request failed: ${response.status}`);
    }
    return response.json();
}

// -- Overview: market filter -----------------------------------------------

function updateMetricCard(card, payload) {
    const setValue = (key, text) => {
        card.querySelectorAll(`[data-metric="${key}"]`).forEach((el) => { el.textContent = text; });
    };
    const setN = (key, n) => {
        card.querySelectorAll(`[data-metric-n="${key}"]`).forEach((el) => { el.textContent = `n=${n}`; });
    };

    setValue('n_answers', String(payload.n_answers ?? 0));
    const unavailable = t('notAvailable', 'Not available');
    if (payload.visibility_score) {
        setValue('visibility_score', payload.visibility_score.score == null ? unavailable : formatNumber(payload.visibility_score.score));
        setN('visibility_score', payload.visibility_score.n);
        setValue('visibility_excluded', String(payload.visibility_score.excluded));
        for (const [component, value] of Object.entries(payload.visibility_score.components)) {
            setValue(`score_${component}`, value == null ? unavailable : formatPercent(value));
        }
    }
    if (payload.recommendation_rank) {
        setValue('recommendation_rank', payload.recommendation_rank.mean == null ? unavailable : formatNumber(payload.recommendation_rank.mean));
        setN('recommendation_rank', payload.recommendation_rank.ranked_mentions);
        setValue('first_place_rate', payload.recommendation_rank.first_place_rate == null ? unavailable : formatPercent(payload.recommendation_rank.first_place_rate));
        setN('first_place_rate', payload.recommendation_rank.n);
    }
    for (const key of ['mention_rate', 'citation_share', 'share_of_model', 'citation_rate', 'citation_persistence']) {
        if (payload[key]) {
            setValue(key, formatPercent(payload[key].rate));
            setN(key, payload[key].n);
        }
    }
    if (payload.first_mention_position) {
        setValue('first_mention_position', formatNumber(payload.first_mention_position.mean));
        setN('first_mention_position', payload.first_mention_position.n);
    }
    if (payload.query_fanout) {
        setValue('query_fanout_mean_keywords', formatNumber(payload.query_fanout.mean_keywords));
        setN('query_fanout', payload.query_fanout.n);
    }
}

function updateMetricLinks(card, market) {
    card.querySelectorAll('[data-metric-link]').forEach((link) => {
        const url = new URL(link.href, window.location.origin);
        if (market === 'all') {
            url.searchParams.delete('market');
        } else {
            url.searchParams.set('market', market);
        }
        link.href = url.toString();
    });
}

function initMarketFilter() {
    const group = document.querySelector('[data-market-filter-group]');
    if (!group) {
        return;
    }
    const brandId = group.dataset.brandId;
    const cards = document.querySelectorAll('[data-metric-card]');
    const label = group.querySelector('[data-market-label]');
    const buttons = group.querySelectorAll('[data-market-filter]');

    buttons.forEach((button) => {
        button.addEventListener('click', async () => {
            const market = button.dataset.marketFilter;
            buttons.forEach((b) => setActiveButton(b, b === button));
            if (label) {
                label.textContent = market === 'all' ? t('allMarkets', 'all markets') : market;
            }
            document.querySelectorAll('[data-matrix-row]').forEach((row) => {
                row.classList.toggle('bg-indigo-50/40', row.dataset.matrixRow === market);
            });

            await Promise.all([...cards].map(async (card) => {
                const assistant = card.dataset.metricCard;
                const channel = card.dataset.channel;
                // Cards carry their channel (data-channel); a card without
                // one fetches pooled metrics, as before.
                const channelParam = channel ? `&channel=${encodeURIComponent(channel)}` : '';
                try {
                    const payload = await apiGet(`/api/v1/brands/${brandId}/metrics?assistant=${assistant}&market=${market}${channelParam}`);
                    updateMetricCard(card, payload);
                    updateMetricLinks(card, market);
                } catch (error) {
                    // A failed refresh leaves the server-rendered values
                    // in place — stale but correct for "all markets".
                    console.error(`Failed to load ${assistant} metrics for market ${market}:`, error);
                }
            }));
        });
    });
}

// -- Sources / gaps: assistant switcher -------------------------------------

function renderBoardRows(domains) {
    if (!domains || domains.length === 0) {
        return `<tr><td colspan="6" class="px-5 py-8 text-sm text-gray-500 text-center">${escapeHtml(t('noCitationsAssistant', 'No citations yet for this assistant.'))}</td></tr>`;
    }
    return domains.map((row) => `
        <tr>
            <td class="px-5 py-3 font-medium text-gray-900">${escapeHtml(row.domain)}</td>
            <td class="px-5 py-3 text-gray-500">${escapeHtml(label(row.type))} <span class="text-gray-400">(${escapeHtml(label(row.source_class))})</span></td>
            <td class="px-5 py-3 text-right text-gray-900">${row.citations}</td>
            <td class="px-5 py-3 text-right text-gray-500">${row.answers}</td>
            <td class="px-5 py-3 text-right text-gray-900">${formatPercent(row.share)}</td>
            <td class="px-5 py-3 text-right text-gray-500">${row.brands_funnelled}</td>
        </tr>`).join('');
}

function renderBreakdown(breakdown) {
    const entries = Object.entries(breakdown || {});
    if (entries.length === 0) {
        return `<p class="px-5 py-4 text-sm text-gray-500">${escapeHtml(t('noCitations', 'No citations yet.'))}</p>`;
    }
    return entries.map(([name, row]) => `
        <div class="px-5 py-3 flex items-baseline justify-between text-sm border-b border-gray-50 last:border-0">
            <span class="text-gray-700">${escapeHtml(label(name))}</span>
            <span class="text-gray-900 font-medium">${row.count} <span class="text-gray-400 font-normal">(${formatPercent(row.share)})</span></span>
        </div>`).join('');
}

function renderSources(target, payload) {
    const body = target.querySelector('[data-board-body]');
    if (body) {
        body.innerHTML = renderBoardRows(payload.domain_board?.domains);
    }
    const byClass = target.querySelector('[data-breakdown="by_class"]');
    if (byClass) {
        byClass.innerHTML = renderBreakdown(payload.source_mix?.by_class);
    }
    const byPlatform = target.querySelector('[data-breakdown="by_platform"]');
    if (byPlatform) {
        byPlatform.innerHTML = renderBreakdown(payload.source_mix?.by_platform);
    }
    document.querySelectorAll('[data-sources-n]').forEach((el) => {
        el.textContent = t('citationsCount', ':count citations', { count: payload.domain_board?.n ?? 0 });
    });
}

function renderGaps(target, payload, answersUrlTemplate) {
    const count = target.querySelector('[data-gaps-count]');
    if (count) {
        count.textContent = String(payload.n_lost_answers ?? 0);
    }

    const lost = target.querySelector('[data-gaps-list="lost_answers"]');
    if (lost) {
        if (!payload.lost_answers || payload.lost_answers.length === 0) {
            lost.innerHTML = `<p class="px-5 py-4 text-sm text-gray-500">${escapeHtml(t('noLostAnswers', 'No lost answers for this assistant.'))}</p>`;
        } else {
            lost.innerHTML = `<ul class="divide-y divide-gray-50">${payload.lost_answers.map((item) => `
                <li class="px-5 py-3">
                    <a href="${escapeHtml(answersUrlTemplate.replace('__RUN__', item.answer_id))}" class="block">
                        <p class="text-sm font-medium text-gray-900">${escapeHtml(item.prompt_text)}</p>
                        <p class="text-sm text-gray-500 mt-1">${escapeHtml(item.snippet)}</p>
                        <p class="text-xs text-gray-400 mt-1">${escapeHtml(t('competitorsNamed', 'Competitors named: :competitors', { competitors: (item.competitors_mentioned || []).join(', ') }))}</p>
                    </a>
                </li>`).join('')}</ul>`;
        }
    }

    const topics = target.querySelector('[data-gaps-list="topic_gaps"]');
    if (topics) {
        if (!payload.topic_gaps || payload.topic_gaps.length === 0) {
            topics.innerHTML = `<p class="px-5 py-4 text-sm text-gray-500">${escapeHtml(t('noTopicGaps', 'No topic gaps for this assistant.'))}</p>`;
        } else {
            topics.innerHTML = `<table class="min-w-full divide-y divide-gray-100 text-sm">
                <thead class="bg-gray-50"><tr>
                    <th class="px-5 py-2 text-left font-medium text-gray-500">${escapeHtml(t('intent', 'Intent'))}</th>
                    <th class="px-5 py-2 text-right font-medium text-gray-500">${escapeHtml(t('brand', 'Brand'))}</th>
                    <th class="px-5 py-2 text-right font-medium text-gray-500">${escapeHtml(t('leader', 'Leader'))}</th>
                    <th class="px-5 py-2 text-right font-medium text-gray-500">${escapeHtml(t('gap', 'Gap'))}</th>
                </tr></thead>
                <tbody class="divide-y divide-gray-50">${payload.topic_gaps.map((gap) => `
                    <tr>
                        <td class="px-5 py-2 font-medium text-gray-900">${escapeHtml(label(gap.intent_class))}</td>
                        <td class="px-5 py-2 text-right text-gray-500">${formatPercent(gap.brand_mention_rate)}</td>
                        <td class="px-5 py-2 text-right text-gray-500">${escapeHtml(gap.leader)} (${formatPercent(gap.leader_mention_rate)})</td>
                        <td class="px-5 py-2 text-right font-medium text-gray-900">${escapeHtml(t('points', ':gap pts', { gap: formatPercent(gap.gap) }))}</td>
                    </tr>`).join('')}</tbody></table>`;
        }
    }

    const sources = target.querySelector('[data-gaps-list="source_gaps"]');
    if (sources) {
        if (!payload.source_gaps || payload.source_gaps.length === 0) {
            sources.innerHTML = `<p class="px-5 py-4 text-sm text-gray-500">${escapeHtml(t('noSourceGaps', 'No source gaps for this assistant.'))}</p>`;
        } else {
            sources.innerHTML = `<table class="min-w-full divide-y divide-gray-100 text-sm">
                <thead class="bg-gray-50"><tr>
                    <th class="px-5 py-2 text-left font-medium text-gray-500">${escapeHtml(t('domain', 'Domain'))}</th>
                    <th class="px-5 py-2 text-right font-medium text-gray-500">${escapeHtml(t('lost', 'Lost'))}</th>
                    <th class="px-5 py-2 text-right font-medium text-gray-500">${escapeHtml(t('brand', 'Brand'))}</th>
                </tr></thead>
                <tbody class="divide-y divide-gray-50">${payload.source_gaps.map((gap) => `
                    <tr>
                        <td class="px-5 py-2 font-medium text-gray-900">${escapeHtml(gap.domain)} <span class="text-xs text-gray-400 font-normal">(${escapeHtml(label(gap.source_class))} / ${escapeHtml(label(gap.source_platform))})</span></td>
                        <td class="px-5 py-2 text-right text-gray-500">${gap.citations_in_lost_answers}</td>
                        <td class="px-5 py-2 text-right text-gray-500">${gap.citations_in_brand_answers}</td>
                    </tr>`).join('')}</tbody></table>`;
        }
    }

    // The 4th gap (P6): recommended but never cited.
    const rncCount = target.querySelector('[data-gaps-count-rnc]');
    if (rncCount) {
        rncCount.textContent = String(payload.recommended_never_cited?.length ?? 0);
    }
    const rnc = target.querySelector('[data-gaps-list="recommended_never_cited"]');
    if (rnc) {
        if (!payload.recommended_never_cited || payload.recommended_never_cited.length === 0) {
            rnc.innerHTML = `<p class="px-5 py-4 text-sm text-gray-500">${escapeHtml(t('noRecommendedNeverCited', 'No tracked competitor is recommended-but-never-cited for this assistant.'))}</p>`;
        } else {
            rnc.innerHTML = `<table class="min-w-full divide-y divide-gray-100 text-sm">
                <thead class="bg-gray-50"><tr>
                    <th class="px-5 py-2 text-left font-medium text-gray-500">${escapeHtml(t('competitor', 'Competitor'))}</th>
                    <th class="px-5 py-2 text-left font-medium text-gray-500">${escapeHtml(t('domains', 'Domains'))}</th>
                    <th class="px-5 py-2 text-right font-medium text-gray-500">${escapeHtml(t('mentions', 'Mentions'))}</th>
                    <th class="px-5 py-2 text-right font-medium text-gray-500">${escapeHtml(t('answers', 'Answers'))}</th>
                    <th class="px-5 py-2 text-right font-medium text-gray-500">${escapeHtml(t('citations', 'Citations'))}</th>
                </tr></thead>
                <tbody class="divide-y divide-gray-50">${payload.recommended_never_cited.map((gap) => `
                    <tr>
                        <td class="px-5 py-2 font-medium text-gray-900">${escapeHtml(gap.competitor)}</td>
                        <td class="px-5 py-2 text-gray-500">${escapeHtml((gap.domains || []).join(', '))}</td>
                        <td class="px-5 py-2 text-right text-gray-500">${gap.mentions}</td>
                        <td class="px-5 py-2 text-right text-gray-500">${gap.answers_mentioned}</td>
                        <td class="px-5 py-2 text-right font-medium text-gray-900">${gap.citations}</td>
                    </tr>`).join('')}</tbody></table>`;
        }
    }
}

function initAssistantSwitchers() {
    document.querySelectorAll('[data-assistant-switcher]').forEach((switcher) => {
        const endpoint = switcher.dataset.endpoint;
        const target = document.getElementById(switcher.dataset.target);
        const kind = switcher.dataset.kind;
        const answersUrlTemplate = switcher.dataset.answersUrl || '';
        const status = switcher.querySelector('[data-switcher-status]');
        const options = switcher.querySelectorAll('[data-assistant-option]');
        if (!endpoint || !target) {
            return;
        }

        options.forEach((option) => {
            option.addEventListener('click', async (event) => {
                event.preventDefault();
                const assistant = option.dataset.assistantOption;
                if (status) {
                    status.classList.remove('hidden');
                }
                try {
                    const payload = await apiGet(`${endpoint}?assistant=${assistant}`);
                    if (kind === 'sources') {
                        renderSources(target, payload);
                    } else if (kind === 'gaps') {
                        renderGaps(target, payload, answersUrlTemplate);
                    }
                    options.forEach((o) => setActiveButton(o, o === option));
                } catch (error) {
                    // Fall back to the full page load — the link's href
                    // is the server-rendered page for this assistant.
                    console.error(`Failed to load ${kind} for ${assistant}:`, error);
                    window.location = option.href;
                    return;
                } finally {
                    if (status) {
                        status.classList.add('hidden');
                    }
                }
            });
        });
    });
}

// -- Accounts: Doubao session status ---------------------------------------
//
// Each Doubao row carries [data-session-cell="<account>"] (starts
// Unknown) and a Connect form [data-connect-form="<account>"]. The
// state is fetched asynchronously — never block page load on a Chrome
// attach — and after Connect is clicked the status is polled until
// Connected or ~5 minutes. The Connect form degrades to a full page
// load when JS is unavailable; with JS it posts in place so the poll
// can run without a reload.

const SESSION_POLL_MS = 10000;
const SESSION_POLL_LIMIT_MS = 5 * 60 * 1000;

function sessionPill(state) {
    if (state === 'connected') {
        return [t('connected', 'Connected'), 'bg-emerald-100 text-emerald-800'];
    }
    if (state === 'not_connected') {
        return [t('notConnected', 'Not connected'), 'bg-amber-100 text-amber-800'];
    }
    return [t('unknown', 'Unknown'), 'bg-gray-100 text-gray-600'];
}

function renderSessionCell(cell, state, reason) {
    const [label, classes] = sessionPill(state);
    cell.innerHTML = '';
    const pill = document.createElement('span');
    pill.className = `inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium ${classes}`;
    pill.textContent = label;
    cell.appendChild(pill);
    if (reason) {
        const note = document.createElement('div');
        note.className = 'text-xs text-gray-500 mt-1';
        note.textContent = reason;
        cell.appendChild(note);
    }
}

async function refreshSessionCell(cell) {
    const account = cell.dataset.sessionCell;
    let data;
    try {
        data = await apiGet(`/dashboard/accounts/${encodeURIComponent(account)}/session`);
    } catch (error) {
        renderSessionCell(cell, 'unknown', null);
        return 'unknown';
    }
    if (!data.known) {
        renderSessionCell(cell, 'unknown', null);
        return 'unknown';
    }
    const state = data.connected ? 'connected' : 'not_connected';
    renderSessionCell(cell, state, data.connected ? null : data.reason);
    return state;
}

function hideConnectForm(account) {
    document.querySelectorAll(`[data-connect-form="${account}"]`).forEach((form) => {
        form.classList.add('hidden');
    });
}

function pollSessionCell(cell, form, button, originalLabel, startedAt) {
    setTimeout(async () => {
        const state = await refreshSessionCell(cell);
        if (state === 'connected') {
            hideConnectForm(cell.dataset.sessionCell);
            return;
        }
        if (Date.now() - startedAt < SESSION_POLL_LIMIT_MS) {
            pollSessionCell(cell, form, button, originalLabel, startedAt);
            return;
        }
        if (button) {
            button.disabled = false;
            button.textContent = originalLabel;
        }
    }, SESSION_POLL_MS);
}

function initDoubaoSession() {
    const cells = document.querySelectorAll('[data-session-cell]');
    if (cells.length === 0) {
        return;
    }
    cells.forEach((cell) => {
        refreshSessionCell(cell);
    });
    document.querySelectorAll('[data-connect-form]').forEach((form) => {
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const account = form.dataset.connectForm;
            const button = form.querySelector('button[type="submit"]');
            const originalLabel = button ? button.textContent : '';
            if (button) {
                button.disabled = true;
                button.textContent = t('openingBrowser', 'Opening browser…');
            }
            const token = form.querySelector('input[name="_token"]')?.value;
            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        ...(token ? { 'X-CSRF-TOKEN': token } : {}),
                    },
                });
                if (!response.ok) {
                    // Fall back to the plain form post (redirect + flash).
                    form.submit();
                    return;
                }
            } catch (error) {
                form.submit();
                return;
            }
            const cell = document.querySelector(`[data-session-cell="${account}"]`);
            if (cell) {
                pollSessionCell(cell, form, button, originalLabel, Date.now());
            }
        });
    });
}

initMarketFilter();
initAssistantSwitchers();
initDoubaoSession();
