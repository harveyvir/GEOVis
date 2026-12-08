<div {{ $attributes->merge(['class' => 'inline-flex items-center gap-1']) }} role="group" aria-label="{{ __('Interface language') }}">
    @foreach (['en' => 'EN', 'zh_CN' => '中文'] as $locale => $label)
        <form method="POST" action="{{ route('locale.update') }}">
            @csrf
            <input type="hidden" name="locale" value="{{ $locale }}">
            <button
                type="submit"
                @if (app()->getLocale() === $locale) aria-current="true" @endif
                class="rounded-md px-2 py-1 text-xs font-medium transition {{ app()->getLocale() === $locale ? 'bg-gray-800 text-white' : 'text-gray-500 hover:bg-gray-100 hover:text-gray-800' }}"
            >{{ $label }}</button>
        </form>
    @endforeach
</div>
