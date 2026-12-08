<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <div>
                <h2 class="font-semibold text-xl text-gray-800">{{ __('Brands') }}</h2>
                <p class="text-sm text-gray-500 mt-1">{{ __('Add a brand, continue setup, or manage an existing brand.') }}</p>
            </div>
            <a href="{{ route('brands.create') }}" class="inline-flex items-center px-4 py-2 bg-gray-800 rounded-md font-semibold text-xs text-white uppercase tracking-widest hover:bg-gray-700">{{ __('Add brand') }}</a>
        </div>
    </x-slot>

    <div class="py-8">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
            @if (session('status'))
                <p role="status" class="bg-green-50 border border-green-200 text-green-800 text-sm rounded-lg px-4 py-3">{{ session('status') }}</p>
            @endif
            @if (session('setup_error'))
                <p role="alert" class="bg-red-50 border border-red-200 text-red-800 text-sm rounded-lg px-4 py-3">{{ session('setup_error') }}</p>
            @endif
            <div class="bg-white shadow-sm rounded-lg overflow-hidden">
                @if ($brands->isEmpty())
                    <div class="p-8 text-center">
                        <h3 class="font-semibold text-gray-900">{{ __('No brands yet') }}</h3>
                        <p class="mt-2 text-sm text-gray-500">{{ __('Add your first brand to review topics, customize prompts, and start monitoring.') }}</p>
                        <a href="{{ route('brands.create') }}" class="inline-block mt-4 text-indigo-600 hover:text-indigo-800">{{ __('Add brand') }} &rarr;</a>
                    </div>
                @else
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50">
                                <tr>
                                    @foreach (['Brand', 'Status', 'Prompt bank', 'Actions'] as $heading)
                                        <th class="px-6 py-3 text-left font-medium text-gray-500">{{ __($heading) }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                @foreach ($brands as $brand)
                                    @php($state = $setupStates[$brand->id])
                                    <tr>
                                        <td class="px-6 py-4">
                                            <a href="{{ route('brands.edit', $brand) }}" class="font-medium text-gray-900 hover:text-indigo-600">{{ $brand->name }}</a>
                                            <p class="mt-1 text-gray-500">{{ $brand->website_url ?: __('No website') }}</p>
                                            <p class="mt-1 text-xs text-gray-400">{{ __($brand->language) }}</p>
                                        </td>
                                        <td class="px-6 py-4">
                                            @if ($state)
                                                <span class="text-amber-700">{{ __('Setup incomplete') }}</span>
                                                <p class="mt-1 text-xs text-gray-500">{{ $state['step_label'] }}</p>
                                            @else
                                                <span class="text-green-700">{{ __('Ready') }}</span>
                                            @endif
                                        </td>
                                        <td class="px-6 py-4 text-gray-500">
                                            <p>{{ __('Bank :version', ['version' => $brand->active_bank_version ?? __('not activated')]) }}</p>
                                            <p class="mt-1">{{ __(':count prompts', ['count' => $brand->prompts_count]) }} · {{ __(':count topics', ['count' => $brand->topics_count]) }}</p>
                                        </td>
                                        <td class="px-6 py-4">
                                            <div class="flex flex-wrap items-center gap-3">
                                                @if ($state && $state['retry'])
                                                    <form method="POST" action="{{ route('onboarding.retry-fetch', $brand) }}">
                                                        @csrf
                                                        <button type="submit" class="text-indigo-600 hover:text-indigo-800">{{ __('Retry website fetch') }}</button>
                                                    </form>
                                                @elseif ($state)
                                                    <a href="{{ $state['continue_url'] }}" class="text-indigo-600 hover:text-indigo-800">{{ __('Continue setup') }}</a>
                                                @else
                                                    <a href="{{ route('dashboard', ['brand' => $brand->id]) }}" class="text-indigo-600 hover:text-indigo-800">{{ __('Dashboard') }}</a>
                                                @endif
                                                <a href="{{ route('brands.edit', $brand) }}" class="text-indigo-600 hover:text-indigo-800">{{ __('Manage') }}</a>
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="px-6 py-4">{{ $brands->links() }}</div>
                @endif
            </div>
        </div>
    </div>
</x-app-layout>
