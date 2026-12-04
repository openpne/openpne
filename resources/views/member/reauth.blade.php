@extends('layouts.classic')

@section('title', __('Identity check'))

@php
    $methodLabels = [
        'passkey' => __('Passkey'),
        'totp' => __('Password and authenticator app code'),
        'recovery' => __('Password and recovery code'),
        'password' => __('Password'),
    ];
@endphp

@if ($purpose->configCategory() !== null)
    @section('sidemenu')
        <x-member.config-sidemenu :current="$purpose->configCategory()" />
    @endsection
@endif

@section('content')
    {{-- One method at a time, switched by plain links, so it works without JavaScript; the form posts
         only the identity check, and success returns to the purpose's own page. --}}
    <x-classic.parts id="member_reauth" name="form" :title="__('Identity check')">
        <p>{{ $purpose->confirmLead() }}</p>
        @error('reauth')<p class="error" role="alert">{{ $message }}</p>@enderror
        @if ($method === 'passkey')
            @vite('resources/js/passkeys-classic.ts')
            <p data-passkey-required>{{ __('This device cannot use passkeys.') }}</p>
            <div data-passkey-grant-row hidden>
                <div class="operation">
                    <ul class="moreInfo button">
                        <li>
                            <button type="button" class="input_submit"
                                    data-passkey-grant
                                    data-options-url="{{ route('member.reauth.passkey.options', ['purpose' => $purpose->value]) }}"
                                    data-submit-url="{{ route('member.reauth.passkey.store') }}"
                                    data-next-url="{{ $purpose->classicReturnUrl() }}"
                                    data-relogin-url="{{ route('login') }}"
                                    data-messages="{{ json_encode([
                                        'The passkey prompt was cancelled.' => __('The passkey prompt was cancelled.'),
                                        'This browser does not support passkeys.' => __('This browser does not support passkeys.'),
                                        'Too many attempts. Please wait a moment and try again.' => __('Too many attempts. Please wait a moment and try again.'),
                                        'The passkey could not be used. Please try again.' => __('The passkey could not be used. Please try again.'),
                                    ]) }}">{{ __('Confirm with a passkey') }}</button>
                        </li>
                    </ul>
                </div>
                <p>{{ __('Confirm with the screen lock on this device (fingerprint, face or PIN).') }}</p>
                <p class="error" role="alert" data-passkey-error hidden></p>
            </div>
        @elseif ($method !== null)
            @once
                @vite('resources/js/reauth-submit-once-classic.ts')
            @endonce
            <form method="POST" action="{{ route('member.reauth.store', ['purpose' => $purpose->value]) }}">
                @csrf
                <input type="hidden" name="method" value="{{ $method }}">
                <table>
                    <tr data-reauth-once>
                        <th><label for="reauth_password">{{ __('Password') }}</label></th>
                        <td>
                            <input type="password" id="reauth_password" name="current_password" autocomplete="current-password" autofocus>
                            @error('current_password')<p class="error" role="alert">{{ $message }}</p>@enderror
                        </td>
                    </tr>
                    @if ($method === 'totp')
                        <tr>
                            <th><label for="reauth_code">{{ __('Authenticator app code') }}</label></th>
                            <td>
                                <input type="text" id="reauth_code" name="code" class="input_text" inputmode="numeric" autocomplete="one-time-code" size="8">
                                <p>{{ __('Enter the six-digit code shown in your authenticator app.') }}</p>
                                @error('code')<p class="error" role="alert">{{ $message }}</p>@enderror
                            </td>
                        </tr>
                    @elseif ($method === 'recovery')
                        <tr>
                            <th><label for="reauth_recovery_code">{{ __('Recovery code') }}</label></th>
                            <td>
                                <input type="text" id="reauth_recovery_code" name="recovery_code" class="input_text" autocomplete="off">
                                <p>{{ __('Enter one of the recovery codes you saved. Each code works once.') }}</p>
                                @error('recovery_code')<p class="error" role="alert">{{ $message }}</p>@enderror
                            </td>
                        </tr>
                    @endif
                </table>
                <div class="operation">
                    <ul class="moreInfo button">
                        <li><input type="submit" class="input_submit" value="{{ __('Confirm') }}"></li>
                    </ul>
                </div>
            </form>
        @else
            <p>{{ __('There is no way to confirm it is you right now.') }}</p>
            @if ($codesPaused)
                <p>{{ __('Authenticator app codes are paused after too many wrong ones, and no recovery codes are left.') }}</p>
            @endif
            <p>{{ __('If none of these work, ask the site administrator.') }}</p>
        @endif
        @if ($alternatives !== [])
            <p>{{ __('Confirm another way') }}:
                @foreach ($alternatives as $alternative)
                    <a href="{{ route('member.reauth.show', ['purpose' => $purpose->value, 'method' => $alternative]) }}">{{ $methodLabels[$alternative] }}</a>@if (! $loop->last) | @endif
                @endforeach
            </p>
        @elseif ($method === 'passkey')
            <p data-passkey-required>{{ __('If none of these work, ask the site administrator.') }}</p>
        @endif
        <p><a href="{{ $back }}">{{ __('Back') }}</a></p>
    </x-classic.parts>
@endsection
