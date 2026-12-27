@extends('layouts.classic')

@section('title', $title)

@section('content')
    @php($manageUrl = route('group.members.manage', ['group' => $group->getKey()] + ($page > 1 ? ['page' => $page] : [])))
    {{-- One blade for four confirmations, so the kind and id come from the controller: OpenPNE 3
         asked the drop / demote questions with the yesNo kind (statement, then one li per answer,
         the "no" a GET form back to the roster) and the appoint / take-over ones with the form
         kind (the question is the form's .block). --}}
    <x-classic.parts :id="$boxId" :name="$boxKind" :title="$title">
        @if ($boxKind === 'yesNo')
            <div class="block">{{ $message }}</div>
            @if ($detail !== null)
                <div class="block">{{ $detail }}</div>
            @endif
            <div class="operation">
                <ul class="moreInfo button">
                    <li>
                        <form method="POST" action="{{ $actionUrl }}">
                            @csrf
                            <input type="hidden" name="id" value="{{ $group->getKey() }}">
                            <input type="hidden" name="member_id" value="{{ $target->getKey() }}">
                            <input type="hidden" name="page" value="{{ $page }}">
                            <input type="submit" class="input_submit" value="{{ $submitLabel }}">
                        </form>
                    </li>
                    <li>
                        {{-- A GET form replaces its action's query with its fields, so the page rides as one. --}}
                        <form method="get" action="{{ route('group.members.manage', $group) }}">
                            @if ($page > 1)
                                <input type="hidden" name="page" value="{{ $page }}">
                            @endif
                            <input type="submit" class="input_submit" value="{{ __('No') }}">
                        </form>
                    </li>
                </ul>
            </div>
        @else
            <form method="POST" action="{{ $actionUrl }}">
                @csrf
                <input type="hidden" name="id" value="{{ $group->getKey() }}">
                <input type="hidden" name="member_id" value="{{ $target->getKey() }}">
                <input type="hidden" name="page" value="{{ $page }}">
                {{-- OpenPNE 3's appoint/take-over forms: the nominee as the table's firstRow (photo +
                     nickname, both linking to the profile). They pass no body option (no .block);
                     the question is an addition. --}}
                <table>
                    <tr>
                        <th>{{ __('Photo') }}</th>
                        <td><a href="{{ route('member.profile.show', $target) }}"><x-classic.image :file="$target->avatarFile()" :size="76" :alt="$target->name" /></a> </td>
                    </tr>
                    <tr>
                        <th>{{ __('%Nickname%') }}</th>
                        <td><a href="{{ route('member.profile.show', $target) }}">{{ $target->name }}</a><x-classic.ai-mark :is-ai="$target->isAiAccount()" /></td>
                    </tr>
                    @if ($noteForm !== null)
                        @include('partials.request-note-field', ['form' => $noteForm])
                    @endif
                </table>
                <p>{{ $message }}</p>
                <div class="operation">
                    <ul class="moreInfo button">
                        <li><input type="submit" class="input_submit" value="{{ $submitLabel }}"></li>
                        <li><a href="{{ $manageUrl }}">{{ __('Cancel') }}</a></li>
                    </ul>
                </div>
            </form>
        @endif
    </x-classic.parts>
@endsection
