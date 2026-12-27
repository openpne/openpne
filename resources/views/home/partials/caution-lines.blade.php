{{-- The home cautions: OpenPNE 3's `information` parts customizations on member/homeSuccess.
     It hung every one of them off the end of the informationBox body, ordered by sorting the
     customize attribute names — the order they are written in here. Each line keeps its own
     OpenPNE 3 partial's markup, differences included. Renders nothing when there is none. --}}
@php
    $adminTransferGroups = $adminTransferGroups ?? [];
    $pendingJoinGroups = $pendingJoinGroups ?? [];
    $friendRequests = $unread['friendRequests'] ?? 0;
    $unreadMessages = $unreadMessages ?? 0;
@endphp
@includeWhen(($passwordHelpNotice['kind'] ?? null) === 'held', 'partials.password-help-notice', ['notice' => $passwordHelpNotice ?? null])
{{-- Not of OpenPNE 3, where a mail always reached the member. --}}
@if ($passwordUnprepared ?? false)
    <p class="caution">
        {{ __('No mail reaches you from this site. Without a password reset code or a helper you could not set a new password by yourself.') }}
        <a href="{{ route('member.config', ['category' => 'passwordHelp']) }}">{{ __('Prepare now') }}</a>
    </p>
@endif

{{-- One line per community awaiting the viewer's admin-transfer decision, each linking
     to that community's home where the accept/reject banner lives (OpenPNE 3
     _cautionAboutChangeAdminRequest, which pointed at the removed confirmation center). --}}
@foreach ($adminTransferGroups as $nominatingGroup)
    <p class="caution">
        {{ __('The administrator of :name asks you to take over the administration.', ['name' => $nominatingGroup->name]) }}
        <a href="{{ route('group.show', $nominatingGroup) }}">{{ $nominatingGroup->name }}</a>
    </p>
@endforeach

{{-- _cautionAboutCommunityMemberPre: OpenPNE 3 summed the requests into one line for the
     confirmation center; each group's pending page is its own line here, the link naming
     the group so no two read alike. --}}
@foreach ($pendingJoinGroups as $awaitingGroup)
    <p class="caution">
        {{ __("You've gotten :count %community% joining requests", ['count' => $awaitingGroup->applicants_count]) }}
        <a href="{{ route('group.members.pending', $awaitingGroup) }}">{{ __('Check requests for :name', ['name' => $awaitingGroup->name]) }}</a>
    </p>
@endforeach

{{-- _cautionAboutFriendPre, sent to the pending-request screen the confirmation center
     became. --}}
@if ($friendRequests)
    <p class="caution">
        {{ __("You've gotten :count %friend% requests", ['count' => $friendRequests]) }}
        <a href="{{ route('friend.requests') }}">{{ __('Check requests') }}</a>
    </p>
@endif

{{-- opMessagePlugin _unreadMessage. --}}
@if ($unreadMessages)
    <ul class="cautionList"><li>★<span class="caution">{{ __('There are new :count messages!', ['count' => $unreadMessages]) }}</span> <a href="{{ route('message.index') }}"><strong>{{ __('Read messages') }}</strong></a></li></ul>
@endif
