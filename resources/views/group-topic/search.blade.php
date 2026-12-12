@extends('layouts.classic')

@section('title', __('Search %Community% %Topics%'))

@section('content')
    <x-classic.parts id="searchCommunityTopic" name="form" :title="__('Search %Community% %Topics%')">
        <form method="GET" action="{{ $group !== null ? route('group.board_search.in_group', $group) : route('group.board_search.topics') }}">
            <table>
                <tr>
                    <th><label for="keyword">{{ __('Keyword') }}</label></th>
                    <td><input type="text" class="input_text" id="keyword" name="keyword" value="{{ $keyword }}"></td>
                </tr>
                @if ($group !== null)
                    <tr>
                        <th><label for="target">{{ __('Search target') }}</label></th>
                        <td>
                            <select id="target" name="target">
                                <option value="in_community" @selected(! $all)>{{ __('In this %community%') }}</option>
                                <option value="all" @selected($all)>{{ __('All %communities%') }}</option>
                            </select>
                        </td>
                    </tr>
                @endif
                <tr>
                    <th><label for="type">{{ __('Type') }}</label></th>
                    <td>
                        <select id="type" name="type">
                            @foreach ($types as $choice)
                                <option value="{{ $choice }}" @selected($type === $choice)>{{ $choice === 'event' ? __('Event') : __('%Topic%') }}</option>
                            @endforeach
                        </select>
                    </td>
                </tr>
            </table>

            <div class="operation">
                <ul class="moreInfo button">
                    <li><input type="submit" class="input_submit" value="{{ __('Search') }}"></li>
                </ul>
            </div>
        </form>
    </x-classic.parts>

    @if ($results->isEmpty())
        <x-classic.parts id="searchCommunityTopicResult" name="box" :title="__('Search Results')">
            <div class="body">{{ $type === 'event' ? __('Your search queries did not match any %community% events.') : __('Your search queries did not match any %community% %topics%.') }}</div>
        </x-classic.parts>
    @else
        @php
            $items = $results->map(fn ($entry) => [
                'url' => route($type === 'event' ? 'group.events.show' : 'group.topics.show', $entry),
                'file' => $entry->group->image,
                'name' => $entry->name,
                'rows' => [
                    ['caption' => $type === 'event' ? __('Event Name') : __('%Topic% Name'), 'value' => $entry->name],
                    ['caption' => __('%Community% Name'), 'value' => $entry->group->name],
                    ['caption' => __('Body'), 'value' => \App\Support\BodyRenderer::plainText($entry->body, $entry->format)],
                    ['caption' => __('Updated at'), 'value' => \App\Support\LocalizedDate::dateTime($entry->bumped_at)],
                ],
            ])->all();
        @endphp
        <x-classic.parts id="searchResultCommunityTopic" name="searchResultList" :title="__('Search Results')">
            <x-classic.search-result-list :items="$items" :paginator="$results" />
        </x-classic.parts>
    @endif
@endsection
