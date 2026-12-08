{{-- Continue/retry + delete for one incomplete brand setup.
     Expects $brand and $state (BrandSetupService::state()). --}}
<div class="flex flex-wrap items-center gap-3">
    @if ($state['retry'])
        <form method="POST" action="{{ route('onboarding.retry-fetch', ['brand' => $brand->id]) }}">
            @csrf
            <button type="submit" class="text-sm text-white bg-indigo-600 hover:bg-indigo-700 rounded-md px-3 py-1.5">{{ __('Retry website fetch') }}</button>
        </form>
    @else
        <a href="{{ $state['continue_url'] }}" class="text-sm text-white bg-indigo-600 hover:bg-indigo-700 rounded-md px-3 py-1.5">{{ __('Continue setup') }}</a>
    @endif
    <form method="POST" action="{{ route('onboarding.destroy', ['brand' => $brand->id]) }}" onsubmit="return confirm(@js(__('Delete the incomplete setup for ":brand"? This removes the brand and its setup data.', ['brand' => $brand->name])));">
        @csrf
        @method('DELETE')
        <button type="submit" class="text-sm text-red-600 hover:text-red-800">{{ __('Delete') }}</button>
    </form>
</div>
