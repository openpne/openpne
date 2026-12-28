@extends('layouts.classic')

@section('title', __('Register'))

@section('content')
    {{-- The page of an invite link that asks for no address: the registration itself. --}}
    <x-classic.parts id="RegisterForm" name="form" :title="__('Register')">
        @if ($inviter !== null)
            <div class="block">{{ __('An invitation from :name', ['name' => $inviter]) }}</div>
        @endif
        <form method="POST" action="{{ $action }}">
            @csrf
            <div aria-hidden="true" style="position:absolute; left:-9999px;">
                <input type="text" name="{{ $honeypot }}" value="" tabindex="-1" autocomplete="off">
            </div>
            @if (\App\Features\Profile\AdministratorEdits::allowed())
                <p>{{ __('Administrators can change your %nickname% and profile items. You are told in your notifications when they do.') }}</p>
            @endif
            @php($waits = $external['account'] === null && \App\Auth\External\ExternalSignInOnly::inForce())
            {{-- Nothing but an account registers there, so the form waits for one. --}}
            @include('auth._register-with', ['or' => $waits ? null : __('Or choose a password:')])
            @unless ($waits)
            @if ($external['account'] !== null)
                <input type="hidden" name="{{ \App\Features\Auth\ExternalRegistration::FIELD }}" value="1">
            @endif
            <x-classic.required-notice />
            <table>
                <tr>
                    <th><label for="register_name">{{ __('%nickname%') }} <x-classic.required-mark /></label></th>
                    <td>
                        <input type="text" class="input_text" id="register_name" name="name" value="{{ old('name', $external['nickname']) }}" maxlength="255" autocomplete="nickname" autofocus required>
                        @error('name')<p class="error">{{ $message }}</p>@enderror
                    </td>
                </tr>
                <tr>
                    <th><label for="register_login_id">{{ __('Login ID') }} <x-classic.required-mark /></label></th>
                    <td>
                        <input type="text" class="input_text" id="register_login_id" name="login_id" value="{{ old('login_id') }}" maxlength="32" autocomplete="username" autocapitalize="none" spellcheck="false" required>
                        @error('login_id')<p class="error">{{ $message }}</p>@enderror
                        <div class="help">{{ \App\Auth\External\ExternalSignInOnly::inForce() ? __('3 to 32 lowercase letters, digits, and . _ -, beginning with a letter. Other members do not see it.') : __('You sign in with it. 3 to 32 lowercase letters, digits, and . _ -, beginning with a letter. Other members do not see it.') }}</div>
                    </td>
                </tr>
                @if ($external['account'] === null)
                <tr>
                    <th><label for="register_password">{{ __('Password') }} <x-classic.required-mark /></label></th>
                    <td>
                        <input type="password" class="input_text" id="register_password" name="password" autocomplete="new-password" required>
                        @error('password')<p class="error">{{ $message }}</p>@enderror
                    </td>
                </tr>
                <tr>
                    <th><label for="register_password_confirmation">{{ __('Confirm password') }} <x-classic.required-mark /></label></th>
                    <td><input type="password" class="input_text" id="register_password_confirmation" name="password_confirmation" autocomplete="new-password" required></td>
                </tr>
                @endif

                @include('profile._fields')
                @if ($mayAskHelp && $inviter !== null)
                    <tr>
                        <th>{{ __('If you forget your password') }}</th>
                        <td>
                            <label><input type="checkbox" name="takes_help" value="1" @checked(old('takes_help') === '1')> {{ __('Ask :name to help if I forget my password', ['name' => $inviter]) }}</label>
                            <div class="help">{{ __('Only choose someone you trust completely: helping you means they could also sign in as you.') }}</div>
                        </td>
                    </tr>
                @endif
            </table>
            @if ($captcha)
                @vite('resources/js/altcha.ts')
                <altcha-widget challenge="{{ $challengeUrl }}" name="altcha"></altcha-widget>
                @error('altcha')<p class="error" role="alert">{{ $message }}</p>@enderror
            @endif
            <div class="operation">
                <ul class="moreInfo button">
                    <li><input type="submit" class="input_submit" value="{{ __('Register') }}"></li>
                </ul>
            </div>
            @endunless
        </form>
    </x-classic.parts>
@endsection
