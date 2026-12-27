@use('App\Support\LocalizedDate')
@use('Illuminate\Support\Carbon')
{{-- Not of OpenPNE 3: told here, since no mail reaches the member. --}}
@if ($notice !== null)
    @php($at = fn (string $time): string => LocalizedDate::dateTime(Carbon::parse($time)))
    @if ($notice['kind'] === 'asked')
        <form method="POST" action="{{ route('member.config.password-help.request.answer', ['id' => $notice['id']]) }}">
            @csrf
            <p class="caution">
                {{ __('Are you setting a new password on another device?') }}
                {{ __(':name confirmed a request made at :time (:device).', ['name' => $notice['helper'] ?? '-', 'time' => $at($notice['at']), 'device' => $notice['device'] ?? '-']) }}
                {{ $notice['usable'] ? __('The new password can be set now.') : __('If you do nothing, it can be set from :time.', ['time' => $at($notice['until'])]) }}
                <button type="submit" class="input_submit" name="answer" value="stop">{{ __('Not me, stop it') }}</button>
                @unless ($notice['usable'])
                    <button type="submit" class="input_submit" name="answer" value="mine">{{ __('It is me') }}</button>
                @endunless
            </p>
        </form>
    @else
        <p class="caution">
            {{ __('Your password was changed at :time with the help of :name.', ['time' => $at($notice['at']), 'name' => $notice['helper'] ?? '-']) }}
            {{ __('To keep the account safe in case it was not you, you cannot add or change an email address, a passkey, the authenticator app or the ways to set a new password, or withdraw, until :time.', ['time' => $at($notice['until'])]) }}
            @if ($notice['codeMadeAt'] !== null)
                {{ __('The password reset code made on :time works until then too. If you did not make it, ask whoever runs this site. After that, make a new one.', ['time' => $at($notice['codeMadeAt'])]) }}
            @endif
        </p>
    @endif
@endif
