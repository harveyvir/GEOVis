<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                    {{ __('Cited sources — :brand', ['brand' => $brand->name]) }}
                </h2>
                <p class="text-sm text-gray-500 mt-1">
                    {!! __('The domains AI answers cite, and how much each one feeds the answers. :citations in this view.', ['citations' => '<span data-sources-n>'.e(__(':count citations', ['count' => $domainBoard['n']])).'</span>']) !!}
                </p>
            </div>
            <a href="{{ route('dashboard', ['brand' => $brand->id]) }}" class="text-sm text-indigo-600 hover:text-indigo-800">&larr; {{ __('Overview') }}</a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            {{-- Assistant switcher: server-rendered links + JS refresh from /api/v1. --}}
            <div class="flex flex-wrap items-center gap-2" data-assistant-switcher data-endpoint="{{ route('api.v1.brands.sources', ['brand' => $brand->id]) }}" data-target="sources-board" data-kind="sources">
                <span class="text-sm font-medium text-gray-700">{{ __('Assistant:') }}</span>
                @foreach (\App\Models\ProbeRun::ASSISTANTS as $option)
                    <a href="{{ route('dashboard.sources', ['brand' => $brand->id, 'assistant' => $option]) }}"
                       data-assistant-option="{{ $option }}"
                       class="assistant-option px-3 py-1 text-sm rounded-full border {{ $assistant === $option ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-gray-300 bg-white text-gray-700 hover:border-indigo-400' }}">
                        {{ __(config("geovis.assistants.{$option}.label", ucfirst($option))) }}
                    </a>
                @endforeach
                <span data-switcher-status class="text-sm text-gray-400 ml-2 hidden">{{ __('Loading…') }}</span>
            </div>

            <div id="sources-board">
                {{-- Cited-sources board. --}}
                <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                    <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                        <h3 class="font-semibold text-gray-900">{{ __('Cited-sources board') }}</h3>
                    </div>
                    @if (empty($domainBoard['domains']))
                        <p class="px-5 py-8 text-sm text-gray-500 text-center">{{ __('No citations yet for this assistant.') }}</p>
                    @else
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200 text-sm" data-board-table>
                                <thead class="bg-gray-50">
                                    <tr>
                                        <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Domain') }}</th>
                                        <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Type') }}</th>
                                        <th class="px-5 py-3 text-right font-medium text-gray-500">{{ __('Citations') }}</th>
                                        <th class="px-5 py-3 text-right font-medium text-gray-500">{{ __('Answers') }}</th>
                                        <th class="px-5 py-3 text-right font-medium text-gray-500">{{ __('Share') }}</th>
                                        <th class="px-5 py-3 text-right font-medium text-gray-500">{{ __('Brands funnelled') }}</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100" data-board-body>
                                    @foreach ($domainBoard['domains'] as $row)
                                        <tr>
                                            <td class="px-5 py-3 font-medium text-gray-900">{{ $row['domain'] }}</td>
                                            <td class="px-5 py-3 text-gray-500">{{ __($row['type']) }} <span class="text-gray-400">({{ __($row['source_class']) }})</span></td>
                                            <td class="px-5 py-3 text-right text-gray-900">{{ $row['citations'] }}</td>
                                            <td class="px-5 py-3 text-right text-gray-500">{{ $row['answers'] }}</td>
                                            <td class="px-5 py-3 text-right text-gray-900">{{ number_format($row['share'] * 100, 1) }}%</td>
                                            <td class="px-5 py-3 text-right text-gray-500">{{ $row['brands_funnelled'] }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </section>

                <div class="grid gap-6 lg:grid-cols-2 mt-6">
                    {{-- Source mix by class. --}}
                    <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                        <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                            <h3 class="font-semibold text-gray-900">{{ __('Source mix by class') }}</h3>
                            <p class="text-sm text-gray-500 mt-1">{{ __('n=:count citations', ['count' => $sourceMix['n']]) }}</p>
                        </div>
                        <div data-breakdown="by_class">
                            @forelse ($sourceMix['by_class'] as $class => $row)
                                <div class="px-5 py-3 flex items-baseline justify-between text-sm border-b border-gray-50 last:border-0">
                                    <span class="text-gray-700">{{ __($class) }}</span>
                                    <span class="text-gray-900 font-medium">{{ $row['count'] }} <span class="text-gray-400 font-normal">({{ number_format($row['share'] * 100, 1) }}%)</span></span>
                                </div>
                            @empty
                                <p class="px-5 py-4 text-sm text-gray-500">{{ __('No citations yet.') }}</p>
                            @endforelse
                        </div>
                    </section>

                    {{-- Source mix by platform. --}}
                    <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                        <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                            <h3 class="font-semibold text-gray-900">{{ __('Source mix by platform') }}</h3>
                            <p class="text-sm text-gray-500 mt-1">{{ __('n=:count citations', ['count' => $sourceMix['n']]) }}</p>
                        </div>
                        <div data-breakdown="by_platform">
                            @forelse ($sourceMix['by_platform'] as $platform => $row)
                                <div class="px-5 py-3 flex items-baseline justify-between text-sm border-b border-gray-50 last:border-0">
                                    <span class="text-gray-700">{{ __($platform) }}</span>
                                    <span class="text-gray-900 font-medium">{{ $row['count'] }} <span class="text-gray-400 font-normal">({{ number_format($row['share'] * 100, 1) }}%)</span></span>
                                </div>
                            @empty
                                <p class="px-5 py-4 text-sm text-gray-500">{{ __('No citations yet.') }}</p>
                            @endforelse
                        </div>
                    </section>
                </div>
            </div>
        </div>
    </div>

    @push('scripts')
        @vite(['resources/js/dashboard.js'])
    @endpush
</x-app-layout>
