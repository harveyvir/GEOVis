@php
    $brandPanel = request()->routeIs('dashboard.answers.show') ? 'dashboard.answers' : request()->route()->getName();
    $brandFilters = request()->only(['assistant', 'channel', 'market']);
@endphp
<div class="border-t border-gray-100">
    <div class="max-w-7xl mx-auto px-4 py-3 sm:px-6 lg:px-8 flex items-center gap-3">
        <label for="nav-brand-switcher" class="text-sm font-medium text-gray-700">{{ __('Brand') }}</label>
        <select id="nav-brand-switcher" onchange="window.location.assign(this.value)" class="block w-full max-w-xs rounded-md border-gray-300 shadow-sm text-sm focus:border-indigo-500 focus:ring-indigo-500">
            @foreach ($navBrands as $option)
                <option value="{{ route($brandPanel, array_merge($brandFilters, ['brand' => $option->id])) }}" @selected($option->id === $navBrand->id)>{{ $option->name }}</option>
            @endforeach
        </select>
    </div>
</div>
