@extends('layouts.classic')

@section('title', __('Admin panel'))

@section('content')
    <x-classic.parts id="adminTwoFactor" name="box" :title="__('Admin panel')">
        <p>{{ __('This site opens the admin panel only to administrators with two-factor authentication. Set up a passkey or an authenticator app first.') }}</p>
        <p>{{ __('Once you have set it up and saved your recovery codes, open the admin panel again.') }}</p>
        <ul>
            <li><a href="{{ $passkeyUrl }}">{{ __('Add a passkey') }}</a></li>
            <li><a href="{{ $appUrl }}">{{ __('Set up the authenticator app') }}</a></li>
        </ul>
    </x-classic.parts>
@endsection
