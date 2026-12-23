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
    @if (! $paused || $links->isNotEmpty())
    <x-classic.parts id="inviteLink" name="form" :title="__('Invite link')">
        <div class="block">{{ __('Anyone who has the link can register until it expires or you stop it.') }}</div>
        @if ($links->isNotEmpty())
        <table>
            @foreach ($links as $link)
            <tr>
                <td>
                    <input type="text" class="input_text" size="60" value="{{ $link->url() }}" readonly aria-label="{{ __('Invite link') }}">
                    <p>
                        {{ __('Expires :time', ['time' => \App\Support\LocalizedDate::dateTime($link->expires_at)]) }} ·
                        {{ $link->max_uses === null ? __('Registered: :uses', ['uses' => $link->uses]) : __('Registered: :uses of :max', ['uses' => $link->uses, 'max' => $link->max_uses]) }}
                    </p>
                    <form method="POST" action="{{ route('member.invite_link.destroy', ['inviteLink' => $link->id]) }}">
                        @csrf
                        <input type="submit" class="input_submit" value="{{ __('Stop') }}">
                    </form>
                </td>
            </tr>
            @endforeach
        </table>
        @endif
        @if (! $paused)
        <form method="POST" action="{{ route('member.invite_link.store') }}">
            @csrf
            <table>
                <tr>
                    <th><label for="invite_link_days">{{ __('Link lasts') }}</label></th>
                    <td>
                        <select id="invite_link_days" name="days">
                            @foreach (\App\Models\InviteLink::DAYS as $days)
                            <option value="{{ $days }}" @selected((string) old('days') === (string) $days)>{{ $days === 1 ? __('1 day') : __(':count days', ['count' => $days]) }}</option>
                            @endforeach
                        </select>
                        @error('days')<p class="error" role="alert">{{ $message }}</p>@enderror
                    </td>
                </tr>
                <tr>
                    <th><label for="invite_link_max_uses">{{ __('People who can use it') }}</label></th>
                    <td>
                        <select id="invite_link_max_uses" name="max_uses">
                            @foreach (\App\Models\InviteLink::MAX_USES as $max)
                            <option value="{{ $max }}" @selected((string) old('max_uses') === (string) $max)>{{ $max === null ? __('No limit') : ($max === 1 ? __('1 person') : __(':count people', ['count' => $max])) }}</option>
                            @endforeach
                        </select>
                        @error('max_uses')<p class="error" role="alert">{{ $message }}</p>@enderror
                    </td>
                </tr>
            </table>
            <div class="operation">
                <ul class="moreInfo button">
                    <li><input type="submit" class="input_submit" value="{{ __('Make an invite link') }}"></li>
                </ul>
            </div>
        </form>
        @endif
    </x-classic.parts>
    @endif
    @if (! $paused)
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
