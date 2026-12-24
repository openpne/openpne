@extends('layouts.classic')

@section('title', $question)

@section('content')
    <x-classic.parts id="pollVoters" name="listBox" :title="$question">
        <table>
            @foreach ($options as $option)
                <tr>
                    <th>{{ $option['label'] }}</th>
                    <td>
                        @forelse ($option['members'] as $member)
                            <a href="{{ route('member.profile.show', ['member' => $member['id']]) }}">{{ $member['name'] }}</a><x-classic.ai-mark :is-ai="$member['isAi']" />@if (! $loop->last), @endif
                        @empty
                            {{ __('No one') }}
                        @endforelse
                        @if ($option['count'] > count($option['members']))
                            {{ __('and :count more', ['count' => $option['count'] - count($option['members'])]) }}
                        @endif
                    </td>
                </tr>
            @endforeach
        </table>
    </x-classic.parts>

    <x-classic.parts name="line">
        <a href="{{ $back }}">{{ __('Back to the poll') }}</a>
    </x-classic.parts>
@endsection
