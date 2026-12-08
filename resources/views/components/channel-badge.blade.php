@props(['channel'])

@php
    $label = config("geovis.channels.{$channel}.label", ucfirst((string) ($channel ?? 'api')));
    $classes = $channel === 'web'
        ? 'bg-emerald-100 text-emerald-800'
        : 'bg-gray-100 text-gray-600';
@endphp
<span {{ $attributes->merge(['class' => "inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium {$classes}"]) }}>{{ __($label) }}</span>
