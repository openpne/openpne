@extends('layouts.classic')

{{-- The mail names the button by this. --}}
@php($heading = __('Confirm email change'))
@section('title', $heading)

@section('content')
    {{-- Token-gated landing for the emailed confirmation link (reachable logged-in or out, like
         register-complete). The change is the POST below, not this GET render, so a mail scanner /
         prefetch cannot consume the token. --}}
    <x-classic.parts id="member_config_email_confirm" name="box" :title="$heading">
        <div class="block">
            <p>{{ $adding ? __('Add :email as your email address?', ['email' => $newEmail]) : __('Confirm changing your email address to :email.', ['email' => $newEmail]) }}</p>
            <form method="POST" action="{{ route('member.config.email.confirm.submit', ['token' => $token]) }}">
                @csrf
                <div class="operation">
                    <ul class="moreInfo button">
                        <li><input type="submit" class="input_submit" value="{{ $heading }}"></li>
                    </ul>
                </div>
            </form>
        </div>
    </x-classic.parts>
@endsection
