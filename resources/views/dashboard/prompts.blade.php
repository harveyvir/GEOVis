<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                    {{ __('Prompts — :brand', ['brand' => $brand->name]) }}
                </h2>
                <p class="text-sm text-gray-500 mt-1">
                    {{ __(':count prompts in the bank. Runs are all runs, any status; brand mentions and owned citations count distinct completed runs.', ['count' => count($stats['prompts'])]) }}
                </p>
            </div>
            <a href="{{ route('dashboard', ['brand' => $brand->id]) }}" class="text-sm text-indigo-600 hover:text-indigo-800">&larr; {{ __('Overview') }}</a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-8">

            @if (session('status'))
                <div class="bg-green-50 border border-green-200 text-green-800 text-sm rounded-lg px-4 py-3">{{ session('status') }}</div>
            @endif
            @if (session('prompt_error'))
                <div class="bg-red-50 border border-red-200 text-red-800 text-sm rounded-lg px-4 py-3">{{ session('prompt_error') }}</div>
            @endif
            @if ($errors->any())
                <div class="bg-red-50 border border-red-200 text-red-800 text-sm rounded-lg px-4 py-3">
                    <ul class="list-disc list-inside">
                        @foreach ($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            {{-- Add a prompt --}}
            <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                    <h3 class="font-semibold text-gray-900">{{ __('Add a prompt') }}</h3>
                    <p class="text-sm text-gray-500 mt-1">{{ $brand->active_bank_version ? __('Adds one prompt to the active bank version (:version). Duplicates of a prompt already in the bank are rejected.', ['version' => $brand->active_bank_version]) : __('Adds one prompt to the active bank version. Duplicates of a prompt already in the bank are rejected.') }}</p>
                </div>
                <form method="POST" action="{{ route('dashboard.prompts.store', ['brand' => $brand->id]) }}" class="px-5 py-4 space-y-3">
                    @csrf
                    <div>
                        <label for="prompt-text" class="block text-sm font-medium text-gray-700">{{ __('Prompt') }}</label>
                        <textarea id="prompt-text" name="text" rows="2" required maxlength="2000" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm">{{ old('text') }}</textarea>
                    </div>
                    <div class="flex flex-wrap gap-3">
                        <div>
                            <label for="prompt-intent" class="block text-sm font-medium text-gray-700">{{ __('Intent') }}</label>
                            <select id="prompt-intent" name="intent" class="mt-1 block rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm">
                                <option value="">—</option>
                                @foreach (\App\Services\GeoVis\PromptBank\PromptTemplateSet::INTENTS as $intent)
                                    <option value="{{ $intent }}" @selected(old('intent') === $intent)>{{ __($intent) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="prompt-tier" class="block text-sm font-medium text-gray-700">{{ __('Tier') }}</label>
                            <select id="prompt-tier" name="tier" class="mt-1 block rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm">
                                <option value="core" @selected(old('tier') === 'core')>{{ __('core') }}</option>
                                <option value="full" @selected(old('tier', 'full') === 'full')>{{ __('full') }}</option>
                            </select>
                        </div>
                        <div>
                            <label for="prompt-language" class="block text-sm font-medium text-gray-700">{{ __('Language') }}</label>
                            <select id="prompt-language" name="language" class="mt-1 block rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm">
                                @foreach ($languages as $language)
                                    <option value="{{ $language }}" @selected(old('language', 'en') === $language)>{{ __($language) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="prompt-topic" class="block text-sm font-medium text-gray-700">{{ __('Topic') }}</label>
                            <select id="prompt-topic" name="topic_id" class="mt-1 block rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm">
                                <option value="">—</option>
                                @foreach ($topics as $topic)
                                    <option value="{{ $topic->id }}" @selected((int) old('topic_id') === (int) $topic->id)>{{ $topic->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <button type="submit" class="text-xs text-white bg-indigo-600 hover:bg-indigo-700 rounded px-2 py-1">{{ __('Add prompt') }}</button>
                </form>
            </section>

            @php($removableIds = array_values(array_column(array_filter($stats['prompts'], fn ($prompt) => ! $prompt['has_runs']), 'id')))
            <section class="bg-white shadow-sm rounded-lg overflow-hidden" x-data="{ selected: [], removable: @js($removableIds) }">
                @if (empty($stats['prompts']))
                    <p class="px-5 py-8 text-sm text-gray-500 text-center">{{ __('No prompts yet — onboard the brand to generate a bank.') }}</p>
                @else
                    <div class="px-5 py-4 border-b border-gray-100">
                        <form id="bulk-remove-prompts" method="POST" action="{{ route('dashboard.prompts.bulk-destroy', $brand) }}" onsubmit="return confirm(@js(__('Delete the selected prompts? This cannot be undone.')));" class="flex flex-wrap items-center gap-3">
                            @csrf
                            @method('DELETE')
                            <input type="hidden" name="prompt_ids" :value="JSON.stringify(selected)">
                            <x-danger-button x-bind:disabled="selected.length === 0">{{ __('Remove selected') }} (<span x-text="selected.length">0</span>)</x-danger-button>
                            <x-secondary-button @click="selected = []" x-bind:disabled="selected.length === 0">{{ __('Clear selection') }}</x-secondary-button>
                            <a href="{{ route('onboarding.bank', $brand) }}" class="text-sm text-indigo-600 hover:text-indigo-800">{{ __('Review prompt bank') }}</a>
                        </form>
                        <p class="mt-2 text-xs text-gray-500">{{ __('Prompts with saved runs are protected. To exclude them from future tests, remove them in a new version through Review prompt bank.') }}</p>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-3 py-3">
                                        <input type="checkbox" :checked="removable.length > 0 && selected.length === removable.length" @change="selected = $event.target.checked ? [...removable] : []" :disabled="removable.length === 0" aria-label="{{ __('Select all removable prompts') }}" class="rounded border-gray-300 text-indigo-600">
                                    </th>
                                    <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Prompt') }}</th>
                                    <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Topic') }}</th>
                                    <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Intent') }}</th>
                                    <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Tier') }}</th>
                                    <th class="px-5 py-3 text-right font-medium text-gray-500">{{ __('GPT runs') }}</th>
                                    <th class="px-5 py-3 text-right font-medium text-gray-500">{{ __('Doubao runs') }}</th>
                                    <th class="px-5 py-3 text-right font-medium text-gray-500">{{ __('DeepSeek runs') }}</th>
                                    <th class="px-5 py-3 text-right font-medium text-gray-500">{{ __('Brand mentions') }}</th>
                                    <th class="px-5 py-3 text-right font-medium text-gray-500">{{ __('Owned citations') }}</th>
                                    <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Actions') }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                @foreach ($stats['prompts'] as $prompt)
                                    <tr>
                                        <td class="px-3 py-3 align-top">
                                            <input type="checkbox" value="{{ $prompt['id'] }}" x-model="selected" @disabled($prompt['has_runs']) aria-label="{{ __('Select prompt') }}" class="rounded border-gray-300 text-indigo-600 disabled:opacity-50">
                                        </td>
                                        <td class="px-5 py-3">
                                            <a href="{{ route('dashboard.answers', ['brand' => $brand->id, 'prompt_id' => $prompt['id']]) }}" class="font-medium text-gray-900 hover:text-indigo-600">{{ $prompt['canonical_text'] }}</a>
                                            <span class="block text-xs text-gray-400">{{ $prompt['bank_version'] }} &middot; {{ __($prompt['language']) }}@if ($prompt['country']) &middot; {{ $prompt['country'] }}@endif @if ($prompt['is_branded']) &middot; {{ __('branded') }} @endif</span>
                                        </td>
                                        <td class="px-5 py-3 text-gray-500">{{ $prompt['topic'] ?? '—' }}</td>
                                        <td class="px-5 py-3 text-gray-500">{{ $prompt['intent_class'] ? __($prompt['intent_class']) : '—' }}</td>
                                        <td class="px-5 py-3 text-gray-500">{{ __($prompt['tier']) }}</td>
                                        <td class="px-5 py-3 text-right text-gray-900">{{ $prompt['runs']['gpt'] }}</td>
                                        <td class="px-5 py-3 text-right text-gray-900">{{ $prompt['runs']['doubao'] }}</td>
                                        <td class="px-5 py-3 text-right text-gray-900">{{ $prompt['runs']['deepseek'] }}</td>
                                        <td class="px-5 py-3 text-right text-gray-900">{{ $prompt['brand_mentions']['gpt'] }} / {{ $prompt['brand_mentions']['doubao'] }} / {{ $prompt['brand_mentions']['deepseek'] }}</td>
                                        <td class="px-5 py-3 text-right text-gray-900">{{ $prompt['owned_citations']['gpt'] }} / {{ $prompt['owned_citations']['doubao'] }} / {{ $prompt['owned_citations']['deepseek'] }}</td>
                                        <td class="px-5 py-3 align-top min-w-64">
                                            @if ($prompt['has_runs'])
                                                <p class="text-xs text-gray-400">{{ __(\App\Http\Controllers\PromptBankController::FROZEN_MESSAGE) }}</p>
                                            @else
                                                <details>
                                                    <summary class="cursor-pointer text-sm text-indigo-600 hover:text-indigo-800">{{ __('Edit') }}</summary>
                                                    <form method="POST" action="{{ route('dashboard.prompts.update', ['brand' => $brand->id, 'prompt' => $prompt['id']]) }}" class="mt-2 space-y-2">
                                                        @csrf
                                                        @method('PATCH')
                                                        <textarea name="text" rows="3" required maxlength="2000" class="block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm">{{ $prompt['canonical_text'] }}</textarea>
                                                        <div class="flex flex-wrap gap-2">
                                                            <label class="block text-xs text-gray-500">{{ __('Intent') }}
                                                                <select name="intent" class="mt-0.5 block rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm">
                                                                    <option value="">—</option>
                                                                    @foreach (\App\Services\GeoVis\PromptBank\PromptTemplateSet::INTENTS as $intent)
                                                                        <option value="{{ $intent }}" @selected($prompt['intent_class'] === $intent)>{{ __($intent) }}</option>
                                                                    @endforeach
                                                                </select>
                                                            </label>
                                                            <label class="block text-xs text-gray-500">{{ __('Tier') }}
                                                                <select name="tier" class="mt-0.5 block rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm">
                                                                    <option value="core" @selected($prompt['tier'] === 'core')>{{ __('core') }}</option>
                                                                    <option value="full" @selected($prompt['tier'] === 'full')>{{ __('full') }}</option>
                                                                </select>
                                                            </label>
                                                            <label class="block text-xs text-gray-500">{{ __('Language') }}
                                                                <select name="language" class="mt-0.5 block rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm">
                                                                    @foreach ($languages as $language)
                                                                        <option value="{{ $language }}" @selected($prompt['language'] === $language)>{{ __($language) }}</option>
                                                                    @endforeach
                                                                </select>
                                                            </label>
                                                            <label class="block text-xs text-gray-500">{{ __('Topic') }}
                                                                <select name="topic_id" class="mt-0.5 block rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm">
                                                                    <option value="">—</option>
                                                                    @foreach ($topics as $topic)
                                                                        <option value="{{ $topic->id }}" @selected((int) $prompt['topic_id'] === (int) $topic->id)>{{ $topic->name }}</option>
                                                                    @endforeach
                                                                </select>
                                                            </label>
                                                        </div>
                                                        <button type="submit" class="text-xs text-white bg-indigo-600 hover:bg-indigo-700 rounded px-2 py-1">{{ __('Save') }}</button>
                                                    </form>
                                                </details>
                                                <form method="POST" action="{{ route('dashboard.prompts.destroy', ['brand' => $brand->id, 'prompt' => $prompt['id']]) }}" onsubmit="return confirm(@js(__('Delete this prompt?')));" class="mt-2">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="text-sm text-red-600 hover:text-red-800">{{ __('Delete') }}</button>
                                                </form>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </section>

            {{-- Import & export --}}
            <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                    <h3 class="font-semibold text-gray-900">{{ __('Import & export') }}</h3>
                    <p class="text-sm text-gray-500 mt-1">{{ __('Import creates a NEW bank version and activates it — the current version is kept, and probing switches to the new version.') }}</p>
                </div>
                <div class="px-5 py-4 space-y-4">
                    <p><a href="{{ route('dashboard.prompts.export', ['brand' => $brand->id]) }}" class="text-sm text-indigo-600 hover:text-indigo-800">{{ __('Download the active bank as JSON') }}</a></p>
                    <form method="POST" action="{{ route('dashboard.prompts.import', ['brand' => $brand->id]) }}" enctype="multipart/form-data" class="space-y-3">
                        @csrf
                        <div>
                            <label for="import-file" class="block text-sm font-medium text-gray-700">{{ __('Bank file (JSON or CSV)') }}</label>
                            <input id="import-file" type="file" name="import_file" accept=".json,.csv" class="mt-1 block text-sm text-gray-700">
                            <p class="text-xs text-gray-500 mt-1">{{ __('JSON: the export format, or a plain list of prompt rows. CSV: header row text,topic,intent,tier,language[,country]. An uploaded file wins over pasted text below.') }}</p>
                        </div>
                        <div>
                            <label for="pasted-json" class="block text-sm font-medium text-gray-700">{{ __('Or paste JSON') }}</label>
                            <textarea id="pasted-json" name="pasted_json" rows="4" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 text-sm" placeholder='{{ __('[{"text": "What is the best air purifier under $300?", "intent": "comparison"}]') }}'>{{ old('pasted_json') }}</textarea>
                        </div>
                        <button type="submit" class="text-xs text-white bg-indigo-600 hover:bg-indigo-700 rounded px-2 py-1">{{ __('Import as a new version') }}</button>
                    </form>
                </div>
            </section>

        </div>
    </div>
</x-app-layout>
