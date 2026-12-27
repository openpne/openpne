@extends('layouts.classic')

@section('title', __('Reset your password'))

@section('content')
    <x-classic.parts id="passwordHelp" name="form" :title="__('Reset your password')">
        <div class="block">{{ __('Use the password reset code you wrote down.') }}</div>
        <form method="POST" action="{{ route('password_help.code') }}">
            @csrf
            <table>
                <tr>
                    <th><label for="password_help_login">{{ $mail ? __('Login ID') : __('Email or login ID') }}</label></th>
                    <td>
                        <input type="text" class="input_text" id="password_help_login" name="login" value="{{ old('login') }}" autocomplete="username" autocapitalize="none" spellcheck="false" autofocus required>
                        @error('login')<p class="error" role="alert">{{ $message }}</p>@enderror
                    </td>
                </tr>
                <tr>
                    <th><label for="password_help_code">{{ __('Password reset code') }}</label></th>
                    <td>
                        <input type="text" class="input_text" id="password_help_code" name="code" placeholder="XXXX-XXXX-XXXX-XXXX" autocomplete="off" autocapitalize="characters" spellcheck="false" required>
                        @error('code')<p class="error" role="alert">{{ $message }}</p>@enderror
                    </td>
                </tr>
                @include('auth._new-password')
            </table>
            <div class="operation">
                <ul class="moreInfo button">
                    <li><input type="submit" class="input_submit" value="{{ __('Reset Password') }}"></li>
                </ul>
            </div>
        </form>
        <p>{{ __('Without the code, please ask whoever runs this site.') }}</p>
        @if ($mail)
            <p><a href="{{ route('password.request') }}">{{ __('If you registered with an email address') }}</a></p>
        @endif
        <p class="loginLink"><a href="{{ route('login') }}">{{ __('Back to login') }}</a></p>
    </x-classic.parts>
@endsection
