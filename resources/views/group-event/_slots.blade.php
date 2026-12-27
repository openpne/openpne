{{-- OpenPNE 3 had no slots. Each has a form of its own, as the comment form requires a comment. --}}
<x-classic.parts id="communityEventSlots" name="listBox" :title="__('Slots')">
    <table>
        @foreach ($slots as $slot)
            @php($isMine = $isParticipant && $slotId === $slot['id'])
            @php($waitsHere = ! $isParticipant && $waitingSlotId === $slot['id'])
            @php($slotFull = $slot['capacity'] !== null && $slot['participantCount'] >= $slot['capacity'])
            <tr>
                <th>{{ $slot['name'] }}</th>
                <td>
                    {{ $slot['participantCount'] }}@if ($slot['capacity'] !== null) / {{ $slot['capacity'] }}@endif
                    @if ($slot['waitingCount'] > 0)
                        ({{ __('Waiting list') }}: {{ $slot['waitingCount'] }})
                    @endif
                    @if ($isMine)
                        <br>{{ __('You are taking part in this slot.') }}
                    @elseif ($waitsHere && $slotFull && ! $isClosed && ! $isExpired && $waitingPosition !== null)
                        <br>{{ __('You are number :position on the waiting list. When a place opens on your turn, you take part at once and are told so.', ['position' => $waitingPosition]) }}
                    @endif
                    @if ($canComment && ! $isClosed && ! $isExpired && ! $isMine)
                        @php([$route, $label] = match (true) {
                            ! $slotFull => ['group.events.participation.store', $isParticipant ? __('Change to this slot') : __('Participate in this slot')],
                            $isParticipant => [null, null],
                            $waitsHere => ['group.events.waiting.delete', __('Leave the waiting list')],
                            ! $acceptsWaiting => [null, null],
                            default => ['group.events.waiting.store', __('Join the waiting list')],
                        })
                        @if ($route !== null)
                            <form action="{{ route($route, $event) }}" method="post">
                                @csrf
                                <input type="hidden" name="slot_id" value="{{ $slot['id'] }}">
                                <input class="input_submit" type="submit" value="{{ $label }}" aria-label="{{ $label }}: {{ $slot['name'] }}">
                            </form>
                        @endif
                    @endif
                </td>
            </tr>
        @endforeach
    </table>
</x-classic.parts>
