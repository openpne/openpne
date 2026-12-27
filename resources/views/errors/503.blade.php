@extends('errors.plain')

@section('code', '503')
{{-- `php artisan down --render` draws this without an exception. --}}
@if (isset($exception) && isset($exception->getHeaders()[\App\Support\ReadOnlySite::HEADER]))
@section('title', __('Nothing can be written just now'))
@section('message', __('Your browser\'s Back button returns to what you wrote. Send it again in a while.'))
@else
@section('title', __('Under maintenance'))
@section('message', __('The site is being worked on. Try again in a few minutes.'))
@endif
@section('retry', true)
