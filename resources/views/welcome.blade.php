<x-guest-layout>
    <div class="auth-form-heading">
        <span class="auth-form-kicker">{{ __('AI VISIBILITY, WITH CONTEXT') }}</span>
        <h1>{{ __('Your brand.') }}<br>{{ __('A clearer picture.') }}</h1>
        <p>{{ __('Turn AI answers into brand intelligence. Build a prompt bank, compare competitors, and trace the sources behind every mention.') }}</p>
    </div>
    <div class="auth-welcome-features">
        <p><span aria-hidden="true">01</span> {{ __('Discover what AI says about you') }}</p>
        <p><span aria-hidden="true">02</span> {{ __('See where competitors stand') }}</p>
        <p><span aria-hidden="true">03</span> {{ __('Find the sources shaping visibility') }}</p>
    </div>
    <a href="{{ route('login') }}" class="auth-submit">{{ __('Sign in to your workspace') }} <span aria-hidden="true">→</span></a>
    @if (Route::has('register'))
        <p class="auth-register-link">{{ __('Getting started?') }} <a href="{{ route('register') }}">{{ __('Create an account') }} <span aria-hidden="true">↗</span></a></p>
    @endif
</x-guest-layout>
