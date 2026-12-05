{{-- The QR code and the confirm form: filled by the server in a POST answer, or by the passkey lane from the check's answer (`$template`). --}}
@php($template = $template ?? false)
@vite('resources/js/shown-once-classic.ts')
<div @if ($template) data-mfa-setup-panel hidden @endif>
    <p>{{ __('You need an authenticator app that generates a one-time code at login. Search your device\'s app store for "authenticator" and install one.') }}</p>
    <p>{{ __('Scan the following QR code with your authenticator app:') }}</p>
    <img @if (! $template) src="{{ $setup['qrCode'] }}" @endif alt="{{ __('QR code for your authenticator app') }}" width="192" height="192" data-mfa-qr data-shown-once>
    <p>{{ __('Or enter the following code manually:') }} <code data-mfa-secret data-shown-once>{{ $template ? '' : $setup['secret'] }}</code></p>
    <form method="POST" action="{{ route('member.config.mfa.confirm') }}">
        @csrf
        <input type="hidden" name="reauth_grant" value="{{ $template ? '' : $grant }}" data-mfa-grant>
        <table>
            <tr>
                <th><label for="mfa_code">{{ __('Authenticator app code') }}</label></th>
                <td>
                    <input type="text" id="mfa_code" name="code" class="input_text" inputmode="numeric" autocomplete="one-time-code" @if (! $template) autofocus @endif>
                    @if (! $template && ($codeError ?? null) !== null)<p class="error" role="alert">{{ $codeError }}</p>@endif
                </td>
            </tr>
        </table>
        <div class="operation">
            <ul class="moreInfo button">
                <li><input type="submit" class="input_submit" value="{{ __('Confirm') }}"></li>
            </ul>
        </div>
    </form>
    <form method="POST" action="{{ route('member.config.mfa.disable') }}">
        @csrf
        <input type="hidden" name="version" value="{{ $template ? '' : $setup['version'] }}" data-mfa-version>
        <div class="operation">
            <ul class="moreInfo button">
                <li><input type="submit" class="input_submit" value="{{ __('Cancel set-up') }}"></li>
            </ul>
        </div>
    </form>
</div>
