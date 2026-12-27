@extends('layouts.classic')

@section('title', __('Invite a new member'))

@section('content')
    @if ($paused)
    <x-classic.parts id="requestRegisterURL" name="box" :title="__('Register')">
        <div class="body">
            @include('auth._registration-paused')
        </div>
    </x-classic.parts>
    @endif
    @if ($withoutEmail && (! $paused || $links->where('without_email', true)->isNotEmpty()))
    <x-classic.parts id="inviteWithoutEmail" name="form" :title="$mail ? __('Invite someone without an email address') : __('Invite link')">
        <div class="block">{{ $mail ? __('Opening the link registers them at once with a login ID and a password, so give it only to that person.') : __('Opening the link registers a person at once with a login ID and a password, so give it only to those you invite.') }}</div>
        @include('member.partials.invite-links', ['links' => $links->where('without_email', true)])
        @if (! $paused)
            @include('member.partials.invite-link-form', ['days' => \App\Models\InviteLink::DAYS_WITHOUT_EMAIL, 'maxUses' => \App\Models\InviteLink::MAX_USES_WITHOUT_EMAIL, 'direct' => true])
        @endif
    </x-classic.parts>
    @endif
    @if ($mail && (! $paused || $links->where('without_email', false)->isNotEmpty()))
    <x-classic.parts id="inviteLink" name="form" :title="__('Invite link')">
        <div class="block">{{ __('Anyone who has the link can register until it expires or you stop it.') }}</div>
        @include('member.partials.invite-links', ['links' => $links->where('without_email', false)])
        @if (! $paused)
            @include('member.partials.invite-link-form', ['days' => \App\Models\InviteLink::DAYS, 'maxUses' => \App\Models\InviteLink::MAX_USES, 'direct' => false])
        @endif
    </x-classic.parts>
    @endif
    @if ($mail && ! $paused)
    <x-classic.parts id="inviteForm" name="form" :title="__('Invite by email')">
        <form method="POST" action="{{ route('member.invite.submit') }}">
            @csrf
            <table>
                <tr>
                    <th><label for="member_config_mail_address">{{ __('Email') }}</label></th>
                    <td>
                        <input type="email" class="input_text" id="member_config_mail_address" name="email" value="{{ old('email') }}" required>
                        @error('email')<p class="error" role="alert">{{ $message }}</p>@enderror
                    </td>
                </tr>
                <tr>
                    <th><label for="member_config_message">{{ __('Message (optional)') }}</label></th>
                    <td>
                        <textarea id="member_config_message" name="message" rows="4">{{ old('message') }}</textarea>
                        @error('message')<p class="error" role="alert">{{ $message }}</p>@enderror
                    </td>
                </tr>
            </table>
            <div class="operation">
                <ul class="moreInfo button">
                    <li><input type="submit" class="input_submit" value="{{ __('Send invitation') }}"></li>
                </ul>
            </div>
        </form>
    </x-classic.parts>
    @endif
@endsection
