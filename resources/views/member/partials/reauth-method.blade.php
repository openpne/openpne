{{-- One method of an identity check, with links to the others; `$operation` is what submitting it runs, or null for the check that issues a grant. --}}
@php
    // A site's own view of the page around it may be older than the name.
    $loginName ??= $email ?? '';
    $methodLabels = [
        'passkey' => __('Passkey'),
        'totp' => __('Password and authenticator app code'),
        'recovery' => __('Password and recovery code'),
        'password' => __('Password'),
    ];
    $external ??= null;
    if ($external !== null) {
        $accounts = implode(', ', array_column($external['providers'], 'name'));
        $methodLabels = ['totp' => __(':name and authenticator app code', ['name' => $accounts]), 'recovery' => __(':name and recovery code', ['name' => $accounts]), 'password' => $accounts] + $methodLabels;
    }
@endphp
@error('reauth')<p class="error" role="alert">{{ $message }}</p>@enderror
@if ($method === 'passkey')
    @vite('resources/js/passkeys-classic.ts')
    @php($passkeyMessages = json_encode([
        'The passkey prompt was cancelled.' => __('The passkey prompt was cancelled.'),
        'This browser does not support passkeys.' => __('This browser does not support passkeys.'),
        'Too many attempts. Please wait a moment and try again.' => __('Too many attempts. Please wait a moment and try again.'),
        'The passkey could not be used. Please try again.' => __('The passkey could not be used. Please try again.'),
    ]))
    <p data-passkey-required>{{ __('This device cannot use passkeys.') }}</p>
    @if ($operation !== null)
        {{-- The ceremony leaves a proof for this target, which submitting the form spends on the operation. --}}
        <form method="POST" action="{{ $operation['url'] }}" data-passkey-grant-row hidden>
            @csrf
            @if ($operation['method'] === 'delete')
                @method('DELETE')
            @endif
            @foreach ($operation['fields'] ?? [] as $name => $value)
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endforeach
            @if ($codeBesidePasskey)
                <table>
                    <tr>
                        <th><label for="reauth_code">{{ __('Authenticator app code') }}</label></th>
                        <td>
                            <input type="text" id="reauth_code" name="code" class="input_text" inputmode="numeric" autocomplete="one-time-code" size="8" autofocus>
                            <p>{{ __('New recovery codes also need a code from your authenticator app.') }}</p>
                            @if ($codeHelp !== null)<p>{{ $codeHelp }}</p>@endif
                            @error('code')<p class="error" role="alert">{{ $message }}</p>@enderror
                        </td>
                    </tr>
                </table>
            @endif
            <div class="operation">
                <ul class="moreInfo button">
                    <li>
                        <button type="button" class="input_submit"
                                data-passkey-act
                                data-options-url="{{ route('member.reauth.passkey.options', ['purpose' => $purpose->value, 'subject' => $subject]) }}"
                                data-submit-url="{{ route('member.reauth.passkey.store') }}"
                                data-relogin-url="{{ route('login') }}"
                                data-messages="{{ $passkeyMessages }}">{{ __('Confirm with a passkey') }}</button>
                    </li>
                </ul>
            </div>
            <p>{{ __('Confirm with the screen lock on this device (fingerprint, face or PIN).') }}</p>
            @error('current_password')<p class="error" role="alert">{{ $message }}</p>@enderror
            <p class="error" role="alert" data-passkey-error hidden></p>
        </form>
    @else
        <div data-passkey-grant-row hidden>
            <div class="operation">
                <ul class="moreInfo button">
                    <li>
                        <button type="button" class="input_submit"
                                data-passkey-grant
                                @if ($purpose === App\Auth\Reauth\ReauthPurpose::MfaSetup) data-mfa-setup @endif
                                data-options-url="{{ route('member.reauth.passkey.options', ['purpose' => $purpose->value, 'subject' => $subject]) }}"
                                @if (($consentToken ?? null) !== null) data-consent-token="{{ $consentToken }}" @endif
                                data-submit-url="{{ route('member.reauth.passkey.store') }}"
                                data-next-url="{{ $back }}"
                                data-relogin-url="{{ route('login') }}"
                                data-messages="{{ $passkeyMessages }}">{{ __('Confirm with a passkey') }}</button>
                    </li>
                </ul>
            </div>
            <p>{{ __('Confirm with the screen lock on this device (fingerprint, face or PIN).') }}</p>
            <p class="error" role="alert" data-passkey-error hidden></p>
        </div>
        @if ($purpose === App\Auth\Reauth\ReauthPurpose::MfaSetup)
            @include('member.partials.mfa-setup-form', ['template' => true])
        @endif
    @endif
