<x-app-layout>
    <x-slot name="header">
        <a href="{{ route('brands.index') }}" class="block mb-2 text-sm text-gray-500 hover:text-gray-700">&larr; {{ __('Brands') }}</a>
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ __('Onboard :brand — Step 2 of 3', ['brand' => $brand->name]) }}
        </h2>
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white shadow-sm rounded-lg overflow-hidden">
                <div class="px-6 pt-5 pb-4 border-b border-gray-100">
                    <h3 class="font-semibold text-gray-900">{{ __('Review terms & topics') }}</h3>
                    <p class="text-sm text-gray-500 mt-1">
                        @if (! empty($brand->domains))
                            {!! __('Extracted from :website — domains: :domains', ['website' => '<a href="'.e($brand->website_url).'" target="_blank" rel="noopener" class="text-indigo-600 hover:text-indigo-800">'.e($brand->website_url).'</a>', 'domains' => e(implode(', ', $brand->domains))]) !!}
                        @else
                            {!! __('Extracted from :website', ['website' => '<a href="'.e($brand->website_url).'" target="_blank" rel="noopener" class="text-indigo-600 hover:text-indigo-800">'.e($brand->website_url).'</a>']) !!}
                        @endif
                    </p>
                    @if ($brand->description)
                        <p class="text-sm text-gray-500 mt-1">{{ $brand->description }}</p>
                    @endif
                </div>
                <form method="POST" action="{{ route('onboarding.topics.update', ['brand' => $brand->id]) }}" class="px-6 py-5 space-y-6">
                    @csrf
                    <div>
                        <x-input-label for="terms" :value="__('Brand terms (one per line)')" />
                        <textarea id="terms" name="terms" rows="5" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm">{{ implode("\n", $terms) }}</textarea>
                        <x-input-error :messages="$errors->get('terms')" class="mt-2" />
                        <p class="text-xs text-gray-400 mt-1">{{ __('The brand name, aliases, and product names the mention extractor matches on. Edit freely — the raw extraction stays stored on the brand for audit.') }}</p>
                    </div>

                    <div>
                        <h4 class="text-sm font-medium text-gray-900">{{ __('Topics') }}</h4>
                        <p class="text-xs text-gray-400 mt-1">{{ __('Keep at least one topic — the prompt bank is generated from topics. Rename, re-label, or remove each one; add new topics below.') }}</p>
                        <p class="text-xs text-gray-500 mt-2">{{ __('For organic brand visibility, use category topics such as air purifiers rather than a specific brand or model. Recommendations and rankings are generated without naming your brand by default.') }}</p>
                        <x-input-error :messages="$errors->get('topics')" class="mt-2" />
                        <div class="mt-3 space-y-2">
                            @foreach ($topics as $topic)
                                <div class="flex items-center gap-2">
                                    <input type="text" name="topics[{{ $topic->id }}][name]" value="{{ $topic->name }}" class="flex-1 rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm" />
                                    <select name="topics[{{ $topic->id }}][intent]" class="rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm">
                                        @foreach ($intents as $intent)
                                            <option value="{{ $intent }}" @selected($topic->intent === $intent)>{{ __($intent) }}</option>
                                        @endforeach
                                    </select>
                                    <label class="flex items-center gap-1 text-sm text-gray-500 whitespace-nowrap">
                                        <input type="checkbox" name="topics[{{ $topic->id }}][remove]" value="1" class="rounded border-gray-300 text-indigo-600 shadow-sm focus:ring-indigo-500" />
                                        {{ __('Remove') }}
                                    </label>
                                </div>
                            @endforeach
                        </div>
                        <div class="mt-4">
                            <h5 class="text-sm font-medium text-gray-700">{{ __('Add topics') }}</h5>
                            <div class="mt-2 space-y-2">
                                @for ($i = 0; $i < 2; $i++)
                                    <div class="flex items-center gap-2">
                                        <input type="text" name="new_topics[{{ $i }}][name]" value="" placeholder="{{ __('New topic name') }}" class="flex-1 rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm" />
                                        <select name="new_topics[{{ $i }}][intent]" class="rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm">
                                            @foreach ($intents as $intent)
                                                <option value="{{ $intent }}">{{ __($intent) }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                @endfor
                            </div>
                        </div>
                    </div>

                    <div class="flex items-center justify-between">
                        <a href="{{ route('onboarding.create') }}" class="text-sm text-gray-500 hover:text-gray-700">&larr; {{ __('Back to step 1') }}</a>
                        <x-primary-button>{{ __('Generate prompt bank') }} &rarr;</x-primary-button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
