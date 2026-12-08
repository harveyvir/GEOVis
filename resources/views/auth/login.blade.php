<x-guest-layout>
    <div class="auth-form-heading">
        <span class="auth-form-kicker">{{ __('YOUR NEXT INSIGHT STARTS HERE') }}</span>
        <h1>{{ __('Welcome back.') }}</h1>
        <p>{!! __('Sign in to see where your brand stands :break in the AI conversation.', ['break' => '<br class="hidden sm:block">']) !!}</p>
    </div>
    <x-auth-session-status class="mb-6" :status="session('status')" />
    <form method="POST" action="{{ route('login') }}" class="auth-login-form">
        @csrf
        <div>
            <label for="email" class="auth-label">{{ __('Work email') }}</label>
            <input id="email" class="auth-input @error('email') auth-input-invalid @enderror" type="email" name="email" value="{{ old('email') }}" placeholder="you@company.com" required autofocus autocomplete="username" @error('email') aria-invalid="true" aria-describedby="email-error" @enderror>
            <div id="email-error"><x-input-error :messages="$errors->get('email')" class="mt-2" /></div>
        </div>
        <div class="auth-password-field" x-data="{ showPassword: false }">
            <div class="auth-label-row">
                <label for="password" class="auth-label">{{ __('Password') }}</label>
                @if (Route::has('password.request'))
                    <a href="{{ route('password.request') }}">{{ __('Forgot password?') }}</a>
                @endif
            </div>
            <div class="auth-password-input">
                <input id="password" class="auth-input @error('password') auth-input-invalid @enderror" type="password" :type="showPassword ? 'text' : 'password'" name="password" placeholder="{{ __('Enter your password') }}" required autocomplete="current-password" @error('password') aria-invalid="true" aria-describedby="password-error" @enderror>
                <button type="button" class="auth-password-toggle" @click="showPassword = !showPassword" :aria-label="showPassword ? '{{ __('Hide password') }}' : '{{ __('Show password') }}'" :aria-pressed="showPassword.toString()" aria-label="{{ __('Show password') }}" aria-controls="password" x-cloak>
                    <svg x-show="!showPassword" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>
                    <svg x-show="showPassword" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m3 3 18 18M10.6 5.1 12 5c6.5 0 10 7 10 7a21 21 0 0 1-3.1 3.9M6.1 6.1A22 22 0 0 0 2 12s3.5 7 10 7a12 12 0 0 0 5.9-1.6M10 10a3 3 0 0 0 4 4"/></svg>
                </button>
            </div>
            <div id="password-error"><x-input-error :messages="$errors->get('password')" class="mt-2" /></div>
        </div>
        <label for="remember_me" class="auth-remember"><input id="remember_me" type="checkbox" name="remember" @checked(old('remember'))><span>{{ __('Keep me signed in') }}</span></label>
        <button type="submit" class="auth-submit">{{ __('Sign in to your workspace') }} <span aria-hidden="true">→</span></button>
    </form>
    @if (Route::has('register'))
        <p class="auth-register-link">{{ __('New to GEOVis?') }} <a href="{{ route('register') }}">{{ __('Create an account') }} <span aria-hidden="true">↗</span></a></p>
    @endif
    <div class="auth-form-note"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg><span>{{ __('Your next move, backed by AI visibility data.') }}</span></div>
</x-guest-layout>
