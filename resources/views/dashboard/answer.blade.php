<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                    {{ __('Answer — :brand', ['brand' => $brand->name]) }}
                </h2>
                <p class="text-sm text-gray-500 mt-1">
                    {{ __(config("geovis.assistants.{$run->assistant}.label", $run->assistant)) }}
                    <x-channel-badge :channel="$run->channel" class="ml-1" />
                    &middot; {{ $run->created_at?->toDateTimeString() }}
                    &middot; {{ __($run->completion_state ?? $run->status ?? '') }}
                </p>
            </div>
            <a href="{{ route('dashboard.answers', ['brand' => $brand->id, 'assistant' => $run->assistant]) }}" class="text-sm text-indigo-600 hover:text-indigo-800">&larr; {{ __('All answers') }}</a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                    <h3 class="font-semibold text-gray-900">{{ $run->prompt?->canonical_text }}</h3>
                    <p class="text-sm text-gray-500 mt-1">
                        {{ __('Intent: :intent', ['intent' => $run->prompt?->intent_class ? __($run->prompt->intent_class) : '—']) }}
                        @if ($run->prompt?->country)
                            &middot; {{ __('Market: :market', ['market' => $run->prompt->country]) }}
                        @endif
                        &middot; {{ __('Tier: :tier', ['tier' => $run->prompt?->tier ? __($run->prompt->tier) : '—']) }}
                        &middot; {{ __('Bank: :bank', ['bank' => $run->prompt?->bank_version ?? '—']) }}
                    </p>
                </div>
                <div class="px-5 py-4">
                    <p class="text-xs font-medium uppercase tracking-wide text-gray-400 mb-2">{{ __('Full answer text') }}</p>
                    @if ($run->answer_text)
                        <div class="text-sm leading-relaxed text-gray-800 whitespace-pre-wrap">{{ $run->answer_text }}</div>
                    @else
                        <p class="text-sm text-gray-500">{{ __('This run has no answer text.') }}</p>
                    @endif
                </div>
                <div class="px-5 py-3 text-sm text-gray-500">
                    {{ __('Explicit recommendation rank') }}:
                    @if ($recommendationRank['rank'] !== null)
                        <span class="font-medium text-gray-900">#{{ $recommendationRank['rank'] }}</span>
                        <p class="mt-1">{{ $recommendationRank['evidence'] }}</p>
                    @else
                        {{ __('Not explicitly ranked') }}
                    @endif
                </div>
            </section>

            <section class="bg-white shadow-sm rounded-lg px-5 py-4 text-sm">
                <h3 class="font-semibold text-gray-900">{{ __('Brand discovery') }}</h3>
                @if ($run->analysis_json['discovery_error'] ?? null)
                    <p class="mt-2 text-red-700 break-words">{{ $run->analysis_json['discovery_error'] }}</p>
                @elseif ($run->competitor_detection_at)
                    <p class="mt-2 text-gray-600">{{ __('Discovery completed') }}</p>
                    <p class="mt-1 text-gray-600">{{ $run->competitorDetections()->pluck('name')->implode(', ') }}</p>
                @else
                    <p class="mt-2 text-gray-600">{{ __('Discovery pending') }}</p>
                @endif
                <a href="{{ route('dashboard.competitors', $brand) }}" class="inline-block mt-2 text-indigo-600">{{ __('Review suggestions / retry discovery') }}</a>
            </section>

            <div class="grid gap-6 lg:grid-cols-2">
                {{-- Brands named. --}}
                <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                    <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                        <h3 class="font-semibold text-gray-900">{{ __('Brands named') }}</h3>
                        <p class="text-sm text-gray-500 mt-1">
                            @if ($firstMentionPosition !== null)
                                {{ __(':brand first mentioned at position :position.', ['brand' => $brand->name, 'position' => $firstMentionPosition]) }}
                            @else
                                {{ __(':brand is not mentioned in this answer.', ['brand' => $brand->name]) }}
                            @endif
                        </p>
                    </div>
                    @if ($mentions->isEmpty())
                        <p class="px-5 py-4 text-sm text-gray-500">{{ __('No brand mentions extracted.') }}</p>
                    @else
                        <table class="min-w-full divide-y divide-gray-100 text-sm">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-5 py-2 text-left font-medium text-gray-500">{{ __('Entity') }}</th>
                                    <th class="px-5 py-2 text-left font-medium text-gray-500">{{ __('Type') }}</th>
                                    <th class="px-5 py-2 text-left font-medium text-gray-500">{{ __('Position') }}</th>
                                    <th class="px-5 py-2 text-left font-medium text-gray-500">{{ __('Sentiment') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-50">
                                @foreach ($mentions as $mention)
                                    <tr>
                                        <td class="px-5 py-2 font-medium text-gray-900">{{ $mention->entity }}</td>
                                        <td class="px-5 py-2 text-gray-500">{{ __($mention->entity_type ?? '—') }}</td>
                                        <td class="px-5 py-2 text-gray-500">{{ $mention->position }}</td>
                                        <td class="px-5 py-2 text-gray-500">{{ __('Under development') }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </section>

                {{-- Citations. --}}
                <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                    <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                        <h3 class="font-semibold text-gray-900">{{ __('Citations (:count)', ['count' => $citations->count()]) }}</h3>
                    </div>
                    @if ($citations->isEmpty())
                        <p class="px-5 py-4 text-sm text-gray-500">{{ __('This answer cites no sources.') }}</p>
                    @else
                        <ul class="divide-y divide-gray-50 text-sm">
                            @foreach ($citations as $citation)
                                <li class="px-5 py-3">
                                    <p class="font-medium text-gray-900">
                                        <span class="text-gray-400">[{{ ($citation->position ?? 0) + 1 }}]</span>
                                        @if ($citation->url)
                                            <a href="{{ $citation->url }}" target="_blank" rel="noopener" class="hover:text-indigo-600">{{ $citation->title ?: $citation->domain }}</a>
                                        @else
                                            {{ $citation->title ?: $citation->domain }}
                                        @endif
                                    </p>
                                    <p class="text-xs text-gray-400 mt-1">
                                        {{ $citation->domain ?? __('unknown') }}
                                        &middot; {{ __($citation->source_class ?? 'unknown') }}
                                        @if ($citation->source_platform)
                                            &middot; {{ __($citation->source_platform) }}
                                        @endif
                                    </p>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            </div>
        </div>
    </div>
</x-app-layout>
