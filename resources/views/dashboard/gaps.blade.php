<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                    {{ __('Gaps — :brand', ['brand' => $brand->name]) }}
                </h2>
                <p class="text-sm text-gray-500 mt-1">{{ __('Where the brand is losing: lost answers, topic gaps, source gaps, and competitors recommended but never cited.') }}</p>
            </div>
            <a href="{{ route('dashboard', ['brand' => $brand->id]) }}" class="text-sm text-indigo-600 hover:text-indigo-800">&larr; {{ __('Overview') }}</a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            {{-- Assistant switcher: server-rendered links + JS refresh from /api/v1. --}}
            <div class="flex flex-wrap items-center gap-2" data-assistant-switcher data-endpoint="{{ route('api.v1.brands.gaps', ['brand' => $brand->id]) }}" data-target="gaps-board" data-kind="gaps" data-answers-url="{{ route('dashboard.answers.show', ['brand' => $brand->id, 'run' => '__RUN__']) }}">
                <span class="text-sm font-medium text-gray-700">{{ __('Assistant:') }}</span>
                @foreach (\App\Models\ProbeRun::ASSISTANTS as $option)
                    <a href="{{ route('dashboard.gaps', ['brand' => $brand->id, 'assistant' => $option]) }}"
                       data-assistant-option="{{ $option }}"
                       class="assistant-option px-3 py-1 text-sm rounded-full border {{ $assistant === $option ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-gray-300 bg-white text-gray-700 hover:border-indigo-400' }}">
                        {{ __(config("geovis.assistants.{$option}.label", ucfirst($option))) }}
                    </a>
                @endforeach
                <span data-switcher-status class="text-sm text-gray-400 ml-2 hidden">{{ __('Loading…') }}</span>
            </div>

            @if (! $gapsEnabled)
                <div class="bg-white shadow-sm rounded-lg px-5 py-8 text-sm text-gray-500 text-center">
                    {{ __('Gap analysis is disabled (GEOVIS_GAPS_ENABLED=false).') }}
                </div>
            @else
                <div id="gaps-board">
                    {{-- Lost answers. --}}
                    <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                        <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                            <h3 class="font-semibold text-gray-900">{!! __('Lost answers (:count)', ['count' => '<span data-gaps-count>'.e($gaps['n_lost_answers']).'</span>']) !!}</h3>
                            <p class="text-sm text-gray-500 mt-1">{{ __('Answers naming a competitor but not :brand.', ['brand' => $brand->name]) }}</p>
                        </div>
                        <div data-gaps-list="lost_answers">
                            @if (empty($gaps['lost_answers']))
                                <p class="px-5 py-4 text-sm text-gray-500">{{ __('No lost answers for this assistant — every competitor-named answer also names :brand.', ['brand' => $brand->name]) }}</p>
                            @else
                                <ul class="divide-y divide-gray-50">
                                    @foreach ($gaps['lost_answers'] as $lost)
                                        <li class="px-5 py-3">
                                            <a href="{{ route('dashboard.answers.show', ['brand' => $brand->id, 'run' => $lost['answer_id']]) }}" class="block">
                                                <p class="text-sm font-medium text-gray-900">{{ $lost['prompt_text'] }}</p>
                                                <p class="text-sm text-gray-500 mt-1">{{ $lost['snippet'] }}</p>
                                                <p class="text-xs text-gray-400 mt-1">{{ __('Competitors named: :competitors', ['competitors' => implode(', ', $lost['competitors_mentioned'])]) }}</p>
                                            </a>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                        </div>
                    </section>

                    <div class="grid gap-6 lg:grid-cols-2 mt-6">
                        {{-- Topic gaps. --}}
                        <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                            <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                                <h3 class="font-semibold text-gray-900">{{ __('Topic gaps') }}</h3>
                                <p class="text-sm text-gray-500 mt-1">{{ __("Intent classes where a competitor's mention rate beats the brand's.") }}</p>
                            </div>
                            <div data-gaps-list="topic_gaps">
                                @if (empty($gaps['topic_gaps']))
                                    <p class="px-5 py-4 text-sm text-gray-500">{{ __('No topic gaps for this assistant.') }}</p>
                                @else
                                    <table class="min-w-full divide-y divide-gray-100 text-sm">
                                        <thead class="bg-gray-50">
                                            <tr>
                                                <th class="px-5 py-2 text-left font-medium text-gray-500">{{ __('Intent') }}</th>
                                                <th class="px-5 py-2 text-right font-medium text-gray-500">{{ __('Brand') }}</th>
                                                <th class="px-5 py-2 text-right font-medium text-gray-500">{{ __('Leader') }}</th>
                                                <th class="px-5 py-2 text-right font-medium text-gray-500">{{ __('Gap') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-gray-50">
                                            @foreach ($gaps['topic_gaps'] as $gap)
                                                <tr>
                                                    <td class="px-5 py-2 font-medium text-gray-900">{{ __($gap['intent_class']) }}</td>
                                                    <td class="px-5 py-2 text-right text-gray-500">{{ number_format($gap['brand_mention_rate'] * 100, 1) }}%</td>
                                                    <td class="px-5 py-2 text-right text-gray-500">{{ $gap['leader'] }} ({{ number_format($gap['leader_mention_rate'] * 100, 1) }}%)</td>
                                                    <td class="px-5 py-2 text-right font-medium text-gray-900">{{ __(':value pts', ['value' => number_format($gap['gap'] * 100, 1)]) }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                @endif
                            </div>
                        </section>

                        {{-- Source gaps. --}}
                        <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                            <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                                <h3 class="font-semibold text-gray-900">{{ __('Source gaps') }}</h3>
                                <p class="text-sm text-gray-500 mt-1">{{ __('Domains cited in lost answers, rarely in brand answers.') }}</p>
                            </div>
                            <div data-gaps-list="source_gaps">
                                @if (empty($gaps['source_gaps']))
                                    <p class="px-5 py-4 text-sm text-gray-500">{{ __('No source gaps for this assistant.') }}</p>
                                @else
                                    <table class="min-w-full divide-y divide-gray-100 text-sm">
                                        <thead class="bg-gray-50">
                                            <tr>
                                                <th class="px-5 py-2 text-left font-medium text-gray-500">{{ __('Domain') }}</th>
                                                <th class="px-5 py-2 text-right font-medium text-gray-500">{{ __('Lost') }}</th>
                                                <th class="px-5 py-2 text-right font-medium text-gray-500">{{ __('Brand') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-gray-50">
                                            @foreach ($gaps['source_gaps'] as $gap)
                                                <tr>
                                                    <td class="px-5 py-2 font-medium text-gray-900">{{ $gap['domain'] }} <span class="text-xs text-gray-400 font-normal">({{ __($gap['source_class']) }} / {{ __($gap['source_platform']) }})</span></td>
                                                    <td class="px-5 py-2 text-right text-gray-500">{{ $gap['citations_in_lost_answers'] }}</td>
                                                    <td class="px-5 py-2 text-right text-gray-500">{{ $gap['citations_in_brand_answers'] }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                @endif
                            </div>
                        </section>
                    </div>

                    {{-- The 4th gap (P6): recommended but never cited. --}}
                    <section class="bg-white shadow-sm rounded-lg overflow-hidden mt-6">
                        <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                            <h3 class="font-semibold text-gray-900">{!! __('Recommended but never cited (:count)', ['count' => '<span data-gaps-count-rnc>'.e(count($recommendedNeverCited)).'</span>']) !!}</h3>
                            <p class="text-sm text-gray-500 mt-1">{{ __('Tracked competitors mentioned in answers (≥1 mention) with zero citations from their own domains. Competitors without configured domains are not evaluated.') }}</p>
                        </div>
                        <div data-gaps-list="recommended_never_cited">
                            @if (empty($recommendedNeverCited))
                                <p class="px-5 py-4 text-sm text-gray-500">{{ __('No tracked competitor is recommended-but-never-cited for this assistant.') }}</p>
                            @else
                                <table class="min-w-full divide-y divide-gray-100 text-sm">
                                    <thead class="bg-gray-50">
                                        <tr>
                                            <th class="px-5 py-2 text-left font-medium text-gray-500">{{ __('Competitor') }}</th>
                                            <th class="px-5 py-2 text-left font-medium text-gray-500">{{ __('Domains') }}</th>
                                            <th class="px-5 py-2 text-right font-medium text-gray-500">{{ __('Mentions') }}</th>
                                            <th class="px-5 py-2 text-right font-medium text-gray-500">{{ __('Answers') }}</th>
                                            <th class="px-5 py-2 text-right font-medium text-gray-500">{{ __('Citations') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-50">
                                        @foreach ($recommendedNeverCited as $gap)
                                            <tr>
                                                <td class="px-5 py-2 font-medium text-gray-900">{{ $gap['competitor'] }}</td>
                                                <td class="px-5 py-2 text-gray-500">{{ implode(', ', $gap['domains']) }}</td>
                                                <td class="px-5 py-2 text-right text-gray-500">{{ $gap['mentions'] }}</td>
                                                <td class="px-5 py-2 text-right text-gray-500">{{ $gap['answers_mentioned'] }}</td>
                                                <td class="px-5 py-2 text-right font-medium text-gray-900">{{ $gap['citations'] }}</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            @endif
                        </div>
                    </section>
                </div>
            @endif
        </div>
    </div>

    @push('scripts')
        @vite(['resources/js/dashboard.js'])
    @endpush
</x-app-layout>
