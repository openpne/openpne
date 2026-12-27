@extends('layouts.classic')

@section('title', __('Reset your password'))

@section('content')
    <x-classic.parts id="passwordHelpSet" name="form" :title="__('Reset your password')">
        @if ($usable)
            <form method="POST" action="{{ route('password_help.set', ['token' => $token]) }}">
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
        @else
            <div class="block">{{ __('This page can no longer be used. Please ask whoever runs this site for a new one.') }}</div>
        @endif
        <p class="loginLink"><a href="{{ route('login') }}">{{ __('Back to login') }}</a></p>
    </x-classic.parts>
@endsection
