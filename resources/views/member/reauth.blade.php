@extends('layouts.classic')

@section('title', __('Identity check'))

@if ($purpose->configCategory() !== null)
    @section('sidemenu')
        <x-member.config-sidemenu :current="$purpose->configCategory()" />
    @endsection
@endif

@section('content')
    <x-classic.parts id="member_reauth" name="form" :title="__('Identity check')">
        <p>{{ $lead }}</p>
        @include('member.partials.reauth-method')
        <p><a href="{{ $back }}">{{ __('Back') }}</a></p>
    </x-classic.parts>
@endsection
