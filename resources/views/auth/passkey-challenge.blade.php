@extends('layouts.classic')

@section('title', __('Confirm your sign-in'))

@section('content')
    {{-- The challenged member is carried in the session, so there is no identifier field. --}}
    <x-classic.parts id="passkeyChallenge" name="form" :title="__('Confirm your sign-in')">
        <p>{{ ($via ?? null) === null ? __('Your password is confirmed. Next, confirm it is you with a passkey you registered.') : __('You signed in with :name. Next, confirm it is you with a passkey you registered.', ['name' => $via]) }}</p>
        <div class="operation">
            <ul class="moreInfo button">
                <li>
                    {{-- Hidden until the lane below confirms WebAuthn support. --}}
                    <button type="button" class="input_submit"
                            data-passkey-login
                            data-options-url="{{ route('login.passkey.options') }}"
                            data-submit-url="{{ route('login.passkey.store') }}"
                            data-messages="{{ json_encode([
                                'The passkey prompt was cancelled.' => __('The passkey prompt was cancelled.'),
                                'This browser does not support passkeys.' => __('This browser does not support passkeys.'),
                                'Too many attempts. Please wait a moment and try again.' => __('Too many attempts. Please wait a moment and try again.'),
                                'The passkey could not be used. Please try again.' => __('The passkey could not be used. Please try again.'),
                            ]) }}"
                            hidden>{{ __('Confirm with a passkey') }}</button>
                    <p class="error" role="alert" data-passkey-error hidden></p>
                </li>
            </ul>
        </div>
        <p data-passkey-required>{{ __('This browser cannot use passkeys. Sign in with a recovery code instead.') }}</p>

        <h3>{{ __('When you cannot use your passkey') }}</h3>
        <form method="POST" action="{{ route('login.passkey.recovery') }}">
            @csrf
            <table>
                <tr>
                    <th><label for="passkey_challenge_recovery_code">{{ __('Recovery code') }}</label></th>
                    <td><input type="text" id="passkey_challenge_recovery_code" name="recovery_code"
                               class="input_text" autocomplete="off" required @error('recovery_code') autofocus @enderror>
                        <p>{{ __('Enter one of the recovery codes you saved. Each code works once.') }}</p>
                        @error('recovery_code')<p class="error" role="alert">{{ $message }}</p>@enderror</td>
                </tr>
            </table>
            <div class="operation">
                <ul class="moreInfo button">
                    <li><input type="submit" class="input_submit" value="{{ __('Sign in with a recovery code') }}"></li>
                </ul>
            </div>
        </form>
        <p>{{ __("If you can use neither, ask the site's administrator.") }}</p>
        <p><a href="{{ route('login') }}">{{ __('Back to login') }}</a></p>
    </x-classic.parts>

    {{-- Kept outside the form table so the production build's modulepreload <link> is not
         foster-parented out of the table by the HTML parser. --}}
    @vite('resources/js/passkeys-classic.ts')
@endsection
