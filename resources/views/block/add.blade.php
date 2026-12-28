@extends('layouts.classic')

@section('title', __('Block'))

@section('content')
    {{-- Block is new since OpenPNE 3, so the confirm page follows the hand-written box + .block
         confirm shape of OpenPNE 3's diary/message deleteConfirmSuccess.php (their .block is
         deliberately not .body: OpenPNE 3 ships no .box .block rule, so the confirm body renders
         unpadded) under the OpenPNE id. --}}
    <x-classic.parts id="block_add" name="box" :title="__('Block')">
        <div class="block">
            <p>{{ __('Block :name?', ['name' => $target->name]) }}</p>
            @if ($target->isAiAccount())
                <p>{{ __('Blocking an AI account blocks only that account, not the member who owns it.') }}</p>
            @elseif ($explainsAi)
                <p>{{ __('Blocking a member also blocks all of their AI accounts, including ones they create later. Your own AI accounts block them too.') }}</p>
            @endif
            <form method="POST" action="{{ route('block.add') }}">
                @csrf
                <input type="hidden" name="target_id" value="{{ $target->getKey() }}">
                <div class="operation">
                    <ul class="moreInfo button">
                        <li><input type="submit" class="input_submit" value="{{ __('Block') }}"></li>
                        <li><a href="{{ route('block.list') }}">{{ __('Cancel') }}</a></li>
                    </ul>
                </div>
            </form>
        </div>
    </x-classic.parts>
@endsection
