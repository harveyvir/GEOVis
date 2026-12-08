<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                    {{ __('AI Answers — :brand', ['brand' => $brand->name]) }}
                </h2>
                <p class="text-sm text-gray-500 mt-1">
                    {{ __('Every probed answer, with the brands it names and its citations.') }}
                    @if ($prompt)
                        {{ __('Filtered to prompt: “:prompt”', ['prompt' => $prompt->canonical_text]) }}
                        <a href="{{ route('dashboard.answers', ['brand' => $brand->id]) }}" class="text-indigo-600 hover:text-indigo-800">{{ __('(clear)') }}</a>
                    @endif
                </p>
            </div>
            <a href="{{ route('dashboard', ['brand' => $brand->id]) }}" class="text-sm text-indigo-600 hover:text-indigo-800">&larr; {{ __('Overview') }}</a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            <form method="GET" action="{{ route('dashboard.answers', ['brand' => $brand->id]) }}" class="bg-white shadow-sm rounded-lg px-5 py-4 flex flex-wrap items-end gap-4">
                <div>
                    <x-input-label for="filter-assistant" :value="__('Assistant')" />
                    <select id="filter-assistant" name="assistant" class="mt-1 rounded-md border-gray-300 shadow-sm text-sm focus:border-indigo-500 focus:ring-indigo-500">
                        <option value="">{{ __('All assistants') }}</option>
                        @foreach (\App\Models\ProbeRun::ASSISTANTS as $option)
                            <option value="{{ $option }}" @selected($assistant === $option)>{{ __(config("geovis.assistants.{$option}.label", ucfirst($option))) }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <x-input-label for="filter-channel" :value="__('Channel')" />
                    <select id="filter-channel" name="channel" class="mt-1 rounded-md border-gray-300 shadow-sm text-sm focus:border-indigo-500 focus:ring-indigo-500">
                        <option value="">{{ __('All channels') }}</option>
                        @foreach (\App\Models\ProbeRun::CHANNELS as $option)
                            <option value="{{ $option }}" @selected($channel === $option)>{{ __(config("geovis.channels.{$option}.label", ucfirst($option))) }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <x-input-label for="filter-market" :value="__('Market')" />
                    <select id="filter-market" name="market" class="mt-1 rounded-md border-gray-300 shadow-sm text-sm focus:border-indigo-500 focus:ring-indigo-500">
                        <option value="">{{ __('All markets') }}</option>
                        @foreach ($markets as $option)
                            <option value="{{ $option }}" @selected($market === $option)>{{ $option }}</option>
                        @endforeach
                    </select>
                </div>
                @if ($prompt)
                    <input type="hidden" name="prompt_id" value="{{ $prompt->uuid }}">
                @endif
                <x-primary-button>{{ __('Filter') }}</x-primary-button>
                @if ($assistant || $channel || $market || $prompt)
                    <a href="{{ route('dashboard.answers', ['brand' => $brand->id]) }}" class="text-sm text-gray-500 hover:text-gray-700 pb-2">{{ __('Clear filters') }}</a>
                @endif
                <span class="text-sm text-gray-500 pb-2 ml-auto">{{ __(':count answers', ['count' => $runs->total()]) }}</span>
            </form>

            <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                @if ($runs->isEmpty())
                    <p class="px-5 py-8 text-sm text-gray-500 text-center">{{ __('No answers match these filters yet.') }}</p>
                @else
                    <ul class="divide-y divide-gray-100">
                        @foreach ($runs as $run)
                            <li class="px-5 py-4">
                                <a href="{{ route('dashboard.answers.show', ['brand' => $brand->id, 'run' => $run->uuid]) }}" class="block">
                                    <div class="flex items-baseline justify-between gap-4">
                                        <p class="text-sm font-medium text-gray-900">{{ $run->prompt?->canonical_text }}</p>
                                        <span class="shrink-0 text-xs text-gray-500">{{ __(config("geovis.assistants.{$run->assistant}.label", $run->assistant)) }} <x-channel-badge :channel="$run->channel" class="ml-1" /> &middot; {{ $run->created_at?->toDateTimeString() }}</span>
                                    </div>
                                    <p class="text-sm text-gray-500 mt-1 line-clamp-2">{{ \Illuminate\Support\Str::limit($run->answer_text ?? '', 280) }}</p>
                                    @if ($run->mentions->isNotEmpty())
                                        <p class="text-xs text-gray-400 mt-2">
                                            {{ __('Brands named:') }}
                                            {{ $run->mentions->pluck('entity')->unique()->implode(', ') }}
                                        </p>
                                    @endif
                                </a>
                            </li>
                        @endforeach
                    </ul>
                    <div class="px-5 py-4 border-t border-gray-100">
                        {{ $runs->links() }}
                    </div>
                @endif
            </section>
        </div>
    </div>
</x-app-layout>
