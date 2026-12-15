{{-- OpenPNE 3 timelineAll (_timelineAll): the client-side JS stream is replaced by the Classic
     timeline's server-rendered _post rows; only the wrapper id/class is kept as the custom-CSS seam.
     Like diaryMyList, the frame and post link always render — the box is never empty for a member. --}}
@include('timeline._stylesheets')
@include('timeline._scripts')
<div class="dparts homeAllTimeline"@if ($partId !== null) id="{{ $partId }}"@endif><div class="parts">
    <div class="partsHeading"><h3>{{ __("All members' %activity%") }}</h3></div>
    @php($canPost = \App\Features\Timeline\TimelinePosting::enabled())
    {{-- The no-JS compose path; classic-timeline-compose.js swaps it for the inline form. --}}
    @if ($canPost)
        <p data-timeline-compose-fallback><a href="{{ route('timeline.new') }}">{{ __('%Post_activity%') }}</a></p>
    @endif
    <div class="timeline" data-timeline-container @if ($pollUrl !== null) data-timeline-poll="{{ $pollUrl }}" data-timeline-poll-arrived="{{ __('New posts arrived.') }}" data-timeline-poll-keep="{{ $limit }}" data-timeline-poll-older="{{ route('timeline.index.rows', ['per_page' => $limit]) }}" @endif>
        @include('timeline._compose', ['returnTo' => 'home', 'canPost' => $canPost])
        <div id="timeline-list">
            @foreach ($posts as $post)
                @include('timeline._post', ['post' => $post, 'canPost' => $canPost])
            @endforeach
        </div>
        @if ($olderCursor !== null || $pollUrl !== null)
            @include('timeline._loadmore', ['nextUrl' => $olderCursor === null ? '' : route('timeline.index.rows', ['before' => $olderCursor, 'per_page' => $limit])])
        @endif
    </div>
</div></div>
