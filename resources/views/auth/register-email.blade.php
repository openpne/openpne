@extends('layouts.classic')

@section('title', __('Register'))

@section('content')
    {{-- Enter an address, a registration link is mailed. The "sent" confirmation is a separate
         screen (register.sent). --}}
    <x-classic.parts id="requestRegisterURL" name="form" :title="__('Register')">
        @include('auth._register-with', ['external' => ['account' => null, 'providers' => $providers ?? []], 'or' => \App\Auth\External\ExternalSignInOnly::inForce() ? __('Or get a registration link by email:') : __('Or register with a password:')])
        {{-- autocomplete: else Back shows the captcha's box ticked with nothing solved. --}}
        <form method="POST" action="{{ $action }}" autocomplete="off">
            @csrf
            {{-- Honeypot: off-screen and not announced, so a person never fills it; a bot that
                 does has its submit silently dropped (SpamTrap). --}}
            <div aria-hidden="true" style="position:absolute; left:-9999px;">
                <input type="text" name="{{ $honeypot }}" value="" tabindex="-1" autocomplete="off">
            </div>
            <div class="block">{{ __('Please input your e-mail address. A registration link for :app will be sent to it.', ['app' => sns_name()]) }}</div>
            <table>
                <tr>
                    <th><label for="register_email">{{ __('Mail Address') }}</label></th>
                    <td><input type="email" id="register_email" name="email" value="{{ old('email') }}"
                               class="input_text" autocomplete="email" autofocus required>
                        @error('email')<p class="error" role="alert">{{ $message }}</p>@enderror</td>
                </tr>
            </table>
            @if ($captcha ?? false)
                {{-- ALTCHA proof-of-work. The widget submits its solution as the `altcha` field. --}}
                @vite('resources/js/altcha.ts')
                <altcha-widget challenge="{{ $challengeUrl }}" name="altcha"></altcha-widget>
                @error('altcha')<p class="error" role="alert">{{ $message }}</p>@enderror
            @endif
            <div class="operation">
                <ul class="moreInfo button">
                    <li><input type="submit" class="input_submit" value="{{ __('Send') }}"></li>
                </ul>
            </div>
        </form>
        <p class="loginLink"><a href="{{ route('login') }}">{{ __('Back to login') }}</a></p>
    </x-classic.parts>
@endsection
