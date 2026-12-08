@php
    // Per-assistant accent colors (visual only — the data is never blended).
    // Full literal class names: Tailwind only generates classes it sees
    // in full in the source, so no dynamic `border-{{ $color }}-500`.
    $assistantColors = [
        'gpt' => 'border-emerald-500',
        'doubao' => 'border-sky-500',
        'deepseek' => 'border-violet-500',
    ];
    $totalAnswers = array_sum(array_map(fn ($m) => $m['n_answers'], $metrics));
@endphp

<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                    {{ $brand->name }}
                </h2>
                <p class="text-sm text-gray-500 mt-1">
                    @if ($brand->website_url)
                        <a href="{{ $brand->website_url }}" target="_blank" rel="noopener" class="hover:text-indigo-600">{{ $brand->website_url }}</a>
                        <span class="mx-1">&middot;</span>
                    @endif
                    {{ __('Bank :version', ['version' => $brand->active_bank_version ?? __('not activated')]) }}
                    <span class="mx-1">&middot;</span>
                    {{ __(':count prompts', ['count' => $brand->prompts()->count()]) }}
                    <span class="mx-1">&middot;</span>
                    {{ __(':count topics', ['count' => $brand->topics()->count()]) }}
                </p>
            </div>
            <a href="#run-now" class="text-sm text-indigo-600 hover:text-indigo-800">{{ __('Run now') }} &darr;</a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('status'))
                <div class="bg-green-50 border border-green-200 text-green-800 text-sm rounded-lg px-4 py-3">{{ session('status') }}</div>
            @endif
            @if (session('probe_status'))
                <div class="bg-green-50 border border-green-200 text-green-800 text-sm rounded-lg px-4 py-3">{{ session('probe_status') }}</div>
            @endif
            @if (session('probe_error'))
                <div class="bg-red-50 border border-red-200 text-red-800 text-sm rounded-lg px-4 py-3">{{ session('probe_error') }}</div>
            @endif
            @if ($errors->any())
                <div class="bg-red-50 border border-red-200 text-red-800 text-sm rounded-lg px-4 py-3">{{ $errors->first() }}</div>
            @endif
            @if (session('setup_error'))
                <div class="bg-red-50 border border-red-200 text-red-800 text-sm rounded-lg px-4 py-3">{{ session('setup_error') }}</div>
            @endif
            @if ($setupState)
                <div class="bg-amber-50 border border-amber-200 rounded-lg px-4 py-3 flex flex-wrap items-center justify-between gap-3">
                    <p class="text-sm text-amber-800">{{ __('Setup is incomplete for :brand — :step. Finish setup to activate the prompt bank.', ['brand' => $brand->name, 'step' => $setupState['step_label']]) }}</p>
                    @include('onboarding.partials.setup-actions', ['brand' => $brand, 'state' => $setupState])
                </div>
            @endif
            @if ($latestWebFailure)
                <div class="bg-red-50 border border-red-200 text-red-800 text-sm rounded-lg px-4 py-3">
                    @if ($latestWebFailure->completed_at){{ __('Latest Doubao web collection failed (:account, :when): :error', ['account' => $latestWebFailure->account_cohort ?? __('unknown account'), 'when' => $latestWebFailure->completed_at->diffForHumans(), 'error' => $latestWebFailure->error_message ?? __('no reason recorded.')]) }}@else{{ __('Latest Doubao web collection failed (:account): :error', ['account' => $latestWebFailure->account_cohort ?? __('unknown account'), 'error' => $latestWebFailure->error_message ?? __('no reason recorded.')]) }}@endif <a href="{{ route('dashboard.accounts') }}" class="underline">{{ __('See Accounts') }}</a>.
                </div>
            @endif

            @if ($totalAnswers === 0)
                <div class="bg-amber-50 border border-amber-200 text-amber-800 text-sm rounded-lg px-4 py-3">
                    {{ __('No probe data yet for :brand. Use the probe form below to run the bank against an assistant — answers appear here as the queue processes them.', ['brand' => $brand->name]) }}
                </div>
            @endif

            {{-- Market filter: re-fetches the metric cards from /api/v1 via dashboard.js. --}}
            <div class="flex flex-wrap items-center gap-2" data-market-filter-group data-brand-id="{{ $brand->id }}">
                <span class="text-sm font-medium text-gray-700">{{ __('Market:') }}</span>
                <button type="button" data-market-filter="all" class="market-filter-btn px-3 py-1 text-sm rounded-full border border-indigo-600 bg-indigo-600 text-white">{{ __('All markets') }}</button>
                @foreach ($markets as $market)
                    <button type="button" data-market-filter="{{ $market }}" class="market-filter-btn px-3 py-1 text-sm rounded-full border border-gray-300 bg-white text-gray-700 hover:border-indigo-400">{{ $market }}</button>
                @endforeach
                <span class="text-sm text-gray-500 ml-2">{!! __('Showing :market — prompts with no country fall under “All markets”.', ['market' => '<span data-market-label>'.e(__('all markets')).'</span>']) !!}</span>
            </div>

            <details class="bg-white shadow-sm rounded-lg px-5 py-4 text-sm text-gray-500">
                <summary class="font-medium text-gray-900 cursor-pointer">{{ __('How visibility and rank are measured') }}</summary>
                <p class="mt-2">{{ __('GEOVis visibility v1 = 50% mention rate + 25% prominence + 25% own-domain citation rate, scaled to 100. Prominence is 1 minus the first-mention character offset divided by answer length; unmentioned answers contribute zero.') }}</p>
                <p class="mt-2">{{ __('The score uses answers with complete citation capture and configured brand domains. Demo answers are excluded. Missing evidence is not scored as zero. Existing citation statistics may include incomplete captures.') }}</p>
                <p class="mt-2">{{ __('Rank uses explicit rank markers, rank columns, or numbered lists with ranking context. Unordered mentions stay unranked. First-place rate uses answers with an explicit ranking, including those without your brand. Sentiment is under development and excluded from visibility.') }}</p>
            </details>

            {{-- Per-(assistant, channel) metrics. --}}
            <div class="grid gap-6 md:grid-cols-3">
                @foreach ($pairs as $pair)
                    @php
                        $assistant = $pair['assistant'];
                        $channel = $pair['channel'];
                        $m = $metrics["{$assistant}:{$channel}"];
                        $color = $assistantColors[$assistant] ?? 'border-gray-500';
                        $label = config("geovis.assistants.{$assistant}.label", ucfirst($assistant));
                    @endphp
                    <section class="bg-white shadow-sm rounded-lg border-t-4 {{ $color }} overflow-hidden" data-metric-card="{{ $assistant }}" data-channel="{{ $channel }}">
                        <div class="px-5 pt-4 pb-3 border-b border-gray-100 flex items-baseline justify-between">
                            <h3 class="font-semibold text-gray-900">{{ __($label) }} <x-channel-badge :channel="$channel" class="ml-1" /></h3>
                            <span class="text-sm text-gray-500">{!! __(':answers answers · n=:prompts prompts', ['answers' => '<span data-metric="n_answers" data-format="int">'.e($m['n_answers']).'</span>', 'prompts' => $m['n_prompts']]) !!}</span>
                        </div>
                        <dl class="px-5 py-3 divide-y divide-gray-50 text-sm">
                            <div class="flex items-baseline justify-between py-2">
                                <dt class="text-gray-500">{{ __('GEOVis visibility (0-100)') }}</dt>
                                <dd class="font-medium text-gray-900">
                                    <span data-metric="visibility_score">{{ $m['visibility_score']['score'] === null ? __('Not available') : number_format($m['visibility_score']['score'], 1) }}</span>
                                    <span class="text-xs text-gray-400 font-normal" data-metric-n="visibility_score">n={{ $m['visibility_score']['n'] }}</span>
                                </dd>
                            </div>
                            <div class="py-2 text-xs text-gray-500">
                                {{ __('Excluded from score') }}: <span data-metric="visibility_excluded">{{ $m['visibility_score']['excluded'] }}</span>.
                                {{ __('Score requires configured brand domains and complete citation captures.') }}
                            </div>
                            <div class="py-2 text-xs text-gray-500">
                                <dt>{{ __('Score components (eligible answers)') }}</dt>
                                <dd class="mt-1">
                                    @foreach (['mention_rate' => 'Mention rate', 'prominence' => 'Prominence', 'citation_rate' => 'Citation rate'] as $component => $title)
                                        {{ __($title) }}: <span data-metric="score_{{ $component }}">{{ $m['visibility_score']['components'][$component] === null ? __('Not available') : number_format($m['visibility_score']['components'][$component] * 100, 1).'%' }}</span>{{ $loop->last ? '' : ' · ' }}
                                    @endforeach
                                </dd>
                            </div>
                            @foreach ([
                                ['mention_rate', 'Mention rate', 'percent'],
                                ['citation_share', 'Citation share', 'percent'],
                                ['share_of_model', 'Share of Model', 'percent'],
                                ['citation_rate', 'Citation rate', 'percent'],
                            ] as [$key, $title, $format])
                                <div class="flex items-baseline justify-between py-2">
                                    <dt class="text-gray-500">{{ __($title) }}</dt>
                                    <dd>
                                        <a href="{{ route('dashboard.answers', ['brand' => $brand->id, 'assistant' => $assistant, 'channel' => $channel]) }}" data-metric-link class="font-medium text-gray-900 hover:text-indigo-600">
                                            <span data-metric="{{ $key }}" data-format="{{ $format }}">{{ number_format($m[$key]['rate'] * 100, 1) }}%</span>
                                            <span class="text-xs text-gray-400 font-normal" data-metric-n="{{ $key }}">n={{ $m[$key]['n'] }}</span>
                                        </a>
                                    </dd>
                                </div>
                            @endforeach
                            <div class="flex items-baseline justify-between py-2">
                                <dt class="text-gray-500">{{ __('Mean explicit rank') }}</dt>
                                <dd class="text-gray-900">
                                    <span data-metric="recommendation_rank">{{ $m['recommendation_rank']['mean'] === null ? __('Not available') : number_format($m['recommendation_rank']['mean'], 1) }}</span>
                                    <span class="text-xs text-gray-400" data-metric-n="recommendation_rank">n={{ $m['recommendation_rank']['ranked_mentions'] }}</span>
                                </dd>
                            </div>
                            <div class="flex items-baseline justify-between py-2">
                                <dt class="text-gray-500">{{ __('First-place rate (ranked answers)') }}</dt>
                                <dd class="text-gray-900">
                                    <span data-metric="first_place_rate">{{ $m['recommendation_rank']['first_place_rate'] === null ? __('Not available') : number_format($m['recommendation_rank']['first_place_rate'] * 100, 1).'%' }}</span>
                                    <span class="text-xs text-gray-400" data-metric-n="first_place_rate">n={{ $m['recommendation_rank']['n'] }}</span>
                                </dd>
                            </div>
                            <div class="flex items-baseline justify-between py-2">
                                <dt class="text-gray-500">{{ __('Sentiment') }}</dt>
                                <dd class="text-gray-500">{{ __('Under development') }}</dd>
                            </div>
                            <div class="flex items-baseline justify-between py-2">
                                <dt class="text-gray-500">{{ __('First-mention position') }}</dt>
                                <dd>
                                    <a href="{{ route('dashboard.answers', ['brand' => $brand->id, 'assistant' => $assistant, 'channel' => $channel]) }}" data-metric-link class="font-medium text-gray-900 hover:text-indigo-600">
                                        <span data-metric="first_mention_position" data-format="number">{{ number_format($m['first_mention_position']['mean'], 1) }}</span>
                                        <span class="text-xs text-gray-400 font-normal" data-metric-n="first_mention_position">n={{ $m['first_mention_position']['n'] }}</span>
                                    </a>
                                </dd>
                            </div>
                            @if ($persistenceEnabled && isset($m['citation_persistence']))
                                <div class="flex items-baseline justify-between py-2">
                                    <dt class="text-gray-500">{{ __('Citation persistence') }}</dt>
                                    <dd>
                                        <a href="{{ route('dashboard.answers', ['brand' => $brand->id, 'assistant' => $assistant, 'channel' => $channel]) }}" data-metric-link class="font-medium text-gray-900 hover:text-indigo-600">
                                            <span data-metric="citation_persistence" data-format="percent">{{ number_format($m['citation_persistence']['rate'] * 100, 1) }}%</span>
                                            <span class="text-xs text-gray-400 font-normal" data-metric-n="citation_persistence">n={{ $m['citation_persistence']['n'] }}</span>
                                        </a>
                                    </dd>
                                </div>
                            @endif
                            @if ($fanoutEnabled && isset($m['query_fanout']) && $m['query_fanout']['n'] > 0)
                                <div class="flex items-baseline justify-between py-2">
                                    <dt class="text-gray-500">{{ __('Query fanout') }}</dt>
                                    <dd class="text-gray-900">
                                        {!! __(':count keywords', ['count' => '<span data-metric="query_fanout_mean_keywords" data-format="number">'.e(number_format($m['query_fanout']['mean_keywords'], 1)).'</span>']) !!}
                                        <span class="text-xs text-gray-400" data-metric-n="query_fanout">n={{ $m['query_fanout']['n'] }}</span>
                                    </dd>
                                </div>
                            @endif
                        </dl>
                        <div class="px-5 py-3 bg-gray-50 border-t border-gray-100 flex items-center justify-between text-sm">
                            <a href="{{ route('dashboard.answers', ['brand' => $brand->id, 'assistant' => $assistant, 'channel' => $channel]) }}" class="text-indigo-600 hover:text-indigo-800">{{ __('AI Answers') }} &rarr;</a>
                            <span class="text-gray-500">{{ __('Export:') }}
                                <a href="{{ route('api.v1.brands.export', ['brand' => $brand->id, 'assistant' => $assistant, 'format' => 'csv']) }}" class="text-indigo-600 hover:text-indigo-800">CSV</a>
                                &middot;
                                <a href="{{ route('api.v1.brands.export', ['brand' => $brand->id, 'assistant' => $assistant, 'format' => 'json']) }}" class="text-indigo-600 hover:text-indigo-800">JSON</a>
                            </span>
                        </div>
                    </section>
                @endforeach
            </div>

            {{-- Per-(assistant, channel) × per-market matrix. --}}
            <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                    <h3 class="font-semibold text-gray-900">{{ __('Per-assistant × per-market') }}</h3>
                    <p class="text-sm text-gray-500 mt-1">{{ __('Mention rate and citation share per market. Click a cell to see the answers behind it.') }}</p>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Market') }}</th>
                                @foreach ($pairs as $pair)
                                    <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __(config("geovis.assistants.{$pair['assistant']}.label", ucfirst($pair['assistant']))) }} <x-channel-badge :channel="$pair['channel']" class="ml-1" /></th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach ($matrix as $marketKey => $row)
                                <tr data-matrix-row="{{ $marketKey }}" class="{{ $marketKey === 'all' ? 'bg-indigo-50/40' : '' }}">
                                    <td class="px-5 py-3 font-medium text-gray-900">{{ $marketKey === 'all' ? __('All markets') : $marketKey }}</td>
                                    @foreach ($pairs as $pair)
                                        @php $cell = $row["{$pair['assistant']}:{$pair['channel']}"]; @endphp
                                        <td class="px-5 py-3">
                                            <a href="{{ route('dashboard.answers', array_filter(['brand' => $brand->id, 'assistant' => $pair['assistant'], 'channel' => $pair['channel'], 'market' => $marketKey === 'all' ? null : $marketKey])) }}" class="block hover:text-indigo-600">
                                                <span class="text-gray-500">{!! __(':mention mentions · :citation% citations', ['mention' => '<span class="font-medium text-gray-900">'.e(number_format($cell['mention_rate']['rate'] * 100, 1)).'%</span>', 'citation' => number_format($cell['citation_share']['rate'] * 100, 1)]) !!}</span>
                                                <span class="block text-xs text-gray-400">{{ __('n=:count answers', ['count' => $cell['n_answers']]) }}</span>
                                            </a>
                                        </td>
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            <div class="grid gap-6 lg:grid-cols-3">
                {{-- Gap summary. --}}
                <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                    <div class="px-5 pt-4 pb-3 border-b border-gray-100 flex items-baseline justify-between">
                        <h3 class="font-semibold text-gray-900">{{ __('Lost answers') }}</h3>
                        <a href="{{ route('dashboard.gaps', ['brand' => $brand->id]) }}" class="text-sm text-indigo-600 hover:text-indigo-800">{{ __('All gaps') }} &rarr;</a>
                    </div>
                    @if (! $gapsEnabled)
                        <p class="px-5 py-4 text-sm text-gray-500">{{ __('Gap analysis is disabled (GEOVIS_GAPS_ENABLED=false).') }}</p>
                    @else
                        <ul class="divide-y divide-gray-50 text-sm">
                            @foreach ($assistants as $assistant)
                                <li class="px-5 py-3 flex items-baseline justify-between">
                                    <span class="text-gray-500">{{ __(config("geovis.assistants.{$assistant}.label", ucfirst($assistant))) }}</span>
                                    <a href="{{ route('dashboard.gaps', ['brand' => $brand->id, 'assistant' => $assistant]) }}" class="font-medium text-gray-900 hover:text-indigo-600">{{ __(':count lost', ['count' => $lostAnswers[$assistant] ?? 0]) }}</a>
                                </li>
                            @endforeach
                        </ul>
                        <p class="px-5 pb-4 text-xs text-gray-400">{{ __('Answers naming a competitor but not :brand.', ['brand' => $brand->name]) }}</p>
                    @endif
                </section>

                {{-- Competitor rail. --}}
                <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                    <div class="px-5 pt-4 pb-3 border-b border-gray-100 flex items-baseline justify-between">
                        <h3 class="font-semibold text-gray-900">{{ __('Competitors') }}</h3>
                        <a href="{{ route('dashboard.competitors', ['brand' => $brand->id]) }}" class="text-sm text-indigo-600 hover:text-indigo-800">{{ __('Rail') }} &rarr;</a>
                    </div>
                    <div class="px-5 py-3">
                        <p class="text-xs font-medium uppercase tracking-wide text-gray-400">{{ __('Tracked (:count)', ['count' => $trackedCompetitors->count()]) }}</p>
                        @if ($trackedCompetitors->isEmpty())
                            <p class="text-sm text-gray-500 mt-2">{{ __('No tracked competitors yet.') }}</p>
                        @else
                            <ul class="mt-2 text-sm text-gray-900">
                                @foreach ($trackedCompetitors as $competitor)
                                    <li class="py-1">{{ $competitor->name }}</li>
                                @endforeach
                            </ul>
                        @endif
                        <p class="text-xs font-medium uppercase tracking-wide text-gray-400 mt-4">{{ __('Suggested (:count)', ['count' => $suggestedCompetitors->count()]) }}</p>
                        @if ($suggestedCompetitors->isEmpty())
                            <p class="text-sm text-gray-500 mt-2">{{ __('No suggestions yet. Suggested competitors appear here once detection has run over your monitored answers.') }}</p>
                        @else
                            <ul class="mt-2 text-sm text-gray-900">
                                @foreach ($suggestedCompetitors as $competitor)
                                    <li class="py-1 flex items-center justify-between gap-2">
                                        <span>{{ $competitor->name }} <span class="text-xs text-gray-400">{{ __(':count mentions / 30d', ['count' => $competitor->mentions_30d]) }}</span></span>
                                        <form method="POST" action="{{ route('dashboard.competitors.accept', ['brand' => $brand->id, 'competitor' => $competitor->id]) }}" class="shrink-0">
                                            @csrf
                                            <button type="submit" class="text-xs text-white bg-indigo-600 hover:bg-indigo-700 rounded px-2 py-1">{{ __('Accept') }}</button>
                                        </form>
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                </section>

                {{-- Probe form. --}}
                <section id="run-now" class="bg-white shadow-sm rounded-lg overflow-hidden">
                    <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                        <h3 class="font-semibold text-gray-900">{{ __('Run now') }}</h3>
                        <p class="text-sm text-gray-500 mt-1">{{ __('Collect answers for :brand.', ['brand' => $brand->name]) }}</p>
                        <p class="text-sm text-gray-500 mt-1">{{ __('Start a manual collection immediately. This does not change the automatic schedule.') }}</p>
                    </div>
                    <form method="POST" action="{{ route('dashboard.probe', ['brand' => $brand->id]) }}" class="px-5 py-4 space-y-3" x-data="{ assistant: 'gpt' }">
                        @csrf
                        <div>
                            <x-input-label for="probe-assistant" :value="__('Assistant')" />
                            <select id="probe-assistant" name="assistant" x-model="assistant" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm">
                                @foreach ($assistants as $assistant)
                                    <option value="{{ $assistant }}">{{ $assistant === 'doubao' ? __('Doubao · Ark API') : __(config("geovis.assistants.{$assistant}.label", ucfirst($assistant))) }}</option>
                                @endforeach
                                <option value="doubao_web">{{ __('Doubao web') }}</option>
                            </select>
                        </div>
                        <div class="grid grid-cols-2 gap-3" x-show="assistant === 'doubao_web'" x-cloak>
                            <div>
                                <x-input-label for="probe-account" :value="__('Account')" />
                                <select id="probe-account" name="account_id" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm">
                                    @foreach ($webAccounts as $account)
                                        <option value="{{ $account }}">{{ $account }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <x-input-label for="probe-limit" :value="__('Prompt limit')" />
                                <x-text-input id="probe-limit" name="limit" type="number" min="1" max="50" value="3" class="mt-1 block w-full" />
                            </div>
                        </div>
                        <div class="grid grid-cols-2 gap-3" x-show="assistant !== 'doubao_web'">
                            <div class="col-span-2">
                                <x-input-label for="probe-bank" :value="__('Prompt bank')" />
                                <select id="probe-bank" name="bank_version" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                                    @foreach ($promptBanks as $bank)
                                        <option value="{{ $bank->bank_version }}" @selected($bank->bank_version === $brand->active_bank_version)>{{ $bank->bank_version }} · {{ __(':count prompts', ['count' => $bank->prompt_count]) }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <x-input-label for="probe-tier" :value="__('Prompt scope')" />
                                <select id="probe-tier" name="tier" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm">
                                    <option value="core">{{ __('Core prompts only') }}</option>
                                    <option value="full">{{ __('All prompts in this bank') }}</option>
                                </select>
                            </div>
                            <div>
                                <x-input-label for="probe-repeats" :value="__('Answers per prompt')" />
                                <x-text-input id="probe-repeats" name="repeats" type="number" min="1" max="10" value="3" class="mt-1 block w-full" />
                            </div>
                        </div>
                        <p class="text-xs text-gray-500" x-show="assistant !== 'doubao_web'">{{ __('Each repeat collects a separate answer in this batch. It does not set a schedule.') }}</p>
                        <x-primary-button>{{ __('Run now') }}</x-primary-button>
                        <p class="text-sm text-gray-500">
                            <a href="{{ route('dashboard.answers', ['brand' => $brand->id]) }}" class="text-indigo-600 hover:text-indigo-800">{{ __('View answers and citations') }} &rarr;</a>
                            <span x-show="assistant === 'doubao_web'" x-cloak>
                                &middot; <a href="{{ route('dashboard.accounts') }}" class="text-indigo-600 hover:text-indigo-800">{{ __('See Accounts') }}</a>
                            </span>
                        </p>
                    </form>
                </section>
            </div>

            @include('dashboard.schedules')

            {{-- Recent answers. --}}
            <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                <div class="px-5 pt-4 pb-3 border-b border-gray-100 flex items-baseline justify-between">
                    <h3 class="font-semibold text-gray-900">{{ __('Recent answers') }}</h3>
                    <a href="{{ route('dashboard.answers', ['brand' => $brand->id]) }}" class="text-sm text-indigo-600 hover:text-indigo-800">{{ __('All answers') }} &rarr;</a>
                </div>
                @if ($recentRuns->isEmpty())
                    <p class="px-5 py-4 text-sm text-gray-500">{{ __('No answers yet.') }}</p>
                @else
                    <ul class="divide-y divide-gray-50">
                        @foreach ($recentRuns as $run)
                            <li class="px-5 py-3">
                                <a href="{{ route('dashboard.answers.show', ['brand' => $brand->id, 'run' => $run->uuid]) }}" class="block hover:bg-gray-50 -mx-2 px-2 py-1 rounded">
                                    <p class="text-sm font-medium text-gray-900">{{ $run->prompt?->canonical_text }}</p>
                                    <p class="text-sm text-gray-500 mt-1 line-clamp-2">{{ \Illuminate\Support\Str::limit($run->answer_text ?? '', 200) }}</p>
                                    <p class="text-xs text-gray-400 mt-1">{{ __(config("geovis.assistants.{$run->assistant}.label", $run->assistant)) }} <x-channel-badge :channel="$run->channel" class="ml-1" /> &middot; {{ $run->created_at?->toDateTimeString() }}</p>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        </div>
    </div>

    @push('scripts')
        @vite(['resources/js/dashboard.js'])
    @endpush
</x-app-layout>
