{{-- A single timeline post row, shared by the timeline screens and gadgets. OpenPNE 3 builds this
     DOM client-side (timelineTemplate); the Classic adapter renders the same shape server-side.
     The first control div always renders (OpenPNE 3 emits it empty for a public post); its visibility
     span shows OpenPNE 3's friend/private callouts plus Open, an audience OpenPNE 3 lacks and a
     member should see named. The delete control shows on the viewer's own posts, and on
     every row for an administrator.

     $thread marks the one row that *is* the thread page: it carries the replies of its $window and
     no way to add one, because the page's own reply form below it is that. Everywhere else the row
     carries the tail of the thread and an inline form. Both offer the earlier replies past what they
     carry. --}}
@php($thread ??= false)
@php($canDelete = \App\Features\Timeline\TimelineAccess::offersDelete(auth()->user(), $post))
@php($canEdit = \App\Features\Timeline\TimelineAccess::offersEdit(auth()->user(), $post))
<div class="timeline-post" data-timeline-id="{{ $post->getKey() }}">
    <a name="timeline-{{ $post->getKey() }}"></a>
    @if ($canDelete)
        @include('timeline._delete-dialog', ['post' => $post, 'ajaxDelete' => ! $thread])
    @endif
    <div class="timeline-post-member-image">
        <a href="{{ route('member.profile.show', $post->member) }}" title="{{ $post->member->name }}"><x-classic.image :file="$post->member->avatarFile()" :size="48" :alt="$post->member->name" /></a>
    </div>
    <div class="timeline-post-content">
        <div class="timeline-member-name">
            <a class="screen-name" href="{{ route('member.profile.show', $post->member) }}">{{ $post->member->name }}</a><x-classic.ai-mark :is-ai="$post->member->isAiAccount()" />
        </div>
        <div class="timeline-post-body" id="timeline-post-body-{{ $post->getKey() }}"><x-timeline-body :post="$post" /></div>
        <x-link-card :record="$post" />
        @foreach (\App\Files\PostAttachments::of($post)['images'] as $image)
            @if ($image->file)
                {{-- OpenPNE 3's lightbox link around the thumbnail; the href is the full-size file. --}}
                <a href="{{ $image->file->url() }}" rel="lightbox"><div><img class="timeline-post-image" src="{{ $image->file->thumbnailUrl(600, 600) }}" alt="{{ __('Image') }} {{ $image->number }}"></div></a>
            @endif
        @endforeach
        @include('group-topic._files', ['images' => $post->images])
        <div class="timeline-post-control">
            @if ($post->visibility !== \App\Support\Visibility::Members)
                <span class="public-flag">{{ __('Visibility') }}:{{ __($post->visibility->label()) }}</span>
            @endif
        </div>
        <div class="timeline-post-control">
            {{-- Every control below is a working link or a working form on its own; the script only
                 keeps the reader on the page. The anchor lands on the reply form: viewing a thread
                 is what admits replying to it. On the thread it is a bare fragment, since the page's address
                 may name a reply and a full one would load the page anew and drop a draft. --}}
            @php($canPost ??= \App\Features\Timeline\TimelinePosting::enabled())
            @if ($canPost)
                <a class="timeline-comment-link" href="{{ $thread ? '' : route('timeline.show', $post) }}#timeline-reply-form">{{ __('Post comment') }}</a>
            @endif
            @if ($canEdit)
                @if ($canPost) | @endif<a href="{{ route('timeline.edit', $post) }}">{{ __('Edit') }}</a>
            @endif
            @if ($canDelete)
                @if ($canPost) | @endif<a class="timeline-post-delete-confirm-link" href="{{ route('timeline.delete.show', $post) }}" data-dialog="timeline-post-delete-confirm-{{ $post->getKey() }}">{{ __('Delete') }}</a>
            @endif
            @if ($canPost || $canDelete) | @endif<a href="{{ route('timeline.show', $post) }}"><x-timeline-timestamp :date="$post->created_at" /></a>@if ($post->edited_at) ({{ __('Edited') }})@endif
            <x-classic.reactions :item="$post" :chips="$timelineReactions[$post->getKey()] ?? []" :friends="$timelineFriendReactors[$post->getKey()] ?? []" :vocabulary="$reactionVocabulary" route="timeline.reactions" :params="$post" :can-react="true" :can-list="true" />

            @php($earlier = $thread ? $window->earlier : ($post->replies_count > \App\Features\Timeline\Queries\RecentReplies::LIMIT && $post->recentReplies->isNotEmpty() ? 'before-'.$post->recentReplies->first()->getKey() : null))
            @if ($earlier !== null)
                <a id="timeline-comment-loadmore-{{ $post->getKey() }}" class="timeline-comment-loadmore"{!! $thread ? ' style="display: block"' : '' !!} href="{{ route('timeline.show', ['timelinePost' => $post, 'replies' => $earlier]) }}"
                   data-timeline-id="{{ $post->getKey() }}" data-replies-url="{{ route('timeline.replies', ['timelinePost' => $post, 'replies' => $earlier]) }}"><i class="icon-comment"></i>&nbsp;{{ __('See earlier comments') }}<span id="timeline-comment-loader-{{ $post->getKey() }}" class="timeline-comment-loader"><img src="{{ asset('images/ajax-loader.gif') }}" alt=""></span></a>
            @endif

            <div class="timeline-post-comments" id="commentlist-{{ $post->getKey() }}"{!! $thread ? ' data-timeline-thread' : '' !!}>
                @foreach ($thread ? $post->replies : $post->recentReplies as $reply)
                    @include('timeline._reply', ['reply' => $reply])
                @endforeach
                @if (! $thread && $canPost)
                    <form method="POST" action="{{ route('timeline.reply.store', $post) }}" id="timeline-post-comment-form-{{ $post->getKey() }}" class="timeline-post-comment-form"
                          data-timeline-reply data-error-text="{{ __('Failed to post.') }}">
                        @csrf
                        <input type="text" name="body" class="timeline-post-comment-form-input" id="comment-textarea-{{ $post->getKey() }}" data-timeline-id="{{ $post->getKey() }}" aria-label="{{ __('Post comment') }}">
                        <button type="submit" class="btn btn-primary btn-mini timeline-comment-button">{{ __('Post') }}</button>
                    </form>
                    <div id="timeline-post-comment-form-loader-{{ $post->getKey() }}" class="timeline-post-comment-form-loader" role="status"><img src="{{ asset('images/ajax-loader.gif') }}" alt="{{ __('Sending') }}"></div>
                    <div id="timeline-post-comment-form-error-{{ $post->getKey() }}" class="timeline-post-comment-form-loader" role="alert"></div>
                @endif
            </div>
            @if ($thread && $window->later !== null)
                <a class="timeline-comment-loadmore timeline-comment-loadlater" style="display: block" href="{{ route('timeline.show', ['timelinePost' => $post, 'replies' => $window->later]) }}"
                   data-timeline-id="{{ $post->getKey() }}" data-replies-url="{{ route('timeline.replies', ['timelinePost' => $post, 'replies' => $window->later]) }}"><i class="icon-comment"></i>&nbsp;{{ __('See later comments') }}<span class="timeline-comment-loader"><img src="{{ asset('images/ajax-loader.gif') }}" alt=""></span></a>
            @endif
        </div>
    </div>
</div>
