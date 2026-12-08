<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                    {{ __('Accounts') }}
                </h2>
                <p class="text-sm text-gray-500 mt-1">
                    {!! __('Collection health — can we collect right now? Statuses come only from the last run\'s outcome, never from age, because panel cadence varies. A challenged session is resolved in the browser. Provider tokens are set in :env or saved below (environment wins).', ['env' => '<code>.env</code>']) !!}
                </p>
            </div>
            <a href="{{ route('dashboard') }}" class="text-sm text-indigo-600 hover:text-indigo-800">&larr; {{ __('Overview') }}</a>
        </div>
    </x-slot>

    @php
        $pill = static fn (string $status): array => match ($status) {
            'healthy' => ['Healthy', 'bg-emerald-100 text-emerald-800'],
            'needs_attention' => ['Needs attention', 'bg-amber-100 text-amber-800'],
            'degraded' => ['Degraded', 'bg-amber-100 text-amber-800'],
            'never_run' => ['Never run', 'bg-gray-100 text-gray-600'],
            'running' => ['Running', 'bg-sky-100 text-sky-800'],
            default => [ucfirst(str_replace('_', ' ', $status)), 'bg-gray-100 text-gray-600'],
        };

        $sourcePill = static fn (string $source): array => match ($source) {
            'environment' => ['Environment', 'bg-sky-100 text-sky-800'],
            'app' => ['Saved in app', 'bg-emerald-100 text-emerald-800'],
            'default' => ['Default', 'bg-gray-100 text-gray-600'],
            'not_set' => ['Not set', 'bg-gray-100 text-gray-600'],
            default => [ucfirst(str_replace('_', ' ', $source)), 'bg-gray-100 text-gray-600'],
        };
    @endphp

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-8">

            @if (session('status'))
                <div class="bg-green-50 border border-green-200 text-green-800 text-sm rounded-lg px-4 py-3">{{ session('status') }}</div>
            @endif
            @if (session('agent_status'))
                <div class="bg-green-50 border border-green-200 text-green-800 text-sm rounded-lg px-4 py-3">{{ session('agent_status') }}</div>
            @endif
            @if (session('agent_error'))
                <div class="bg-red-50 border border-red-200 text-red-800 text-sm rounded-lg px-4 py-3">{{ session('agent_error') }}</div>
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

            {{-- Web collection agent --}}
            <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                    <h3 class="font-semibold text-gray-900">{{ __('Web collection agent') }}</h3>
                    <p class="text-sm text-gray-500 mt-1">{{ __('The long-running helper on this machine that runs the Doubao web collector. One collection run collects, extracts, and imports — start it here instead of running the tools by hand.') }}</p>
                </div>
                <div class="px-5 py-4">
                    <div class="flex flex-wrap items-center gap-3">
                        @if ($agent['online'])
                            <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium bg-emerald-100 text-emerald-800">{{ __('Online') }}</span>
                            @if ($agent['version'])
                                <span class="text-sm text-gray-500">{{ $agent['version'] }}</span>
                            @endif
                        @else
                            <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium bg-gray-100 text-gray-600">{{ __('Offline') }}</span>
                        @endif
                        @if ($agent['current_job'])
                            <span class="text-sm text-gray-700">{{ __('Collection running: :account — :done of :total prompts.', ['account' => $agent['current_job']['account_id'] ?? __('unknown account'), 'done' => $agent['current_job']['prompts_done'] ?? 0, 'total' => $agent['current_job']['prompts_total'] ?? '?']) }}</span>
                        @endif
                    </div>
                    @if (! $agent['online'])
                        <p class="text-sm text-gray-700 mt-3">{{ $agent['reason'] }}</p>
                    @endif
                    <form method="POST" action="{{ route('dashboard.accounts.agent.run') }}" class="mt-4 flex flex-wrap items-end gap-3">
                        @csrf
                        <div>
                            <label for="agent-brand" class="block text-xs font-medium text-gray-500">{{ __('Brand') }}</label>
                            <select id="agent-brand" name="brand_id" @disabled(! $agent['online'] || $agent['current_job']) class="mt-1 rounded-md border-gray-300 shadow-sm text-sm focus:border-indigo-500 focus:ring-indigo-500 disabled:bg-gray-100">
                                @foreach ($brands as $brandOption)
                                    <option value="{{ $brandOption->id }}" @selected($brandOption->id == old('brand_id', session('dashboard.brand_id')))>{{ $brandOption->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="agent-account" class="block text-xs font-medium text-gray-500">{{ __('Account') }}</label>
                            <select id="agent-account" name="account_id" @disabled(! $agent['online'] || $agent['current_job']) class="mt-1 rounded-md border-gray-300 shadow-sm text-sm focus:border-indigo-500 focus:ring-indigo-500 disabled:bg-gray-100">
                                @foreach ($agentAccounts as $accountId)
                                    <option value="{{ $accountId }}">{{ $accountId }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="agent-limit" class="block text-xs font-medium text-gray-500">{{ __('Prompts') }}</label>
                            <input id="agent-limit" name="limit" type="number" min="1" max="50" value="3" @disabled(! $agent['online'] || $agent['current_job']) class="mt-1 w-20 rounded-md border-gray-300 shadow-sm text-sm focus:border-indigo-500 focus:ring-indigo-500 disabled:bg-gray-100">
                        </div>
                        <button type="submit" @disabled(! $agent['online'] || $agent['current_job']) class="rounded-md bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:bg-gray-300 disabled:text-gray-500">{{ __('Run now') }}</button>
                        @if ($agent['current_job'])
                            <span class="text-sm text-gray-500">{{ __('A collection is already running — wait for it to finish.') }}</span>
                        @endif
                    </form>
                </div>
            </section>

            {{-- Doubao web accounts --}}
            <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                    <h3 class="font-semibold text-gray-900">{{ __('Doubao web accounts') }} <x-channel-badge :channel="'web'" class="ml-1" /></h3>
                    <p class="text-sm text-gray-500 mt-1">{{ __('One row per Chrome profile (one per CDP port). Connect Doubao opens the browser for an account — log in there once and the session status updates on its own. Runs started from this page record one failed run per prompt when collection fails, with the reason. Runs started by hand from the command line leave no failed run behind — the collector stops before recording an observation — so those show up as a stale last run, not as a failure.') }}</p>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Account') }}</th>
                                <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Status') }}</th>
                                <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Session') }}</th>
                                <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Last run') }}</th>
                                <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Last outcome') }}</th>
                                <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Panel state') }}</th>
                                <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Brand') }}</th>
                                <th class="px-5 py-3 text-right font-medium text-gray-500">{{ __('Runs last 7 days') }}</th>
                                <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Reason') }}</th>
                                <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Actions') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach ($doubao as $row)
                                @php [$label, $classes] = $pill($row['status']); @endphp
                                <tr>
                                    <td class="px-5 py-3 font-medium text-gray-900">{{ $row['account'] }}</td>
                                    <td class="px-5 py-3"><span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium {{ $classes }}">{{ __($label) }}</span></td>
                                    <td class="px-5 py-3 text-gray-500">
                                        @if ($row['configured'])
                                            <span data-session-cell="{{ $row['account'] }}"><span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium bg-gray-100 text-gray-600">{{ __('Unknown') }}</span></span>
                                        @else
                                            —
                                        @endif
                                    </td>
                                    <td class="px-5 py-3 text-gray-500">@if ($row['last_run_at']) {{ $row['last_run_at']->toDateTimeString() }} <span class="text-gray-400">({{ $row['last_run_at']->diffForHumans() }})</span> @else — @endif</td>
                                    <td class="px-5 py-3 text-gray-500">{{ __($row['last_outcome'] ?? '—') }}</td>
                                    <td class="px-5 py-3 text-gray-500">{{ __($row['capture_state'] ?? '—') }}</td>
                                    <td class="px-5 py-3 text-gray-500">{{ $row['brand'] ?? '—' }}</td>
                                    <td class="px-5 py-3 text-right text-gray-900">{!! __(':completed completed &middot; :failed failed', ['completed' => $row['completed_7d'], 'failed' => $row['failed_7d']]) !!}</td>
                                    <td class="px-5 py-3 text-gray-500">{{ $row['reason'] ?? '—' }}</td>
                                    <td class="px-5 py-3 text-gray-500">
                                        @if ($row['configured'])
                                            <div class="flex flex-wrap gap-2">
                                                <form method="POST" action="{{ route('dashboard.accounts.open-browser', ['account' => $row['account']]) }}" data-connect-form="{{ $row['account'] }}" class="inline">
                                                    @csrf
                                                    <button type="submit" @disabled(! $agent['online']) class="rounded-md bg-indigo-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-indigo-700 disabled:bg-gray-300 disabled:text-gray-500">{{ $row['login_failed'] ? __('Open browser to continue') : __('Connect Doubao') }}</button>
                                                </form>
                                                @if ($brands->isNotEmpty())
                                                    <form method="POST" action="{{ route('dashboard.accounts.agent.run') }}" class="inline">
                                                        @csrf
                                                        <input type="hidden" name="brand_id" value="{{ $row['brand_id'] ?? $brands->first()->id }}">
                                                        <input type="hidden" name="account_id" value="{{ $row['account'] }}">
                                                        <input type="hidden" name="limit" value="3">
                                                        <button type="submit" @disabled(! $agent['online'] || $agent['current_job']) class="rounded-md border border-indigo-600 px-3 py-1.5 text-xs font-medium text-indigo-700 hover:bg-indigo-50 disabled:border-gray-300 disabled:text-gray-500">{{ __('Run again') }}</button>
                                                    </form>
                                                @endif
                                            </div>
                                        @else
                                            —
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            {{-- Douyin session --}}
            <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                    <h3 class="font-semibold text-gray-900">{{ __('Douyin session') }}</h3>
                    <p class="text-sm text-gray-500 mt-1">{!! __('One session for the citation enricher (CDP port :port when attached to a logged-in Chrome; anonymous headless by default). A good capture reports state :state — that is the healthy state here, not a problem.', ['port' => e($douyin['cdp_port'] ?? '—'), 'state' => '<code>partial</code>']) !!}</p>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Session') }}</th>
                                <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Status') }}</th>
                                <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Last snapshot') }}</th>
                                <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Last state') }}</th>
                                <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Latest state per video (7 days)') }}</th>
                                <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Reason') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @php [$label, $classes] = $pill($douyin['status']); @endphp
                            <tr>
                                <td class="px-5 py-3 font-medium text-gray-900">{{ __('Douyin') }}</td>
                                <td class="px-5 py-3"><span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium {{ $classes }}">{{ __($label) }}</span></td>
                                <td class="px-5 py-3 text-gray-500">@if ($douyin['last_snapshot_at']) {{ $douyin['last_snapshot_at']->toDateTimeString() }} <span class="text-gray-400">({{ $douyin['last_snapshot_at']->diffForHumans() }})</span> @else — @endif</td>
                                <td class="px-5 py-3 text-gray-500">{{ __($douyin['last_state'] ?? '—') }}</td>
                                <td class="px-5 py-3 text-gray-500">
                                    @if (empty($douyin['state_counts_7d'])) — @else {{ collect($douyin['state_counts_7d'])->map(fn ($n, $state) => __(':state: :count', ['state' => __($state ?? 'unknown'), 'count' => $n]))->join(', ') }} @endif
                                </td>
                                <td class="px-5 py-3 text-gray-500">{{ $douyin['reason'] ?? '—' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            {{-- API channels --}}
            <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                    <h3 class="font-semibold text-gray-900">{{ __('API channels') }}</h3>
                    <p class="text-sm text-gray-500 mt-1">{!! __('Backend probing per assistant, keyed from :env or the saved tokens below (environment wins). A failure here is a key, quota, or provider problem — not a session.', ['env' => '<code>.env</code>']) !!}</p>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Assistant') }}</th>
                                <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Channel') }}</th>
                                <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Status') }}</th>
                                <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Last probe') }}</th>
                                <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Last outcome') }}</th>
                                <th class="px-5 py-3 text-left font-medium text-gray-500">{{ __('Last error') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach ($api as $row)
                                @php [$label, $classes] = $pill($row['status']); @endphp
                                <tr>
                                    <td class="px-5 py-3 font-medium text-gray-900">{{ __($row['label']) }}</td>
                                    <td class="px-5 py-3"><x-channel-badge :channel="'api'" /></td>
                                    <td class="px-5 py-3"><span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium {{ $classes }}">{{ __($label) }}</span></td>
                                    <td class="px-5 py-3 text-gray-500">@if ($row['last_run_at']) {{ $row['last_run_at']->toDateTimeString() }} <span class="text-gray-400">({{ $row['last_run_at']->diffForHumans() }})</span> @else — @endif</td>
                                    <td class="px-5 py-3 text-gray-500">{{ __($row['last_outcome'] ?? '—') }}</td>
                                    <td class="px-5 py-3 text-gray-500">{{ $row['error'] ?? '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>

            {{-- Provider tokens --}}
            <section class="bg-white shadow-sm rounded-lg overflow-hidden">
                <div class="px-5 pt-4 pb-3 border-b border-gray-100">
                    <h3 class="font-semibold text-gray-900">{{ __('Provider tokens') }}</h3>
                    <p class="text-sm text-gray-500 mt-1">{!! __('API keys and model ids for live probing, saved here instead of editing :env. Environment always wins: a field set in :env ignores anything saved here until the env var is removed. Saved values are encrypted at rest and never shown back — a key field left blank keeps the saved key.', ['env' => '<code>.env</code>']) !!}</p>
                </div>
                <form method="POST" action="{{ route('dashboard.accounts.tokens.store') }}" class="px-5 py-4 space-y-6">
                    @csrf
                    @foreach ($tokens as $row)
                        @php [$keyLabel, $keyClasses] = $sourcePill($row['key_source']); [$modelLabel, $modelClasses] = $sourcePill($row['model_source']); @endphp
                        <div class="border-b border-gray-100 pb-5 last:border-0 last:pb-0">
                            <h4 class="font-medium text-gray-900">{{ __($row['label']) }}</h4>
                            <div class="mt-3 grid gap-4 md:grid-cols-2">
                                <div>
                                    <label for="token-{{ $row['provider'] }}-key" class="block text-sm font-medium text-gray-700">{{ __('API key') }}</label>
                                    <input type="password" id="token-{{ $row['provider'] }}-key" name="tokens[{{ $row['provider'] }}][api_key]" value="" autocomplete="new-password" placeholder="{{ __('Leave blank to keep the saved key') }}" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm">
                                    <p class="mt-1 text-xs text-gray-500">
                                        <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium {{ $keyClasses }}">{{ __($keyLabel) }}</span>
                                        @if ($row['key_source'] === 'environment')
                                            {{ __('Set via environment — a saved key here is ignored until the env var is removed.') }}
                                        @elseif ($row['key_source'] === 'app')
                                            {{ __('Saved in this app — leave blank to keep it, or tick Clear to remove it.') }}
                                        @else
                                            {!! __('Not set anywhere — live probing for this provider will fail until a key is saved here or in :env.', ['env' => '<code>.env</code>']) !!}
                                        @endif
                                    </p>
                                    @if ($row['key_stored'])
                                        <label class="mt-2 flex items-center gap-2 text-sm text-gray-600">
                                            <input type="checkbox" name="tokens[{{ $row['provider'] }}][clear_api_key]" value="1" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500">
                                            {{ __('Clear the saved key') }}
                                        </label>
                                    @endif
                                </div>
                                <div>
                                    <label for="token-{{ $row['provider'] }}-model" class="block text-sm font-medium text-gray-700">{{ __('Model') }}</label>
                                    <input type="text" id="token-{{ $row['provider'] }}-model" name="tokens[{{ $row['provider'] }}][model]" value="{{ $row['model'] }}" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500 sm:text-sm">
                                    <p class="mt-1 text-xs text-gray-500">
                                        <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium {{ $modelClasses }}">{{ __($modelLabel) }}</span>
                                        @if ($row['model_source'] === 'environment')
                                            {{ __('Set via environment — edits here are ignored until the env var is removed.') }}
                                        @elseif ($row['model_source'] === 'app')
                                            {{ __('Saved in this app.') }}
                                        @elseif ($row['model_source'] === 'default')
                                            {{ __('Using the built-in default — save a different model to override it.') }}
                                        @else
                                            {{ __('No model set — live probing needs a model id.') }}
                                        @endif
                                    </p>
                                </div>
                            </div>
                        </div>
                    @endforeach
                    <div>
                        <button type="submit" class="inline-flex items-center px-4 py-2 bg-indigo-600 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-indigo-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2">{{ __('Save tokens') }}</button>
                    </div>
                </form>
            </section>

        </div>
    </div>

    @push('scripts')
        @vite(['resources/js/dashboard.js'])
    @endpush
</x-app-layout>