@elseif ($method !== null && $external !== null && $external['confirmed'] === null)
    @error('current_password')<p class="error" role="alert">{{ $message }}</p>@enderror
    <ul>
        @foreach ($external['providers'] as $provider)
            <li><a href="{{ $provider['url'] }}">{{ __('Confirm with :name', ['name' => $provider['name']]) }}</a></li>
        @endforeach
    </ul>
    <p>{{ $method === 'password' ? __('You sign in there again, then come back here.') : __('You sign in there again, then come back here to enter the code.') }}</p>
@elseif ($method !== null)
    @once
        @vite('resources/js/reauth-submit-once-classic.ts')
    @endonce
    <form method="POST" action="{{ $operation['url'] ?? route('member.reauth.store', ['purpose' => $purpose->value]) }}">
        @csrf
        @if ($operation === null)
            <input type="hidden" name="method" value="{{ $method }}">
            @if ($subject !== null)
                <input type="hidden" name="subject" value="{{ $subject }}">
            @endif
            @if (($consentToken ?? null) !== null)
                <input type="hidden" name="auth_token" value="{{ $consentToken }}">
            @endif
        @else
            @if ($operation['method'] === 'delete')
                @method('DELETE')
            @endif
            @foreach ($operation['fields'] ?? [] as $name => $value)
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endforeach
        @endif
        {{-- Not sent: it tells a password manager which account the password belongs to. Without readonly, an address the browser calls invalid would stop the form. --}}
        <input type="{{ str_contains((string) $loginName, '@') ? 'email' : 'text' }}" id="reauth_username" autocomplete="username" value="{{ $loginName }}" readonly hidden>
        @if ($external !== null)
            <p data-reauth-once>{{ __('You signed in with :name just now.', ['name' => $external['confirmed']]) }}</p>
            @error('current_password')<p class="error" role="alert">{{ $message }}</p>@enderror
        @endif
        <table>
            @if ($external === null)
            <tr data-reauth-once>
                <th><label for="reauth_password">{{ __('Password') }}</label></th>
                <td>
                    <input type="password" id="reauth_password" name="current_password" autocomplete="current-password" autofocus>
                    @error('current_password')<p class="error" role="alert">{{ $message }}</p>@enderror
                    @if (($recovery = App\Auth\ProxySignIn\ProxySignIn::passwordRecoveryUrl(request())) !== null)
                        <p><a href="{{ $recovery }}">{{ __('Forgot your password?') }}</a></p>
                    @endif
                </td>
            </tr>
            @endif
            @if ($method === 'totp')
                <tr>
                    <th><label for="reauth_code">{{ __('Authenticator app code') }}</label></th>
                    <td>
                        <input type="text" id="reauth_code" name="code" class="input_text" inputmode="numeric" autocomplete="one-time-code" size="8">
                        <p>{{ $codeHelp ?? __('Enter the six-digit code shown in your authenticator app.') }}</p>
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
                <li><input type="submit" class="input_submit" value="{{ $external !== null && $method === 'password' ? __('Continue') : __('Confirm') }}"></li>
            </ul>
        </div>
    </form>
@else
    <p>{{ __('There is no way to confirm it is you right now.') }}</p>
    @if ($pausedNote !== null)
        <p>{{ $pausedNote }}</p>
    @endif
    <p>{{ __('If none of these work, ask the site administrator.') }}</p>
@endif
@if ($alternatives !== [])
    <p>{{ __('Confirm another way') }}:
        @foreach ($alternatives as $alternative)
            <a href="{{ $alternative['url'] }}">{{ $methodLabels[$alternative['method']] }}</a>@if (! $loop->last) | @endif
        @endforeach
    </p>
@elseif ($method === 'passkey')
    <p data-passkey-required>{{ __('If none of these work, ask the site administrator.') }}</p>
@endif
