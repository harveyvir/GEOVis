<x-app-layout>
    <x-slot name="header">
        <a href="{{ route('brands.index') }}" class="text-sm text-gray-500 hover:text-gray-700">&larr; {{ __('Brands') }}</a>
        <h2 class="mt-2 font-semibold text-xl text-gray-800">{{ __('Manage :brand', ['brand' => $brand->name]) }}</h2>
    </x-slot>

    <div class="py-8">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('status'))
                <p role="status" class="bg-green-50 border border-green-200 text-green-800 text-sm rounded-lg px-4 py-3">{{ session('status') }}</p>
            @endif
            <section class="bg-white shadow-sm rounded-lg p-6">
                <h3 class="font-semibold text-gray-900">{{ __('Brand settings') }}</h3>
                <form method="POST" action="{{ route('brands.update', $brand) }}" class="mt-4 space-y-4">
                    @csrf
                    @method('PATCH')
                    <div>
                        <x-input-label for="name" :value="__('Brand name')" />
                        <x-text-input id="name" name="name" type="text" :value="old('name', $brand->name)" required maxlength="160" class="mt-1 block w-full" />
                        <x-input-error :messages="$errors->get('name')" class="mt-2" />
                    </div>
                    <div>
                        <x-input-label for="website_url" :value="__('Website URL')" />
                        <x-text-input id="website_url" name="website_url" type="url" :value="old('website_url', $brand->website_url)" maxlength="255" class="mt-1 block w-full" />
                        <x-input-error :messages="$errors->get('website_url')" class="mt-2" />
                    </div>
                    <div>
                        <x-input-label for="language" :value="__('Brand language')" />
                        <select id="language" name="language" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm text-sm">
                            @foreach (array_unique(['en', 'zh-CN', $brand->language]) as $language)
                                <option value="{{ $language }}" @selected(old('language', $brand->language) === $language)>{{ __($language) }}</option>
                            @endforeach
                        </select>
                        <x-input-error :messages="$errors->get('language')" class="mt-2" />
                    </div>
                    <p class="text-sm text-gray-500">{{ __('Existing prompt banks and answers are kept. Review terms and topics to generate a new bank after changing your brand details.') }}</p>
                    <x-primary-button>{{ __('Save settings') }}</x-primary-button>
                </form>
            </section>

            <section class="bg-white shadow-sm rounded-lg p-6">
                <h3 class="font-semibold text-gray-900">{{ __('Setup and monitoring') }}</h3>
                @if ($setupState)
                    <p class="mt-2 text-sm text-amber-700">{{ $setupState['step_label'] }}</p>
                @endif
                <div class="mt-4 flex flex-wrap items-center gap-4 text-sm">
                    @if ($setupState && $setupState['retry'])
                        <form method="POST" action="{{ route('onboarding.retry-fetch', $brand) }}">
                            @csrf
                            <button type="submit" class="text-indigo-600 hover:text-indigo-800">{{ __('Retry website fetch') }}</button>
                        </form>
                    @elseif ($setupState)
                        <a href="{{ $setupState['continue_url'] }}" class="text-indigo-600 hover:text-indigo-800">{{ __('Continue setup') }}</a>
                    @else
                        <a href="{{ route('dashboard', ['brand' => $brand->id]) }}" class="text-indigo-600 hover:text-indigo-800">{{ __('Dashboard') }}</a>
                    @endif
                    @if ($brand->brand_understanding_json !== null)
                        <a href="{{ route('onboarding.topics', $brand) }}" class="text-indigo-600 hover:text-indigo-800">{{ __('Review terms and topics') }}</a>
                    @endif
                    @if ($brand->prompts_count > 0)
                        <a href="{{ route('onboarding.bank', $brand) }}" class="text-indigo-600 hover:text-indigo-800">{{ __('Review prompt bank') }}</a>
                        <a href="{{ route('dashboard.prompts', $brand) }}" class="text-indigo-600 hover:text-indigo-800">{{ __('Prompts') }}</a>
                        <a href="{{ route('dashboard.competitors', $brand) }}" class="text-indigo-600 hover:text-indigo-800">{{ __('Competitors') }}</a>
                    @endif
                </div>
            </section>

            <section class="bg-white border border-red-200 shadow-sm rounded-lg p-6">
                <h3 class="font-semibold text-red-700">{{ __('Delete brand') }}</h3>
                <p class="mt-2 text-sm text-gray-600">{{ __('Permanently remove this brand and its prompt banks, answers, citations, mentions, competitors, and reports. This cannot be undone.') }}</p>
                <p class="mt-2 text-sm text-gray-500">{{ __('Shared source posts and raw collection files are kept.') }}</p>
                <form method="POST" action="{{ route('brands.destroy', $brand) }}" class="mt-4 space-y-3">
                    @csrf
                    @method('DELETE')
                    <x-input-label for="confirmation" :value="__('Type :brand to confirm deletion', ['brand' => $brand->name])" />
                    <x-text-input id="confirmation" name="confirmation" type="text" required autocomplete="off" class="block w-full" />
                    <x-input-error :messages="$errors->get('confirmation')" class="mt-2" />
                    <x-danger-button>{{ __('Delete brand') }}</x-danger-button>
                </form>
            </section>
        </div>
    </div>
</x-app-layout>
