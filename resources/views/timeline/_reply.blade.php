{{-- One reply row (OpenPNE 3 timelineCommentTemplate). Also rendered on its own — by the replies
     fragment and by the JSON a posted reply answers with — so it reads nothing but $reply, who is
     looking and the reaction data, and pushes no @once asset of its own. --}}
@php($canDelete = \App\Features\Timeline\TimelineAccess::offersDelete(auth()->user(), $reply))
<div class="timeline-post-comment" data-timeline-id="{{ $reply->getKey() }}">
    <a name="timeline-{{ $reply->getKey() }}"></a>
    @if ($canDelete)
        @include('timeline._delete-dialog', ['post' => $reply, 'ajaxDelete' => true])
    @endif
    <div class="timeline-post-comment-member-image">
        <a href="{{ route('member.profile.show', $reply->member) }}" title="{{ $reply->member->name }}"><x-classic.image :file="$reply->member->avatarFile()" :size="48" :display="36" :alt="$reply->member->name" /></a>
    </div>
    <div class="timeline-post-comment-content">
        <div class="timeline-post-comment-name-and-body">
            <a class="screen-name" href="{{ route('member.profile.show', $reply->member) }}">{{ $reply->member->name }}</a><x-classic.ai-mark :is-ai="$reply->member->isAiAccount()" />
            <span class="timeline-post-comment-body"><x-timeline-body :post="$reply" /></span>
            <x-link-card :record="$reply" />
        </div>
        <div class="timeline-post-comment-control">
            @if (\App\Features\Timeline\TimelineAccess::offersEdit(auth()->user(), $reply))
                <a href="{{ route('timeline.edit', $reply) }}">{{ __('Edit') }}</a> |
            @endif
            @if ($canDelete)
                <a class="timeline-post-delete-confirm-link" href="{{ route('timeline.delete.show', $reply) }}" data-dialog="timeline-post-delete-confirm-{{ $reply->getKey() }}">{{ __('Delete') }}</a> |
            @endif
            <x-timeline-timestamp :date="$reply->created_at" />@if ($reply->edited_at) ({{ __('Edited') }})@endif
        </div>
        <x-classic.reactions :item="$reply" :chips="$timelineReactions[$reply->getKey()] ?? []" :friends="$timelineFriendReactors[$reply->getKey()] ?? []" :vocabulary="$reactionVocabulary" route="timeline.reactions" :params="$reply" :can-react="true" :can-list="true" />
    </div>
</div>
