@extends('layouts.classic')

@use('App\Support\LocalizedDate')
@use('Illuminate\Support\Carbon')

@section('title', __('Reset your password'))

@section('content')
    <x-classic.parts id="passwordHelpAsked" name="form" :title="__('Reset your password')">
        @if (in_array($state, ['asking', 'waiting'], true))
            {{-- Not by a refresh, which starts a screen reader again in the middle of the number. --}}
            @vite('resources/js/password-help-asked-classic.ts')
            <div data-asked-state="{{ $state }}"></div>
            <noscript><meta http-equiv="refresh" content="30"></noscript>
        @endif
        @switch($state)
            @case('asking')
                <div class="block">{{ __('Read this number to your helper, in person or by phone. Do not send it in a message.') }}</div>
                @if ($typed !== null)
                    <div class="block">{{ __('You typed: :name', ['name' => $typed]) }}</div>
                @endif
                <div class="block" style="font-size: 200%; text-align: center;"><strong>{{ $digits }}</strong></div>
                <div class="block">{{ __('They enter it on the site, under Settings, "If you forget your password".') }}</div>
                <div class="block">{{ __('Keep this page open. Once they have entered it, you set a new password here. The number works for 15 minutes.') }}</div>
                @break

            @case('waiting')
                <div class="block">{{ __('Your helper has confirmed that it is you. You can set a new password on this page from :time.', ['time' => LocalizedDate::dateTime(Carbon::parse($usableAt))]) }}</div>
                <div class="block">{{ __('You may still be signed in on another device. If you have it, press "It is me" there and you need not wait.') }}</div>
                <div class="block">{{ __('Otherwise bookmark this page and come back within 24 hours after that time.') }}</div>
                @break

            @case('ready')
                <div class="block">{{ __('Your helper has confirmed that it is you. Set a new password.') }}</div>
                <form method="POST" action="{{ $action }}">
                    @csrf
                    <table>
                        <tr>
                            <th><label for="password_help_login">{{ __('You sign in as') }}</label></th>
                            <td><input type="text" class="input_text" id="password_help_login" value="{{ $loginName }}" autocomplete="username" readonly></td>
                        </tr>
                        @include('auth._new-password')
                    </table>
                    <div class="operation">
                        <ul class="moreInfo button">
                            <li><input type="submit" class="input_submit" value="{{ __('Reset Password') }}"></li>
                        </ul>
                    </div>
                </form>
                @break

            @case('stopped')
                <div class="block">{{ __('This request was stopped.') }}</div>
                @break

            @default
                <div class="block">{{ __('This page can no longer be used. Please start again.') }}</div>
        @endswitch
        @if (in_array($state, ['stopped', 'over'], true))
            <p><a href="{{ route('password_help') }}">{{ __('Start again') }}</a></p>
        @endif
        <p class="loginLink"><a href="{{ route('login') }}">{{ __('Back to login') }}</a></p>
    </x-classic.parts>
@endsection
