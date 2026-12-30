@extends('layouts.classic')

@section('title', __('Register'))

@section('content')
    {{-- The token-gated account form. The address is fixed by the mailed token (read-only, and the
         username a password manager saves the new password under); name + password + the
         registration profile fields are entered here. --}}
    <x-classic.parts id="RegisterForm" name="form" :title="__('Register')">
        <form method="POST" action="{{ route('register.complete', ['token' => $token]) }}">
            @csrf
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
                    <th><label for="register_email">{{ ($loginId ?? false) ? __('Login ID') : __('Mail Address') }}</label></th>
                    <td>
                        <input type="{{ ($loginId ?? false) ? 'text' : 'email' }}" class="input_text" id="register_email" value="{{ $email }}" autocomplete="username" readonly>
                    </td>
                </tr>
                <tr>
                    <th><label for="register_name">{{ __('%nickname%') }} <x-classic.required-mark /></label></th>
                    <td>
                        <input type="text" class="input_text" id="register_name" name="name" value="{{ old('name', $external['nickname']) }}" maxlength="255" autocomplete="nickname" autofocus required>
                        @error('name')<p class="error">{{ $message }}</p>@enderror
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
                    <td>
                        <input type="password" class="input_text" id="register_password_confirmation" name="password_confirmation" autocomplete="new-password" required>
                    </td>
                </tr>
                @endif

                @include('profile._fields')
            </table>

            <div class="operation">
                <ul class="moreInfo button">
                    <li><input type="submit" class="input_submit" value="{{ __('Register') }}"></li>
                </ul>
            </div>
            @endunless
        </form>
    </x-classic.parts>
@endsection
