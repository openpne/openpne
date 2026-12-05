@extends('layouts.classic')

@section('title', __('Admin panel'))

@section('content')
    <x-classic.parts id="adminEntry" name="form" :title="__('Admin panel')">
        <p>{{ $again ? __('The action you chose asks you to confirm it is you first. Once you have, you return to where you were; choose it again there.') : __('Please confirm it is you before opening the admin panel.') }}</p>
        @include('member.partials.reauth-method')
    </x-classic.parts>
@endsection
