<section id="schedules" class="bg-white shadow-sm rounded-lg overflow-hidden">
    <div class="px-5 py-4 border-b border-gray-100">
        <h3 class="font-semibold text-gray-900">{{ __('Scheduled collection') }} · {{ $brand->name }}</h3>
        <p class="text-sm text-gray-500 mt-1">{{ __('No collection runs automatically until you create a schedule. Each schedule keeps its selected bank version.') }}</p>
        <p class="text-xs text-gray-500 mt-1">{{ __('API collection only. Keep GEOVis running at the scheduled time. Doubao web remains a manual collection.') }}</p>
    </div>
    <form method="POST" action="{{ route('dashboard.schedules.store', $brand) }}" class="px-5 py-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4" x-data="{ frequency: 'daily' }">
        @csrf
        <div>
            <x-input-label for="schedule-bank" :value="__('Prompt bank')" />
            <select id="schedule-bank" name="bank_version" class="mt-1 block w-full rounded-md border-gray-300 text-sm" required>
                @foreach ($promptBanks as $bank)
                    <option value="{{ $bank->bank_version }}" @selected($bank->bank_version === $brand->active_bank_version)>{{ $bank->bank_version }} · {{ __(':count prompts', ['count' => $bank->prompt_count]) }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <x-input-label for="schedule-assistant" :value="__('Assistant')" />
            <select id="schedule-assistant" name="assistant" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                @foreach ($assistants as $assistant)
                    <option value="{{ $assistant }}">{{ $assistant === 'doubao' ? __('Doubao · Ark API') : config("geovis.assistants.$assistant.label") }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <x-input-label for="schedule-scope" :value="__('Prompt scope')" />
            <select id="schedule-scope" name="scope" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                <option value="core">{{ __('Core prompts only') }}</option>
                <option value="full">{{ __('All prompts in this bank') }}</option>
            </select>
        </div>
        <div>
            <x-input-label for="schedule-repeats" :value="__('Answers per prompt')" />
            <x-text-input id="schedule-repeats" name="repeats" type="number" min="1" max="10" value="1" required class="mt-1 block w-full" />
        </div>
        <div>
            <x-input-label for="schedule-frequency" :value="__('Frequency')" />
            <select id="schedule-frequency" name="frequency" x-model="frequency" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                <option value="daily">{{ __('Every day') }}</option>
                <option value="weekly">{{ __('Every week') }}</option>
            </select>
        </div>
        <div x-show="frequency === 'weekly'" x-cloak>
            <x-input-label for="schedule-weekday" :value="__('Day of week')" />
            <select id="schedule-weekday" name="weekday" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                @foreach (['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'] as $day)
                    <option value="{{ $loop->index }}">{{ __($day) }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <x-input-label for="schedule-time" :value="__('Time')" />
            <x-text-input id="schedule-time" name="time" type="time" value="09:00" required class="mt-1 block w-full" />
        </div>
        <div>
            <x-input-label for="schedule-timezone" :value="__('Time zone')" />
            <select id="schedule-timezone" name="timezone" x-init="$el.value = Array.from($el.options).some(o => o.value === Intl.DateTimeFormat().resolvedOptions().timeZone) ? Intl.DateTimeFormat().resolvedOptions().timeZone : 'Asia/Shanghai'" class="mt-1 block w-full rounded-md border-gray-300 text-sm">
                @foreach (timezone_identifiers_list() as $zone)
                    <option value="{{ $zone }}" @selected($zone === 'Asia/Shanghai')>{{ $zone }}</option>
                @endforeach
            </select>
        </div>
        <div class="sm:col-span-2 lg:col-span-4"><x-primary-button :disabled="$promptBanks->isEmpty()">{{ __('Create schedule') }}</x-primary-button></div>
    </form>
    <div class="divide-y divide-gray-100 border-t border-gray-100">
        @forelse ($probeSchedules as $schedule)
            <div class="px-5 py-4 flex flex-wrap items-start justify-between gap-3">
                <div class="text-sm text-gray-700 min-w-0">
                    <p class="font-medium">{{ config("geovis.assistants.$schedule->assistant.label") }} · {{ $schedule->bank_version }} · {{ $schedule->scope === 'core' ? __('Core prompts only') : __('All prompts in this bank') }} · {{ __(':count answers per prompt', ['count' => $schedule->repeats]) }}</p>
                    <p>{{ $schedule->frequency === 'daily' ? __('Every day') : __('Every week') }} @if ($schedule->frequency === 'weekly') · {{ __(['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'][$schedule->weekday]) }} @endif · {{ $schedule->time }} · {{ $schedule->timezone }}</p>
                    <p>{{ $schedule->enabled ? __('Next run') . ': ' . $schedule->next_run_at->setTimezone($schedule->timezone)->format('Y-m-d H:i') : __('Paused') }}</p>
                    @if ($schedule->last_run_at)<p>{{ __('Last dispatch attempt') }}: {{ $schedule->last_run_at->setTimezone($schedule->timezone)->format('Y-m-d H:i') }}</p>@endif
                    @if ($schedule->last_error)<p class="text-red-700 break-words">{{ $schedule->last_error }}</p>@endif
                </div>
                <div class="flex gap-3">
                    <form method="POST" action="{{ route('dashboard.schedules.toggle', [$brand, $schedule]) }}">@csrf @method('PATCH')<button class="text-sm text-indigo-600">{{ $schedule->enabled ? __('Pause') : __('Resume') }}</button></form>
                    <form method="POST" action="{{ route('dashboard.schedules.destroy', [$brand, $schedule]) }}">@csrf @method('DELETE')<button class="text-sm text-red-600">{{ __('Delete') }}</button></form>
                </div>
            </div>
        @empty
            <p class="px-5 py-4 text-sm text-gray-500">{{ __('No schedules for this brand.') }}</p>
        @endforelse
    </div>
</section>
