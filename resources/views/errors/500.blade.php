@extends('errors.plain')

@section('code', '500')
@section('title', __('Something went wrong'))
@section('message', __('The request did not go through. Try again, and if it keeps failing, reload the page.'))
@section('retry', true)
