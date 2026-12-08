<x-app-layout>
    <x-slot name="header">
        <a href="{{ route('brands.index') }}" class="block mb-2 text-sm text-gray-500 hover:text-gray-700">&larr; {{ __('Brands') }}</a>
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ __('Onboard :brand — Step 3 of 3', ['brand' => $brand->name]) }}
        </h2>
    </x-slot>

    @php
        $draftPrompts = json_decode(old('prompts_json', 'null'), true);
        if (! is_array($draftPrompts) || ! array_is_list($draftPrompts) || collect($draftPrompts)->contains(fn ($row) => ! is_array($row))) {
            $draftPrompts = $bank['prompts'];
        }
        $defaults = ['topic' => null, 'intent' => 'discovery', 'tier' => 'core', 'language' => $languages[0], 'country' => null];
    @endphp

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            <form method="POST" action="{{ route('onboarding.bank.update', ['brand' => $brand->id]) }}"
                  class="bg-white shadow-sm rounded-lg overflow-hidden"
                  x-data="promptBankEditor(@js($draftPrompts), @js($defaults), {{ $maxPrompts }})"
                  @submit="submitting = true"
                  @beforeunload.window="if (dirty && !submitting) $event.returnValue = ''">
                @csrf
                <input type="hidden" name="version" value="{{ old('version', $bank['bank_version']) }}">
                <input type="hidden" name="prompts_json" :value="payload">
                <div class="px-6 pt-5 pb-4 border-b border-gray-100 flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h3 class="font-semibold text-gray-900">{{ __('Review the prompt bank — :version', ['version' => $bank['bank_version']]) }}</h3>
                        <p class="text-sm text-gray-500 mt-1">
                            <span x-text="prompts.length">{{ count($draftPrompts) }}</span> {{ __('prompts') }} · {{ count($bank['topics']) }} {{ __('topics') }}
                            @if ($bank['active_bank_version'])
                                · {{ __('active bank: :version', ['version' => $bank['active_bank_version']]) }}
                            @endif
                        </p>
                        <p class="text-sm text-gray-500 mt-1">{{ __('Edit questions and their settings, add your own, or remove prompts to set the scope of your test. Changes are saved as a new bank version.') }}</p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <x-secondary-button type="submit" name="action" value="save" x-bind:disabled="prompts.length === 0">{{ __('Save draft') }}</x-secondary-button>
                        <x-primary-button type="submit" name="action" value="activate" x-bind:disabled="prompts.length === 0">{{ __('Save & activate bank') }}</x-primary-button>
                    </div>
                </div>
                @if (session('status'))
                    <p role="status" class="px-6 py-3 text-sm text-green-700">{{ session('status') }}</p>
                @endif
                @if ($errors->any())
                    <div role="alert" class="px-6 py-4 text-sm text-red-600">
                        <ul class="list-disc list-inside">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
                <div class="px-6 py-4 border-b border-gray-100">
                    <p class="text-xs font-medium uppercase tracking-wide text-gray-400">{{ __('Brand terms') }}</p>
                    <p class="text-sm text-gray-700 mt-1">{{ implode(', ', $bank['brand_terms']) ?: '—' }}</p>
                    <div class="mt-4 flex flex-wrap items-center gap-3">
                        <label for="prompt-filter" class="sr-only">{{ __('Search prompts') }}</label>
                        <input id="prompt-filter" type="search" x-model="query" placeholder="{{ __('Search prompts, topics, or languages') }}" class="rounded-md border-gray-300 shadow-sm text-sm flex-1 min-w-0">
                        <x-secondary-button @click="add" x-bind:disabled="prompts.length >= {{ $maxPrompts }}">{{ __('Add prompt') }}</x-secondary-button>
                        <x-secondary-button @click="selectVisible">{{ __('Select visible') }}</x-secondary-button>
                        <x-secondary-button @click="selected = []" x-bind:disabled="selected.length === 0">{{ __('Clear selection') }}</x-secondary-button>
                        <x-secondary-button @click="removeSelected" x-bind:disabled="selected.length === 0">{{ __('Remove selected') }} (<span x-text="selected.length">0</span>)</x-secondary-button>
                    </div>
                    <p class="mt-2 text-xs text-gray-500">{{ __('Keep at least one prompt. Maximum :max prompts, :chars characters each. Select visible applies to the current search.', ['max' => $maxPrompts, 'chars' => 2000]) }}</p>
                </div>
                <div class="overflow-x-auto max-h-[60vh] overflow-y-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50 sticky top-0">
                            <tr>
                                <th class="px-3 py-3"><span class="sr-only">{{ __('Select') }}</span></th>
                                @foreach (['Prompt', 'Topic', 'Intent', 'Tier', 'Language'] as $heading)
                                    <th class="px-3 py-3 text-left font-medium text-gray-500">{{ __($heading) }}</th>
                                @endforeach
                                <th class="px-3 py-3"><span class="sr-only">{{ __('Actions') }}</span></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <template x-for="prompt in visiblePrompts" :key="prompt._key">
                                <tr>
                                    <td class="px-3 py-3 align-top"><input type="checkbox" x-model="selected" :value="prompt._key" aria-label="{{ __('Select prompt') }}" class="rounded border-gray-300 text-indigo-600"></td>
                                    <td class="px-3 py-3 align-top"><textarea x-model="prompt.text" rows="3" maxlength="2000" aria-label="{{ __('Prompt text') }}" class="w-full min-w-[16rem] rounded-md border-gray-300 shadow-sm text-sm"></textarea></td>
                                    <td class="px-3 py-3 align-top">
                                        <select x-model="prompt.topic" aria-label="{{ __('Topic') }}" class="max-w-48 rounded-md border-gray-300 text-sm">
                                            <option :value="null">{{ __('No topic') }}</option>
                                            @foreach ($bank['topics'] as $topic)
                                                <option value="{{ $topic['name'] }}">{{ $topic['name'] }}</option>
                                            @endforeach
                                        </select>
                                    </td>
                                    <td class="px-3 py-3 align-top">
                                        <select x-model="prompt.intent" aria-label="{{ __('Intent') }}" class="rounded-md border-gray-300 text-sm">
                                            <option :value="null">{{ __('Unspecified') }}</option>
                                            @foreach ($intents as $intent)
                                                <option value="{{ $intent }}">{{ __($intent) }}</option>
                                            @endforeach
                                        </select>
                                    </td>
                                    <td class="px-3 py-3 align-top">
                                        <select x-model="prompt.tier" aria-label="{{ __('Tier') }}" class="rounded-md border-gray-300 text-sm">
                                            @foreach (['core', 'full'] as $tier)
                                                <option value="{{ $tier }}">{{ __($tier) }}</option>
                                            @endforeach
                                        </select>
                                    </td>
                                    <td class="px-3 py-3 align-top">
                                        <select x-model="prompt.language" aria-label="{{ __('Language') }}" class="rounded-md border-gray-300 text-sm">
                                            @foreach ($languages as $language)
                                                <option value="{{ $language }}">{{ __($language) }}</option>
                                            @endforeach
                                        </select>
                                    </td>
                                    <td class="px-3 py-3 align-top"><button type="button" @click="remove(prompt._key)" class="text-red-600 hover:text-red-800">{{ __('Remove') }}</button></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                    <p x-show="visiblePrompts.length === 0" class="px-6 py-8 text-sm text-gray-500">{{ __('No prompts to show. Add a prompt or clear the search.') }}</p>
                </div>
                <noscript><p class="px-6 py-4 text-sm text-red-600">{{ __('Enable JavaScript to edit and save the prompt bank.') }}</p></noscript>
                <div class="px-6 py-4 border-t border-gray-100">
                    <a href="{{ route('onboarding.topics', ['brand' => $brand->id]) }}" class="text-sm text-gray-500 hover:text-gray-700">&larr; {{ __('Back to topics (generates a new version on submit)') }}</a>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
