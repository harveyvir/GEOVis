<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                    {{ __('Reports — :brand', ['brand' => $brand->name]) }}
                </h2>
                <p class="text-sm text-gray-500 mt-1">{{ __('Scheduled insight reports: weekly on Mondays, monthly on the 1st. Per-assistant, never blended.') }}</p>
            </div>
            <a href="{{ route('dashboard', ['brand' => $brand->id]) }}" class="text-sm text-indigo-600 hover:text-indigo-800">&larr; {{ __('Overview') }}</a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if ($report === null)
                <div class="bg-white shadow-sm rounded-lg px-5 py-8 text-sm text-gray-500 text-center">
                    {!! __('No reports yet. Reports generate on schedule (weekly Mondays 06:00, monthly on the 1st) — or run :command to generate one now.', ['command' => '<code class="bg-gray-100 rounded px-1">php artisan geovis:reports:generate --type=weekly</code>']) !!}
                </div>
            @else
                @php $payload = $report->payload ?? []; @endphp
                <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                    <div class="px-5 pt-4 pb-3 border-b border-gray-100 flex flex-wrap items-baseline justify-between gap-3">
                        <div>
                            <h3 class="font-semibold text-gray-900">{{ __(':type report: :start to :end', ['type' => __(ucfirst($report->type)), 'start' => $report->period_start->toDateString(), 'end' => $report->period_end->toDateString()]) }}</h3>
                            <p class="text-sm text-gray-500 mt-1">{{ __('Generated :datetime · :scope', ['datetime' => $report->generated_at?->toDateTimeString(), 'scope' => __($payload['scope_note'] ?? '')]) }}</p>
                        </div>
                        <div class="text-sm">
                            {{ __('Export:') }}
                            <a href="{{ route('api.v1.brands.reports.export', ['brand' => $brand->id, 'report' => $report->id, 'format' => 'csv']) }}" class="text-indigo-600 hover:text-indigo-800">CSV</a>
                            &middot;
                            <a href="{{ route('api.v1.brands.reports.export', ['brand' => $brand->id, 'report' => $report->id, 'format' => 'json']) }}" class="text-indigo-600 hover:text-indigo-800">JSON</a>
                        </div>
                    </div>

                    {{-- Per-assistant blocks. --}}
                    <div class="divide-y divide-gray-100">
                        @foreach ($payload['assistants'] ?? [] as $assistant => $block)
                            <div class="px-5 py-4">
                                <h4 class="font-semibold text-gray-900">{{ __(config("geovis.assistants.{$assistant}.label", ucfirst($assistant))) }}</h4>
                                <p class="text-sm text-gray-500 mt-1">
                                    {{ __(':answers answers · n=:prompts prompts · period: :period_answers answers / :period_runs runs', ['answers' => $block['n_answers'] ?? 0, 'prompts' => $block['n_prompts'] ?? 0, 'period_answers' => $block['period']['n_answers'] ?? 0, 'period_runs' => $block['period']['n_runs'] ?? 0]) }}
                                </p>
                                <dl class="mt-3 grid grid-cols-2 md:grid-cols-5 gap-3 text-sm">
                                    @foreach ([
                                        ['mention_rate', 'Mention rate'],
                                        ['citation_share', 'Citation share'],
                                        ['share_of_model', 'Share of Model'],
                                        ['citation_rate', 'Citation rate'],
                                        ['citation_persistence', 'Persistence'],
                                    ] as [$key, $title])
                                        @if (isset($block['metrics'][$key]))
                                            <div>
                                                <dt class="text-gray-500">{{ __($title) }}</dt>
                                                <dd class="font-medium text-gray-900">{{ number_format($block['metrics'][$key]['rate'] * 100, 1) }}% <span class="text-xs text-gray-400 font-normal">n={{ $block['metrics'][$key]['n'] }}</span></dd>
                                            </div>
                                        @endif
                                    @endforeach
                                    @if (isset($block['metrics']['visibility_score']))
                                        <div>
                                            <dt class="text-gray-500">{{ __('GEOVis visibility (0-100)') }}</dt>
                                            <dd class="font-medium text-gray-900">{{ $block['metrics']['visibility_score']['score'] === null ? __('Not available') : number_format($block['metrics']['visibility_score']['score'], 1) }} <span class="text-xs text-gray-400 font-normal">n={{ $block['metrics']['visibility_score']['n'] }}</span></dd>
                                        </div>
                                        <div>
                                            <dt class="text-gray-500">{{ __('Mean explicit rank') }}</dt>
                                            <dd class="font-medium text-gray-900">{{ $block['metrics']['recommendation_rank']['mean'] === null ? __('Not available') : number_format($block['metrics']['recommendation_rank']['mean'], 1) }} <span class="text-xs text-gray-400 font-normal">n={{ $block['metrics']['recommendation_rank']['ranked_mentions'] }}</span></dd>
                                        </div>
                                        <div>
                                            <dt class="text-gray-500">{{ __('First-place rate (ranked answers)') }}</dt>
                                            <dd class="font-medium text-gray-900">{{ $block['metrics']['recommendation_rank']['first_place_rate'] === null ? __('Not available') : number_format($block['metrics']['recommendation_rank']['first_place_rate'] * 100, 1).'%' }} <span class="text-xs text-gray-400 font-normal">n={{ $block['metrics']['recommendation_rank']['n'] }}</span></dd>
                                        </div>
                                    @endif
                                </dl>
                                @if (! empty($block['gaps']))
                                    <p class="text-sm text-gray-500 mt-3">
                                        {{ __('Gaps: :lost lost answers · :topic topic gaps · :source source gaps · :recommended recommended but never cited', ['lost' => $block['gaps']['n_lost_answers'] ?? 0, 'topic' => count($block['gaps']['topic_gaps'] ?? []), 'source' => count($block['gaps']['source_gaps'] ?? []), 'recommended' => count($block['gaps']['recommended_never_cited'] ?? [])]) }}
                                    </p>
                                @endif
                                @if (! empty($block['top_sources']['domains']))
                                    <p class="text-sm text-gray-500 mt-1">
                                        {{ __('Top sources:') }}
                                        @foreach (array_slice($block['top_sources']['domains'], 0, 5) as $domain)
                                            {{ $domain['domain'] }} ({{ $domain['citations'] }}){{ ! $loop->last ? ',' : '' }}
                                        @endforeach
                                    </p>
                                @endif
                            </div>
                        @endforeach
                    </div>

                    {{-- Competitor standings. --}}
                    <div class="px-5 py-4 border-t border-gray-100">
                        <h4 class="font-semibold text-gray-900">{{ __('Competitor standings (this period)') }}</h4>
                        @if (empty($payload['competitors']))
                            <p class="text-sm text-gray-500 mt-1">{{ __('No tracked competitors.') }}</p>
                        @else
                            <table class="min-w-full divide-y divide-gray-100 text-sm mt-2">
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th class="px-3 py-2 text-left font-medium text-gray-500">{{ __('Competitor') }}</th>
                                        <th class="px-3 py-2 text-right font-medium text-gray-500">{{ __('Period mentions') }}</th>
                                        <th class="px-3 py-2 text-right font-medium text-gray-500">{{ __('Period answers') }}</th>
                                        <th class="px-3 py-2 text-right font-medium text-gray-500">{{ __('Mentions / 30d') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-50">
                                    @foreach ($payload['competitors'] as $row)
                                        <tr>
                                            <td class="px-3 py-2 font-medium text-gray-900">{{ $row['name'] }}</td>
                                            <td class="px-3 py-2 text-right text-gray-500">{{ $row['period_mentions'] }}</td>
                                            <td class="px-3 py-2 text-right text-gray-500">{{ $row['period_answers'] }}</td>
                                            <td class="px-3 py-2 text-right text-gray-500">{{ $row['mentions_30d'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        @endif
                        @if (! empty($payload['suggested']))
                            <p class="text-sm text-gray-500 mt-3">
                                {{ __('Suggested:') }}
                                @foreach ($payload['suggested'] as $row)
                                    {{ $row['name'] }} ({{ $row['mentions_30d'] }}){{ ! $loop->last ? ',' : '' }}
                                @endforeach
                            </p>
                        @endif
                    </div>
                </section>
            @endif

            {{-- Report list. --}}
            @if ($reports->isNotEmpty())
                <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                    <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                        <h3 class="font-semibold text-gray-900">{{ __('All reports (:count)', ['count' => $reports->count()]) }}</h3>
                    </div>
                    <table class="min-w-full divide-y divide-gray-100 text-sm">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-5 py-2 text-left font-medium text-gray-500">{{ __('Type') }}</th>
                                <th class="px-5 py-2 text-left font-medium text-gray-500">{{ __('Period') }}</th>
                                <th class="px-5 py-2 text-left font-medium text-gray-500">{{ __('Generated') }}</th>
                                <th class="px-5 py-2 text-right font-medium text-gray-500"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-50">
                            @foreach ($reports as $item)
                                <tr class="{{ $report !== null && $item->id === $report->id ? 'bg-indigo-50/40' : '' }}">
                                    <td class="px-5 py-2 font-medium text-gray-900">{{ __(ucfirst($item->type)) }}</td>
                                    <td class="px-5 py-2 text-gray-500">{{ __(':start to :end', ['start' => $item->period_start->toDateString(), 'end' => $item->period_end->toDateString()]) }}</td>
                                    <td class="px-5 py-2 text-gray-500">{{ $item->generated_at?->toDateTimeString() }}</td>
                                    <td class="px-5 py-2 text-right">
                                        <a href="{{ route('dashboard.reports', ['brand' => $brand->id, 'report' => $item->id]) }}" class="text-indigo-600 hover:text-indigo-800">{{ __('View') }}</a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </section>
            @endif
        </div>
    </div>
</x-app-layout>
