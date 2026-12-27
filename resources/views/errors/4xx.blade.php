{{-- The 4xx statuses the framework has no page for (405, 413…), which would otherwise answer in Symfony's English. --}}
@extends('errors.plain')

@php($tooLarge = $exception->getStatusCode() === 413)
@php($anotherMember = $exception instanceof \App\Support\PageOfAnotherMember)

@section('code', $exception->getStatusCode())
@section('title', $tooLarge ? __('Too large to send') : __('This request could not be handled'))
@section('message', $tooLarge
    ? __('Go back to the previous page, shorten the text or reduce the attachments, then send it again.')
    : ($anotherMember ? $exception->getMessage() : __('Go back to the previous page and try again.')))
