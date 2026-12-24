@extends('errors.plain')

@section('code', '503')
@section('title', __('Under maintenance'))
@section('message', __('The site is being worked on. Try again in a few minutes.'))
@section('retry', true)
