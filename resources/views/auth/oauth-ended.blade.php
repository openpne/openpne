@extends('layouts.classic')

@section('title', __('Connection request'))

@section('content')
    <x-classic.parts id="oauthEnded" name="form" :title="__('Connection request')">
        <p role="alert">{{ $message }}</p>
    </x-classic.parts>
@endsection
