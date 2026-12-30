@extends('layouts.classic')

@section('title', __('Cancel a registration you do not recognize'))

@section('content')
    @vite('resources/js/reauth-submit-once-classic.ts')
    {{-- Token-gated landing for the mailed link (reachable logged-in or out). The POST below takes the
         registrations back, not this GET render, so a mail scanner / prefetch cannot. --}}
    <x-classic.parts id="member_second_factor_undo" name="form" :title="__('Cancel a registration you do not recognize')">
        <div class="block">
            <p>{{ __('These will be removed from your account:') }}</p>
            @include('member.partials.second-factor-undo-rows', ['rows' => $registrations])
            @if ($includesLater)
                <p>{{ __('Whatever was registered later is removed too. If you added one of them yourself, register it again afterwards.') }}</p>
            @endif
            <p>{{ \App\Auth\External\ExternalSignInOnly::inForce() ? __('Every device will be logged out, and your recovery codes will stop working.') : __('Every device will be logged out, and your recovery codes and current password will stop working. You then set a new password by email.') }}</p>
            @if ($earlier !== [])
                <p>{{ __('These were registered earlier and will stay. If you do not recognize them either, use the link in the mail about the oldest one you do not recognize instead of this page.') }}</p>
                @include('member.partials.second-factor-undo-rows', ['rows' => $earlier])
            @endif
            <form method="POST" action="{{ route('member.second-factor.undo.submit', ['token' => $token]) }}">
                @csrf
                <div class="operation" data-reauth-once>
                    <ul class="moreInfo button">
                        <li><input type="submit" class="input_submit" value="{{ __('Cancel the registration') }}"></li>
                    </ul>
                </div>
            </form>
        </div>
    </x-classic.parts>
@endsection
