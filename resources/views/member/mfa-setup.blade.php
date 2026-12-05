@extends('layouts.classic')

@section('title', __('Authenticator app'))

@section('sidemenu')
    <x-member.config-sidemenu :current="App\Features\Member\MemberConfigCategory::Mfa" />
@endsection

@section('content')
    <x-classic.parts id="member_config_mfa" name="form" :title="__('Authenticator app')">
        <p>{{ __('Once set up, signing in with your password also asks for a code from your authenticator app.') }}</p>
        @include('member.partials.mfa-setup-form')
    </x-classic.parts>
@endsection
