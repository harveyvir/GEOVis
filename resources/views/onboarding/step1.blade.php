<x-app-layout>
    <x-slot name="header">
        <a href="{{ route('brands.index') }}" class="block mb-2 text-sm text-gray-500 hover:text-gray-700">&larr; {{ __('Brands') }}</a>
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ __('Onboard a brand — Step 1 of 3') }}
        </h2>
    </x-slot>

    <div class="py-8">
        <div class="max-w-2xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('status'))
                <div class="bg-green-50 border border-green-200 text-green-800 text-sm rounded-lg px-4 py-3">{{ session('status') }}</div>
            @endif
            @if (session('setup_error'))
                <div class="bg-red-50 border border-red-200 text-red-800 text-sm rounded-lg px-4 py-3">{{ session('setup_error') }}</div>
            @endif

            @if (! empty($incompleteSetups))
                <div class="bg-amber-50 border border-amber-200 rounded-lg overflow-hidden">
                    <div class="px-6 pt-5 pb-4 border-b border-amber-200">
                        <h3 class="font-semibold text-amber-900">{{ __('Incomplete brand setups') }}</h3>
                        <p class="text-sm text-amber-800 mt-1">{{ __('These brands were started but never finished — their prompt bank is not activated yet. Continue where you left off, or delete a setup you no longer need.') }}</p>
                    </div>
                    <ul class="divide-y divide-amber-200">
                        @foreach ($incompleteSetups as $setup)
                            <li class="px-6 py-4 flex flex-wrap items-center justify-between gap-3">
                                <div>
                                    <p class="font-medium text-gray-900">{{ $setup['brand']->name }}</p>
                                    <p class="text-sm text-gray-500">
                                        @if ($setup['brand']->website_url)
                                            {{ $setup['brand']->website_url }} <span class="mx-1">&middot;</span>
                                        @endif
                                        {{ $setup['state']['step_label'] }}
                                    </p>
                                </div>
                                @include('onboarding.partials.setup-actions', ['brand' => $setup['brand'], 'state' => $setup['state']])
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <div class="bg-white shadow-sm rounded-lg overflow-hidden">
                <div class="px-6 pt-5 pb-4 border-b border-gray-100">
                    <h3 class="font-semibold text-gray-900">{{ __('Brand + website') }}</h3>
                    <p class="text-sm text-gray-500 mt-1">{{ __('GEOVis fetches the website and extracts the brand\'s domains, terms, and product lines — then you review them in step 2.') }}</p>
                </div>
                <form method="POST" action="{{ route('onboarding.store') }}" class="px-6 py-5 space-y-4">
                    @csrf
                    <div>
                        <x-input-label for="name" :value="__('Brand name')" />
                        <x-text-input id="name" name="name" type="text" :value="old('name')" required autofocus class="mt-1 block w-full" placeholder="{{ __('e.g. Lumina Air') }}" />
                        <x-input-error :messages="$errors->get('name')" class="mt-2" />
                    </div>
                    <div>
                        <x-input-label for="website" :value="__('Website URL')" />
                        <x-text-input id="website" name="website" type="url" :value="old('website')" required class="mt-1 block w-full" placeholder="https://example.com" />
                        <x-input-error :messages="$errors->get('website')" class="mt-2" />
                        <p class="text-xs text-gray-400 mt-1">{{ __('The homepage plus up to 4 same-domain about/product pages are fetched. Only publicly reachable hosts are fetched.') }}</p>
                    </div>
                    <div>
                        <x-input-label for="keywords" :value="__('Seed keywords (optional)')" />
                        <x-text-input id="keywords" name="keywords" type="text" :value="old('keywords')" class="mt-1 block w-full" placeholder="{{ __('air purifier, HEPA, smart home') }}" />
                        <x-input-error :messages="$errors->get('keywords')" class="mt-2" />
                        <p class="text-xs text-gray-400 mt-1">{{ __('Comma-separated — extra topics beyond what the website suggests.') }}</p>
                    </div>
                    <div>
                        <x-input-label for="language" :value="__('Brand language')" />
                        <select id="language" name="language" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm">
                            <option value="en" @selected(old('language', 'en') === 'en')>{{ __('English (en)') }}</option>
                            <option value="zh-CN" @selected(old('language') === 'zh-CN')>{{ __('Chinese (zh-CN)') }}</option>
                        </select>
                        <p class="text-xs text-gray-400 mt-1">{{ __('This is the primary prompt-bank language. The other configured language is also generated, so the starting bank stays bilingual.') }}</p>
                        <x-input-error :messages="$errors->get('language')" class="mt-2" />
                    </div>
                    <div class="flex items-center justify-end">
                        <x-primary-button>{{ __('Fetch website & continue') }} &rarr;</x-primary-button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
