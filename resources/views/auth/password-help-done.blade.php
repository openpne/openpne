@extends('layouts.classic')

@php($code = \App\Features\PasswordHelp\PasswordHelp::shown())

@section('title', __('Your password has been changed.'))

@section('content')
    <x-classic.parts id="passwordHelpDone" name="box" :title="__('Your password has been changed.')">
        <div class="body">
            @if ($code !== null)
                <p>{{ __('The code you used no longer works. Here is your new one.') }}</p>
                @include('partials.password-code', ['code' => $code, 'loginId' => null])
            @endif
            <p class="loginLink"><a href="{{ route('login') }}">{{ $code !== null ? __('I have written it down. Go to login') : __('Sign in') }}</a></p>
        </div>
    </x-classic.parts>
@endsection
