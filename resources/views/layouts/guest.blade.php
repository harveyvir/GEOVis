<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="theme-color" content="#173e36">
        <title>{{ request()->routeIs('login') ? __('Sign in') : __('Your workspace') }} · GEOVis</title>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="auth-page font-sans antialiased">
        <div class="auth-shell">
            <aside class="auth-story" aria-label="{{ __('About GEOVis') }}">
                <a href="{{ url('/') }}" class="auth-brand" aria-label="{{ __('GEOVis home') }}">
                    <x-application-logo class="h-10 w-10" />
                    <span>GEOVis<span class="auth-brand-dot">.</span></span>
                </a>
                <div class="auth-story-content">
                    <p class="auth-eyebrow"><span></span> {{ __('YOUR BRAND, THROUGH AI’S EYES') }}</p>
                    <h2>{!! __('Be part of<br>the answer') !!}<span>.</span></h2>
                    <p class="auth-story-description">{{ __('Discover where AI mentions your brand, who it recommends, and the sources shaping the conversation.') }}</p>
                    <div class="auth-preview">
                        <div class="auth-preview-heading">
                            <div><span class="auth-preview-icon" aria-hidden="true">↗</span> {{ __('Brand visibility') }}</div>
                            <span class="auth-sample-tag">{{ __('Sample data') }}</span>
                        </div>
                        <div class="auth-preview-score"><strong>68.4<span>%</span></strong><span class="auth-preview-change">{{ __('↗ :points pts', ['points' => '12.8']) }}</span></div>
                        <p class="auth-preview-caption">{{ __('Mentions across sampled AI answers') }}</p>
                        <svg class="auth-chart" viewBox="0 0 420 126" role="img" aria-label="{{ __('Illustrative visibility trend increasing over four weeks') }}">
                            <defs><linearGradient id="visibility-fill" x1="0" y1="0" x2="0" y2="1"><stop offset="0%" stop-color="#9ac99d" stop-opacity=".4"/><stop offset="100%" stop-color="#9ac99d" stop-opacity="0"/></linearGradient></defs>
                            <path d="M0 25H420M0 65H420M0 105H420" stroke="#e7ebe3" stroke-dasharray="4 5" />
                            <path d="M0 103C20 103 25 86 48 89S79 104 100 79S125 89 149 65S180 76 203 58S234 65 255 41S288 57 310 32S343 38 366 19S396 27 420 9V126H0Z" fill="url(#visibility-fill)"/>
                            <path d="M0 103C20 103 25 86 48 89S79 104 100 79S125 89 149 65S180 76 203 58S234 65 255 41S288 57 310 32S343 38 366 19S396 27 420 9" fill="none" stroke="#3e7960" stroke-width="3" stroke-linecap="round"/>
                        </svg>
                        <div class="auth-chart-labels">@foreach ([1, 2, 3, 4] as $week)<span>{{ __('Week :number', ['number' => $week]) }}</span>@endforeach</div>
                        <div class="auth-preview-metrics"><div><span>{{ __('Share of Model') }}</span><strong>24.6<small>%</small></strong></div><div><span>{{ __('Citation rate') }}</span><strong>18.2<small>%</small></strong></div><div><span>{{ __('Tracked prompts') }}</span><strong>150</strong></div></div>
                    </div>
                    <div class="auth-provider-list" aria-label="{{ __('Supported API integrations') }}"><span>GPT</span><i></i><span>DeepSeek</span><i></i><span>{{ __('Doubao · Ark API') }}</span></div>
                </div>
                <p class="auth-story-footer">{{ __('A clearer view. A stronger brand.') }}</p>
            </aside>
            <main class="auth-main">
                <div class="auth-topline"><span>{{ __('AI visibility intelligence') }}</span><div class="flex items-center gap-4"><x-locale-switcher /><a href="{{ url('/') }}">{{ __('Back to home') }} <span aria-hidden="true">↗</span></a></div></div>
                <div class="auth-form-wrap">{{ $slot }}</div>
                <footer class="auth-footer"><span>© {{ date('Y') }} GEOVis</span><span>{{ __('Domestic + global. Side by side.') }}</span></footer>
            </main>
        </div>
    </body>
</html>
