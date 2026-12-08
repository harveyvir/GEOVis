<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                    {{ __('Competitors — :brand', ['brand' => $brand->name]) }}
                </h2>
                <p class="text-sm text-gray-500 mt-1">{{ __('The tracked set is user-confirmed. Suggestions come from brands named in your own monitored answers, ranked by 30-day mentions.') }}</p>
            </div>
            <a href="{{ route('dashboard', ['brand' => $brand->id]) }}" class="text-sm text-indigo-600 hover:text-indigo-800">&larr; {{ __('Overview') }}</a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('competitor_status'))
                <div class="bg-green-50 border border-green-200 text-green-800 text-sm rounded-lg px-4 py-3">{{ session('competitor_status') }}</div>
            @endif
            @if (session('competitor_error'))
                <div class="bg-red-50 border border-red-200 text-red-800 text-sm rounded-lg px-4 py-3">{{ session('competitor_error') }}</div>
            @endif

            <section class="bg-white shadow-sm rounded-lg px-5 py-4">
                <h3 class="font-semibold text-gray-900">{{ __('Brand discovery') }}</h3>
                <p class="text-sm text-gray-500 mt-1">{{ __('Discovery runs after collection using DeepSeek or OpenAI. Accept a suggestion to include it in comparisons of saved answers.') }}</p>
                <p class="text-sm text-gray-700 mt-2">{{ __(':completed processed · :pending pending · :failed failed', ['completed' => $discoveryCompleted, 'pending' => $discoveryPending, 'failed' => $discoveryErrors]) }}</p>
                <form method="POST" action="{{ route('dashboard.competitors.discover', $brand) }}" class="mt-3">
                    @csrf
                    <x-primary-button>{{ __('Analyze saved answers / retry discovery') }}</x-primary-button>
                </form>
                <p class="text-xs text-gray-500 mt-2">{{ __('Uses your configured API key for text extraction. It does not repeat searches or collect new answers.') }}</p>
            </section>

            <div class="grid gap-6 lg:grid-cols-2">
                {{-- Tracked. --}}
                <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                    <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                        <h3 class="font-semibold text-gray-900">{{ __('Tracked (:count)', ['count' => $tracked->count()]) }}</h3>
                        <p class="text-sm text-gray-500 mt-1">{{ __('Measured against in every metric.') }}</p>
                    </div>
                    @if ($tracked->isEmpty())
                        <p class="px-5 py-4 text-sm text-gray-500">{{ __('No tracked competitors yet. Accept a suggestion below, or add one manually.') }}</p>
                    @else
                        <ul class="divide-y divide-gray-50">
                            @foreach ($tracked as $competitor)
                                <li class="px-5 py-3 flex items-start justify-between gap-3">
                                    <div>
                                        <p class="text-sm font-medium text-gray-900">{{ $competitor->name }}</p>
                                        @if (! empty($competitor->aliases))
                                            <p class="text-xs text-gray-400 mt-1">{{ __('Aliases: :aliases', ['aliases' => implode(', ', (array) $competitor->aliases)]) }}</p>
                                        @endif
                                        @if (! empty($competitor->domains))
                                            <p class="text-xs text-gray-400">{{ __('Domains: :domains', ['domains' => implode(', ', (array) $competitor->domains)]) }}</p>
                                        @endif
                                        <p class="text-xs text-gray-400">{{ __('Source: :source · :status · :count mentions / 30d', ['source' => __($competitor->source ?? 'manual'), 'status' => __($competitor->is_active ? 'active' : 'inactive'), 'count' => $competitor->mentions_30d]) }}</p>
                                    </div>
                                    <form method="POST" action="{{ route('dashboard.competitors.remove', ['brand' => $brand->id, 'competitor' => $competitor->id]) }}" class="shrink-0">
                                        @csrf
                                        <button type="submit" class="text-xs text-gray-500 hover:text-red-600 border border-gray-300 hover:border-red-300 rounded px-2 py-1">{{ __('Remove') }}</button>
                                    </form>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>

                {{-- Suggested. --}}
                <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                    <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                        <h3 class="font-semibold text-gray-900">{{ __('Suggested (:count)', ['count' => $suggested->count()]) }}</h3>
                        <p class="text-sm text-gray-500 mt-1">{{ __('Brands named in your monitored answers, ranked by 30-day mentions. Nothing enters the tracked set without your acceptance.') }}</p>
                    </div>
                    @if ($suggested->isEmpty())
                        <p class="px-5 py-4 text-sm text-gray-500">{{ __('No suggestions yet. Discovery processes your saved answers after collection.') }}</p>
                    @else
                        <ul class="divide-y divide-gray-50">
                            @foreach ($suggested as $competitor)
                                <li class="px-5 py-3 flex items-start justify-between gap-3">
                                    <div>
                                        <p class="text-sm font-medium text-gray-900">{{ $competitor->name }} <span class="ml-2 text-xs font-normal text-amber-700 bg-amber-50 border border-amber-200 rounded px-2 py-0.5">{{ __('suggested') }}</span></p>
                                        <p class="text-xs text-gray-400 mt-1">{{ __(':count mentions in the last 30 days', ['count' => $competitor->mentions_30d]) }}</p>
                                    </div>
                                    <div class="shrink-0 flex gap-2">
                                        <form method="POST" action="{{ route('dashboard.competitors.accept', ['brand' => $brand->id, 'competitor' => $competitor->id]) }}">
                                            @csrf
                                            <button type="submit" class="text-xs text-white bg-indigo-600 hover:bg-indigo-700 rounded px-2 py-1">{{ __('Accept & track') }}</button>
                                        </form>
                                        <form method="POST" action="{{ route('dashboard.competitors.remove', ['brand' => $brand->id, 'competitor' => $competitor->id]) }}">
                                            @csrf
                                            <button type="submit" class="text-xs text-gray-500 hover:text-red-600 border border-gray-300 hover:border-red-300 rounded px-2 py-1">{{ __('Dismiss') }}</button>
                                        </form>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            </div>

            {{-- Manual add. --}}
            <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                    <h3 class="font-semibold text-gray-900">{{ __('Add a competitor manually') }}</h3>
                    <p class="text-sm text-gray-500 mt-1">{{ __('A name matching a suggested or removed competitor re-tracks it instead of creating a duplicate.') }}</p>
                </div>
                <form method="POST" action="{{ route('dashboard.competitors.store', ['brand' => $brand->id]) }}" class="px-5 py-4 grid gap-3 md:grid-cols-3">
                    @csrf
                    <div>
                        <x-input-label for="competitor-name" :value="__('Name')" />
                        <x-text-input id="competitor-name" name="name" type="text" class="mt-1 block w-full" required />
                    </div>
                    <div>
                        <x-input-label for="competitor-domains" :value="__('Domains (comma-separated)')" />
                        <x-text-input id="competitor-domains" name="domains" type="text" class="mt-1 block w-full" placeholder="example.com, shop.example.com" />
                    </div>
                    <div>
                        <x-input-label for="competitor-aliases" :value="__('Aliases (comma-separated)')" />
                        <x-text-input id="competitor-aliases" name="aliases" type="text" class="mt-1 block w-full" placeholder="{{ __('Short name, alternate spelling') }}" />
                    </div>
                    <div class="md:col-span-3">
                        <x-primary-button>{{ __('Add to tracked set') }}</x-primary-button>
                    </div>
                </form>
            </section>

            @if ($removed->isNotEmpty())
                <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                    <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                        <h3 class="font-semibold text-gray-900">{{ __('Removed (:count)', ['count' => $removed->count()]) }}</h3>
                        <p class="text-sm text-gray-500 mt-1">{{ __('Removed competitors stay in the library and can be re-tracked any time.') }}</p>
                    </div>
                    <ul class="divide-y divide-gray-50">
                        @foreach ($removed as $competitor)
                            <li class="px-5 py-3 flex items-start justify-between gap-3">
                                <p class="text-sm text-gray-500">{{ $competitor->name }}</p>
                                <form method="POST" action="{{ route('dashboard.competitors.accept', ['brand' => $brand->id, 'competitor' => $competitor->id]) }}" class="shrink-0">
                                    @csrf
                                    <button type="submit" class="text-xs text-indigo-600 hover:text-indigo-800 border border-gray-300 hover:border-indigo-400 rounded px-2 py-1">{{ __('Re-track') }}</button>
                                </form>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </div>
    </div>
</x-app-layout>
