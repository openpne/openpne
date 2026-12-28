{{-- The login form with its ALTCHA / registration / error behavior. Shared by the fixed login
     page and the loginForm gadget.

     OpenPNE 3 draws this with no parts frame at all: a bare div per auth mode
     (`#MailAddressLogin.loginForm`), no heading, the skin styling its cells, inputs and
     .password_query through the class. The frame this once added read as a foreign box next to
     every other OpenPNE 3 screen, so the bare div is what renders — id included, since it is the
     seam a site's own CSS reaches. --}}
{{-- A site's own page may include this without them. --}}
@php
    $mail ??= \App\Support\SiteMail::enabled();
    $loginId ??= false;
@endphp
<div id="MailAddressLogin" class="loginForm">
    @if (\App\Auth\External\ExternalSignInOnly::inForce())
        @foreach ($providers ?? [] as $provider)
            <p class="externalLogin"><a href="{{ route('login.with', ['provider' => $provider['key']]) }}">{{ __('Sign in with :name', ['name' => $provider['name']]) }}</a></p>
        @endforeach
    @else
        <form method="POST" action="{{ route('login') }}">
            @csrf
            <table>
                <tr>
                    <th><label for="authMailAddress_mail_address">{{ $loginId ? __('Email or login ID') : __('Mail Address') }}</label></th>
                    <td><input type="{{ $loginId ? 'text' : 'email' }}" id="authMailAddress_mail_address" name="email" value="{{ old('email') }}"
                               autocomplete="{{ $loginId ? 'username' : 'email' }}" @if ($loginId) autocapitalize="none" spellcheck="false" @endif autofocus required></td>
                </tr>
                <tr>
                    <th><label for="authMailAddress_password">{{ __('Password') }}</label></th>
                    <td><input type="password" id="authMailAddress_password" name="password"
                               autocomplete="current-password" required></td>
                </tr>
                <tr>
                    <td colspan="2">
                        {{-- Fortify flashes the failed-login message on the email key. --}}
                        @error('email')<p class="error" role="alert">{{ $message }}</p>@enderror
                        @if ($captchaRequired ?? false)
                            {{-- Shown after repeated failures from this IP (ALTCHA proof-of-work). --}}
                            <altcha-widget challenge="{{ $challengeUrl }}" name="altcha"></altcha-widget>
                            @error('altcha')<p class="error" role="alert">{{ $message }}</p>@enderror
                        @endif
                        <p class="password_query">
                            <a href="{{ $mail ? route('password.request') : route('password_help') }}">{{ __('Can not access your account?') }}</a>
                        </p>
                        <input type="submit" class="input_submit" value="{{ __('Login') }}">
                        {{-- Hidden until the lane below confirms WebAuthn support. --}}
                        <button type="button" class="input_submit"
                                data-passkey-login
                                data-options-url="{{ route('passkey.login-options') }}"
                                data-submit-url="{{ route('passkey.login') }}"
                                data-messages="{{ json_encode([
                                    'The passkey prompt was cancelled.' => __('The passkey prompt was cancelled.'),
                                    'This browser does not support passkeys.' => __('This browser does not support passkeys.'),
                                    'Too many attempts. Please wait a moment and try again.' => __('Too many attempts. Please wait a moment and try again.'),
                                    'The passkey could not be used. Please try again.' => __('The passkey could not be used. Please try again.'),
                                ]) }}"
                                hidden>{{ __('Sign in with a passkey') }}</button>
                        <p class="error" role="alert" data-passkey-error hidden></p>
                        @foreach ($providers ?? [] as $provider)
                            <p class="externalLogin"><a href="{{ route('login.with', ['provider' => $provider['key']]) }}">{{ __('Sign in with :name', ['name' => $provider['name']]) }}</a></p>
                        @endforeach
                    </td>
                </tr>
            </table>
        </form>
    @endif
        @if ($registrationOpen ?? false)
            <p class="registerLink"><a href="{{ route('register') }}">{{ __('Register') }}</a></p>
        @endif
</div>

@unless (\App\Auth\External\ExternalSignInOnly::inForce())
{{-- Kept outside the form table so the production build's modulepreload <link> is not
     foster-parented out of the table by the HTML parser. --}}
@vite('resources/js/passkeys-classic.ts')
@if ($captchaRequired ?? false)
    {{-- Registers <altcha-widget>. --}}
    @vite('resources/js/altcha.ts')
@endif
@endunless
