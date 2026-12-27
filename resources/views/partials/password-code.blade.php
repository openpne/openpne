{{-- The code, on the one page that shows it. Expects $code and $loginId. --}}
@vite('resources/js/shown-once-classic.ts')
<div data-shown-once>
    <p class="error"><strong>{{ __('Write this down on paper now. It is shown only this once.') }}</strong></p>
    @if ($loginId !== null)
        <p>{{ __('Login ID') }}: <strong>{{ $loginId }}</strong></p>
    @endif
    <p>{{ __('Password reset code') }}: <strong style="font-size: 150%"><code>{{ $code }}</code></strong></p>
    <p>{{ __('If you forget your password, this code lets you set a new one. Keep it to yourself: whoever has it can sign in as you.') }}</p>
</div>
