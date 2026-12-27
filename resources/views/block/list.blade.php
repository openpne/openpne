@extends('layouts.classic')

@section('title', __('Blocked members'))

{{-- OpenPNE 3 kept access block as a member-config category, so the page sits beside the others
     in the category nav (layoutB) rather than on its own. --}}
@section('sidemenu')
    <x-member.config-sidemenu :current="App\Features\Member\MemberConfigCategory::AccessBlock" />
@endsection

@section('content')
    {{-- Block is new since OpenPNE 3 (OpenPNE 3 kept access block as a member-config category), so these
         boxes carry no OpenPNE 3 kind or id to restore. --}}
    @if (\App\Support\Feature::Block->enabled())
        <x-classic.parts id="block_add" :title="__('Block a member')">
            <form method="GET" action="{{ route('block.add.show') }}">
                <label for="block_member_id">{{ __('Member ID') }}</label>
                <input type="number" class="input_text" name="id" id="block_member_id" min="1" required>
                <input type="submit" class="input_submit" value="{{ __('Block') }}">
            </form>
            <p class="help">{{ __('The member ID is the number at the end of the member page URL.') }}</p>
            @if ($explainsAi)
                <p class="help">{{ __('Blocking a member also blocks all of their AI accounts, including ones they create later. Your own AI accounts block them too.') }}</p>
                <p class="help">{{ __('Blocking an AI account blocks only that account, not the member who owns it.') }}</p>
            @endif
        </x-classic.parts>
    @endif

    <x-classic.parts id="block_list" :title="__('Blocked members')">
        @if ($blocks->isEmpty())
            <p>{{ __('No blocked members.') }}</p>
        @else
            @unless (\App\Support\Feature::Block->enabled())
                <p>{{ __('You cannot block anyone on this site right now, so a block you lift cannot be put back.') }}</p>
            @endunless
            <x-classic.pager :paginator="$blocks" />
            <ul class="blockList">
                @foreach ($blocks as $blocked)
                    <li>
                        <span class="memberName">{{ $blocked->name }}</span><x-classic.ai-mark :is-ai="$blocked->isAiAccount()" />
                        <a href="{{ route('block.remove.show', $blocked) }}">{{ __('Unblock') }}</a>
                    </li>
                @endforeach
            </ul>
            <x-classic.pager :paginator="$blocks" />
        @endif
    </x-classic.parts>
@endsection
