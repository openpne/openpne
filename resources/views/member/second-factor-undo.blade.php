@extends('layouts.classic')

@section('title', __('Cancel a registration you do not recognize'))

@section('content')
    {{-- Token-gated landing for the mailed link (reachable logged-in or out). The POST below takes the
         registrations back, not this GET render, so a mail scanner / prefetch cannot. --}}
    <x-classic.parts id="member_second_factor_undo" name="form" :title="__('Cancel a registration you do not recognize')">
        <div class="block">
            <p>{{ __('These will be removed from your account:') }}</p>
            <table>
                @foreach ($registrations as $registration)
                    <tr>
                        <th>{{ $registration['label'] }}</th>
                        <td>
                            {{ __('Registered: :date', ['date' => $registration['at']]) }}<br>
                            {{ __('Registered from: :device', ['device' => $registration['device']]) }}
                        </td>
                    </tr>
                @endforeach
            </table>
            @if (count($registrations) > 1)
                <p>{{ __('Whatever was registered later is removed too. If you added one of them yourself, register it again afterwards.') }}</p>
            @endif
            <p>{{ __('Every device will be logged out, and your recovery codes and current password will stop working. You then set a new password by email.') }}</p>
            <form method="POST" action="{{ route('member.second-factor.undo.submit', ['token' => $token]) }}">
                @csrf
                <div class="operation">
                    <ul class="moreInfo button">
                        <li><input type="submit" class="input_submit" value="{{ __('Cancel the registration') }}"></li>
                    </ul>
                </div>
            </form>
        </div>
    </x-classic.parts>
@endsection
