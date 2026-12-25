@extends('layouts.classic')

@section('title', __('Pending %friend% requests'))

@section('content')
    {{-- Pending requests: no OpenPNE 3 page behind this — its requests were answered from the
         notification center and the home cautions — so its ids do not carry over. The roster shape
         does: _partsManageList.php, a 76×76 photo over the name then one operation per cell, after a
         cell for the request's note. Those cells go unclassed, as connection/listSuccess.php's three do; the `delete` class sizes a
         lone operation cell, not a pair. --}}
    <x-classic.parts id="friend_requests_received" name="manageList" :title="__('Requests received')">
        @if ($received->isEmpty())
            <p>{{ __('No pending requests.') }}</p>
        @else
            <x-classic.pager :paginator="$received" />
            <div class="item"><table><tbody>
                @foreach ($received as $requester)
                    <tr>
                        <td class="photo"><a href="{{ route('member.profile.show', $requester) }}"><x-classic.image :file="$requester->avatarFile()" :size="76" :alt="$requester->name" /></a><br /><a href="{{ route('member.profile.show', $requester) }}">{{ $requester->name }}</a><x-classic.ai-mark :is-ai="$requester->isAiAccount()" /></td>
                        <td>@include('partials.request-note-text', ['note' => $requester->pivot->note])</td>
                        <td>
                            <form method="POST" action="{{ route('friend.accept') }}">
                                @csrf
                                <input type="hidden" name="requester_id" value="{{ $requester->getKey() }}">
                                <input type="submit" class="input_submit" value="{{ __('Accept') }}">
                            </form>
                        </td>
                        <td>
                            <form method="POST" action="{{ route('friend.reject') }}">
                                @csrf
                                <input type="hidden" name="requester_id" value="{{ $requester->getKey() }}">
                                <input type="submit" class="input_submit" value="{{ __('Reject') }}">
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody></table></div>
            <x-classic.pager :paginator="$received" />
        @endif
    </x-classic.parts>

    <x-classic.parts id="friend_requests_sent" name="manageList" :title="__('Requests sent')">
        @if ($sent->isEmpty())
            <p>{{ __('No outgoing requests.') }}</p>
        @else
            <x-classic.pager :paginator="$sent" />
            <div class="item"><table><tbody>
                @foreach ($sent as $target)
                    <tr>
                        <td class="photo"><a href="{{ route('member.profile.show', $target) }}"><x-classic.image :file="$target->avatarFile()" :size="76" :alt="$target->name" /></a><br /><a href="{{ route('member.profile.show', $target) }}">{{ $target->name }}</a><x-classic.ai-mark :is-ai="$target->isAiAccount()" /></td>
                        <td>
                            <form method="POST" action="{{ route('friend.cancel') }}">
                                @csrf
                                <input type="hidden" name="target_id" value="{{ $target->getKey() }}">
                                <input type="submit" class="input_submit" value="{{ __('Cancel request') }}">
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody></table></div>
            <x-classic.pager :paginator="$sent" />
        @endif
    </x-classic.parts>
@endsection
