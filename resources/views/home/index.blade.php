@extends('layouts.classic')

@use('App\Support\Feature')
@use('Illuminate\Support\Arr')
@use('Illuminate\Support\HtmlString')

@section('title', __('Home'))

@php
    $zones ??= [];
    $hasGadgets = collect($zones)->flatten(1)->isNotEmpty();
    $cautions = new HtmlString(trim(view('home.partials.caution-lines', Arr::only(get_defined_vars(), ['adminTransferGroups', 'pendingJoinGroups', 'unread', 'unreadMessages', 'passwordUnprepared', 'passwordHelpNotice']))->render()));
    $boxed = false;
    foreach (['top', 'sideMenu', 'contents', 'bottom'] as $zone) {
        foreach ($zones[$zone] ?? [] as $index => $item) {
            if ($item['name'] === 'informationBox') {
                $zones[$zone][$index]['config']['bodyBottom'] = $cautions;
                $boxed = true;
                break 2;
            }
        }
    }
@endphp

@if ($hasGadgets)
    @include('partials.gadget-sections', ['zones' => $zones, 'contentTop' => $boxed ? null : 'home.partials.cautions'])
@else
    @section('content')
        @include('home.partials.cautions')
        {{-- No gadgets configured yet: a minimal landing until the admin adds gadgets. OpenPNE 3
             leaves the column empty instead, so there is no kind to reproduce. --}}
        <x-classic.parts id="home_index" :title="__('Home')">
            <p>{{ __('Welcome, :name.', ['name' => auth()->user()->name]) }}</p>
            <ul>
                @if (Feature::Diary->enabled())
                    <li><a href="{{ route('diary.list_member') }}">{{ __('%Diary%') }}</a></li>
                @endif
                @if (Feature::Friend->enabled())
                    <li><a href="{{ route('friend.list') }}">{{ __('%Friends%') }}</a></li>
                @endif
                <li><a href="{{ route('member.search') }}">{{ __('Member search') }}</a></li>
                <li><a href="{{ route('member.profile.mine_compat') }}">{{ __('My profile') }}</a></li>
            </ul>
        </x-classic.parts>
    @endsection
@endif
