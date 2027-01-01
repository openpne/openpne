<?php

namespace App\Features\Timeline;

use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationSubject;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Features\Notifications\ConsumeNotificationRows;
use App\Features\Notifications\NotificationTarget;
use App\Features\Post\Actions\DeletePost;
use App\Features\Post\Actions\EditWords;
use App\Features\Post\Exceptions\PostActionException;
use App\Features\Post\PostAccess;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Features\Reactions\ReactionVocabulary;
use App\Features\Stickers\WordSticker;
use App\Features\Timeline\Actions\CreateReply;
use App\Features\Timeline\Actions\CreateTimelinePost;
use App\Features\Timeline\Queries\ClassicRowReactions;
use App\Features\Timeline\Queries\FriendFeed;
use App\Features\Timeline\Queries\HomeFeed;
use App\Features\Timeline\Queries\MemberTimeline;
use App\Features\Timeline\Queries\MentionCandidates;
use App\Features\Timeline\Queries\RecentReplies;
use App\Features\Timeline\Queries\RowsPage;
use App\Features\Timeline\Queries\ShowTimelinePost;
use App\Features\Timeline\Queries\TagFeed;
use App\Features\Timeline\Serializers\TimelinePostSerializer;
use App\Http\Controllers\Concerns\RespondsWithSurface;
use App\Http\Controllers\Controller;
use App\Http\Requests\Timeline\StoreReplyRequest;
use App\Http\Requests\Timeline\StoreTimelinePostRequest;
use App\Http\Requests\Timeline\UpdateTimelinePostRequest;
use App\LinkCard\LinkCardSync;
use App\Models\Member;
use App\Models\Sticker;
use App\Models\TimelinePost;
use App\Support\SentOnce;
use App\Support\Stream\StreamCursor;
use App\Support\Stream\StreamPage;
use App\Support\Stream\StreamProps;
use App\Support\Stream\StreamRequest;
use App\Support\SurfaceResolver;
use App\Support\Visibility;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Inertia\ScrollMetadata;
use Inertia\ScrollProp;

class TimelineController extends Controller
{
    use RespondsWithSurface;

    /** The most new posts the Modern line counts; at it, the line says "or more". */
    public const NEWER_COUNT_CAP = 100;

    public function index(Request $request, HomeFeed $query, RecentReplies $recentReplies, ReactionAggregates $reactions, ClassicRowReactions $rowReactions): View|InertiaResponse|RedirectResponse
    {
        if ($redirect = StreamRequest::legacyPageRedirect($request)) {
            return $redirect;
        }
        $viewer = $this->viewer();
        $before = StreamRequest::before($request);
        $page = $query($viewer, $before, StreamRequest::rows($request, RowsPage::DEFAULT));
        $pollUrl = $this->pollUrl($page, $before, 'timeline.index.rows');

        return $this->feed($request, 'all', $page, $before, $pollUrl, $pollUrl, $recentReplies, $reactions, $rowReactions);
    }

    /**
     * The viewer's own posts and their friends', as OpenPNE 3's friend/showActivity listed them. Modern
     * reaches it by the feed's tabs, Classic from the home's friend activity box as OpenPNE 3 did.
     */
    public function friend(Request $request, FriendFeed $query, RecentReplies $recentReplies, ReactionAggregates $reactions, ClassicRowReactions $rowReactions): View|InertiaResponse|RedirectResponse
    {
        if ($redirect = StreamRequest::legacyPageRedirect($request)) {
            return $redirect;
        }
        $viewer = $this->viewer();
        $before = StreamRequest::before($request);
        $floor = FriendFeed::pollFloor();
        $page = $query($viewer, $before, StreamRequest::rows($request, RowsPage::DEFAULT));
        $classicPollUrl = $before === null ? route('timeline.friend.rows', ['after' => (string) FriendFeed::pollStart($page, RowsPage::DEFAULT, $floor)]) : null;

        return $this->feed($request, 'friends', $page, $before, $classicPollUrl, $this->pollUrl($page, $before, 'timeline.friend.rows'), $recentReplies, $reactions, $rowReactions);
    }

    /**
     * @param  'all'|'friends'  $variant
     * @param  StreamPage<TimelinePost>  $page
     */
    private function feed(Request $request, string $variant, StreamPage $page, ?StreamCursor $before, ?string $classicPollUrl, ?string $modernPollUrl, RecentReplies $recentReplies, ReactionAggregates $reactions, ClassicRowReactions $rowReactions): View|InertiaResponse
    {
        $viewer = $this->viewer();
        $screen = $variant === 'friends' ? 'timeline.friend' : 'timeline.index';

        return $this->respondWith($request, 'timeline', [
            SurfaceResolver::CLASSIC => fn () => view('timeline.index', [
                'viewer' => $viewer,
                'variant' => $variant,
                'posts' => $this->withInlineReplies($page, $recentReplies)->rows,
                ...$rowReactions($viewer, $page->rows),
                ...$this->streamLinks($page, $before, $screen, $screen.'.rows'),
                'pollUrl' => $classicPollUrl,
            ]),
            SurfaceResolver::MODERN => fn () => Inertia::render('timeline/index', [
                'variant' => $variant,
                'posts' => $this->stream($page, $before, $viewer, $reactions),
                'reactionVocabulary' => ReactionVocabulary::offered(),
                'streamGeneration' => StreamProps::generation(),
                'headUrl' => $before === null ? null : route($screen),
                'pollUrl' => $modernPollUrl,
                'canPost' => TimelinePosting::enabled(),
            ]),
        ]);
    }

    public function member(Request $request, MemberTimeline $query, Member $member, RecentReplies $recentReplies, ReactionAggregates $reactions, ClassicRowReactions $rowReactions): View|InertiaResponse|RedirectResponse
    {
        $viewer = $this->viewer();
        // The subject first: a blocked viewer gets the uniform 404 before any redirect could say the member exists.
        $owner = $this->memberSubject($member);
        if ($redirect = StreamRequest::legacyPageRedirect($request)) {
            return $redirect;
        }
        $before = StreamRequest::before($request);
        $page = $query($viewer, $owner, $before, StreamRequest::rows($request, RowsPage::DEFAULT));

        return $this->respondWith($request, 'timeline', [
            SurfaceResolver::CLASSIC => fn () => view('timeline.member', [
                'owner' => $owner,
                'posts' => $this->withInlineReplies($page, $recentReplies)->rows,
                ...$rowReactions($viewer, $page->rows),
                ...$this->streamLinks($page, $before, 'timeline.member', 'timeline.member.rows', ['member' => $owner]),
                'pollUrl' => $this->pollUrl($page, $before, 'timeline.member.rows', ['member' => $owner]),
            ]),
            SurfaceResolver::MODERN => function () use ($owner, $viewer, $page, $before, $reactions) {
                // The owner ref draws the chrome's scope avatar (Modern only, so Classic pays nothing).
                $owner->loadMissing('avatar.file');

                return Inertia::render('timeline/member', [
                    'owner' => MemberRefSerializer::ref($owner),
                    'isOwner' => $viewer->is($owner),
                    'canPost' => TimelinePosting::enabled(),
                    'posts' => $this->stream($page, $before, $viewer, $reactions),
                    'reactionVocabulary' => ReactionVocabulary::offered(),
                    'streamGeneration' => StreamProps::generation(),
                    'headUrl' => $before === null ? null : route('timeline.member', ['member' => $owner]),
                    'pollUrl' => $this->pollUrl($page, $before, 'timeline.member.rows', ['member' => $owner]),
                ]);
            },
        ]);
    }

    /**
     * One hashtag's feed. The tag arrives percent-decoded from the route and is normalized by the
     * query, so `#Tag` and `#ＴＡＧ` reach the same page; the normalized form is what the page shows,
     * since that is the topic the reader is actually on.
     */
    public function tag(Request $request, string $tag, TagFeed $query, RecentReplies $recentReplies, ReactionAggregates $reactions, ClassicRowReactions $rowReactions): View|InertiaResponse|RedirectResponse
    {
        if ($redirect = StreamRequest::legacyPageRedirect($request)) {
            return $redirect;
        }
        $viewer = $this->viewer();
        $normalized = HashtagParser::normalize($tag);
        $before = StreamRequest::before($request);
        $page = $query($viewer, $tag, $before, StreamRequest::rows($request, RowsPage::DEFAULT));

        return $this->respondWith($request, 'timeline', [
            SurfaceResolver::CLASSIC => fn () => view('timeline.tag', [
                'viewer' => $viewer,
                'tag' => $normalized,
                'posts' => $this->withInlineReplies($page, $recentReplies)->rows,
                ...$rowReactions($viewer, $page->rows),
                ...$this->streamLinks($page, $before, 'timeline.tag', 'timeline.tag.rows', ['tag' => $normalized]),
                'pollUrl' => $this->pollUrl($page, $before, 'timeline.tag.rows', ['tag' => $normalized]),
            ]),
            SurfaceResolver::MODERN => fn () => Inertia::render('timeline/tag', [
                'tag' => $normalized,
                'posts' => $this->stream($page, $before, $viewer, $reactions),
                'reactionVocabulary' => ReactionVocabulary::offered(),
                'streamGeneration' => StreamProps::generation(),
                'headUrl' => $before === null ? null : route('timeline.tag', ['tag' => $normalized]),
                'pollUrl' => $this->pollUrl($page, $before, 'timeline.tag.rows', ['tag' => $normalized]),
            ]),
        ]);
    }

    public function show(Request $request, int $timelinePost, ShowTimelinePost $query, LinkCardSync $linkCards, ConsumeNotificationRows $feedRows, ReactionAggregates $reactions, ClassicRowReactions $rowReactions): View|InertiaResponse|RedirectResponse
    {
        $viewer = $this->viewer();
        $post = $query($viewer, $timelinePost);
        abort_if($post === null, 404);

        // A reply permalink re-centered to its thread root: a thread has one address, opened here
        // at that reply.
        if ($post->getKey() !== $timelinePost) {
            return redirect()->to(ReplyWindow::address(TimelinePost::query()->findOrFail($timelinePost)));
        }

        // ShowTimelinePost already gated the block (null → 404 above); record what the page is
        // about for the Classic localNav.
        $this->markLocalNavSubject($post->member);
        // Every relation a reply renders is loaded here: leaving one out costs a query per reply,
        // and an images load that comes back empty still costs it.
        $window = $this->replyWindow($request, $post);
        // The thread, not only its root — a reply is a body of its own, read on this page — and
        // placed after the reply-permalink redirect, so a request that never renders queues nothing.
        $linkCards->ensure($post);
        // Two calls rather than one over a combined collection: `prepend` on a loaded relation
        // mutates it in place, which put the root into the page's own reply list.
        $linkCards->ensureAll($post->replies);
        // The replies drawn here and no others: a row about a reply is spent by reading the page
        // that reply is on.
        $feedRows->markTargetsRead(
            (int) $viewer->getKey(),
            NotificationTarget::timelinePost((int) $post->getKey()),
            ...self::targets($window),
        );

        return $this->respondWith($request, 'timeline', [
            SurfaceResolver::CLASSIC => fn () => view('timeline.show', ['post' => $post, 'window' => $window, ...$rowReactions($viewer, [$post])]),
            SurfaceResolver::MODERN => function () use ($request, $post, $window, $viewer, $reactions) {
                $chips = $reactions($viewer, TimelinePost::class, [(int) $post->getKey(), ...$post->replies->modelKeys()]);

                return Inertia::render('timeline/show', [
                    'post' => TimelinePostSerializer::entry($post, $viewer, $chips[$post->getKey()] ?? []),
                    // Read both ways from wherever the reader landed; the URL stays where they landed.
                    'replies' => Inertia::scroll(
                        fn () => ['data' => array_map(fn (TimelinePost $reply): array => TimelinePostSerializer::entry($reply, $viewer, $chips[$reply->getKey()] ?? []), $window->rows->all())],
                        metadata: new ScrollMetadata(ReplyWindow::PARAM, $window->earlier, $window->later, $window->at),
                    ),
                    'landedOn' => ReplyWindow::requested($request),
                    'canPost' => TimelinePosting::enabled(),
                    'stickers' => TimelinePosting::enabled() ? WordSticker::offered() : null,
                    'reactionVocabulary' => ReactionVocabulary::offered(),
                    'renderGeneration' => StreamProps::generation(),
                ]);
            },
        ]);
    }

    public function new(Request $request): View|InertiaResponse
    {
        return $this->respondWith($request, 'timeline', [
            SurfaceResolver::CLASSIC => fn () => view('timeline.new', [
                'visibilityOptions' => TimelineVisibility::options(),
                'defaultVisibility' => Visibility::Members,
            ]),
            SurfaceResolver::MODERN => fn () => Inertia::render('timeline/new', [
                'defaultVisibility' => (string) Visibility::Members->value,
                // Drive the Modern select from the same selectable audiences as Classic, so it
                // can never submit an option (e.g. Open) it does not visibly render.
                'visibilityOptions' => array_map(
                    fn (Visibility $option): array => ['value' => (string) $option->value, 'label' => $option->label()],
                    TimelineVisibility::options(),
                ),
            ]),
        ]);
    }

    /**
     * Members the compose form's @mention picker may offer for its search term. SNS-wide: the
     * timeline is one audience again now that group talk has replaced the community scope, and a
     * group-scoped roster is that feature's own endpoint (group.talk.mention_candidates).
     */
    public function mentionCandidates(Request $request, MentionCandidates $query): JsonResponse
    {
        $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        $candidates = $query($this->viewer(), $request->string('q')->value());

        return response()->json([
            'candidates' => array_map([MemberRefSerializer::class, 'ref'], $candidates->all()),
        ]);
    }

    public function store(StoreTimelinePostRequest $request, CreateTimelinePost $action, SentOnce $once): RedirectResponse
    {
        $viewer = $this->viewer();
        $once->write($request, TimelinePost::class, fn (): TimelinePost => $action($viewer, $request->toData(), $request->file('image'), poll: $request->pollDraft()));

        // The inline forms return to their own page (allowlisted token), its head, where the fresh
        // post now leads the feed; the standalone compose page keeps its member-timeline landing.
        return redirect()
            ->route($request->returnRoute() ?? 'timeline.member', $request->returnRoute() !== null ? [] : ['member' => $viewer->getKey()])
            ->with('status', __('Posted.'));
    }

    public function storeReply(StoreReplyRequest $request, int $timelinePost, ShowTimelinePost $query, CreateReply $action, ClassicRowReactions $rowReactions, SentOnce $once): JsonResponse|RedirectResponse
    {
        $viewer = $this->viewer();
        // Replying requires viewing the thread; ShowTimelinePost re-centers to the root and applies
        // the same clearance/block gate, so a reply always attaches to a viewable top-level post.
        $root = $query($viewer, $timelinePost);
        abort_if($root === null, 404);
        $sticker = $request->sticker();
        $reply = $once->write($request, TimelinePost::class, fn (): TimelinePost => $action($viewer, $root, $sticker instanceof Sticker ? $sticker->name : $request->validated('body'), $request->toMentions(), $request->pollDraft(), $sticker));

        // The Classic row's inline form: the answer is the row to put where the form is, so the
        // page never has to guess what the server made of what was typed.
        if ($request->wantsJson()) {
            $reply->load(RecentReplies::WITH);

            return response()
                ->json(['html' => view('timeline._reply', ['reply' => $reply, ...$rowReactions($viewer, [$reply])])->render()], 201)
                ->header('Cache-Control', 'private, no-store');
        }

        return redirect()
            ->route('timeline.show', ['timelinePost' => $root->getKey()])
            ->with('status', __('Reply posted.'));
    }

    public function indexRows(Request $request, HomeFeed $query, RecentReplies $recentReplies, ClassicRowReactions $rowReactions): Response|JsonResponse
    {
        if (($after = $this->pollCursor($request)) !== null) {
            $viewer = $this->viewer();

            return $request->wantsJson()
                ? $this->newerCount($query->countNewer($viewer, $after, self::NEWER_COUNT_CAP + 1))
                : $this->newerRows($query->newer($viewer, $after), $after, $recentReplies, $rowReactions, 'timeline.index.rows', []);
        }
        $perPage = $this->rowsPerPage($request);
        $page = $this->withInlineReplies($query($this->viewer(), StreamRequest::before($request), $perPage), $recentReplies);

        return $this->rows($page, $rowReactions, 'timeline.index.rows', ['per_page' => $perPage]);
    }

    public function friendRows(Request $request, FriendFeed $query, RecentReplies $recentReplies, ClassicRowReactions $rowReactions): Response|JsonResponse
    {
        $after = $this->pollCursor($request);
        if ($after === null) {
            $perPage = $this->rowsPerPage($request);
            $page = $this->withInlineReplies($query($this->viewer(), StreamRequest::before($request), $perPage), $recentReplies);

            return $this->rows($page, $rowReactions, 'timeline.friend.rows', ['per_page' => $perPage]);
        }
        if ($request->wantsJson()) {
            return $this->newerCount($query->countNewer($this->viewer(), $after, self::NEWER_COUNT_CAP + 1));
        }
        $carried = $this->pollCursor($request, 'floor');
        $window = FriendFeed::pollFloor();
        $posts = $query->newer($this->viewer(), $after, RowsPage::MAX);

        // A burst's full pages carry in floor= where their first read began, so the first answer that is not full reads late commits again from there.
        $open = $carried ?? $after->max($window);
        $next = $posts->count() < RowsPage::MAX
            ? ['after' => (string) $open]
            : ['after' => (string) StreamCursor::of($posts->first()), 'floor' => (string) $open];

        return $this->newerRows($posts, $after, $recentReplies, $rowReactions, 'timeline.friend.rows', [], $next);
    }

    public function memberRows(Request $request, MemberTimeline $query, Member $member, RecentReplies $recentReplies, ClassicRowReactions $rowReactions): Response|JsonResponse
    {
        // The subject first: a blocked viewer gets the uniform 404 before any input error could say the member exists.
        $owner = $this->memberSubject($member);
        if (($after = $this->pollCursor($request)) !== null) {
            $viewer = $this->viewer();

            return $request->wantsJson()
                ? $this->newerCount($query->countNewer($viewer, $owner, $after, self::NEWER_COUNT_CAP + 1))
                : $this->newerRows($query->newer($viewer, $owner, $after), $after, $recentReplies, $rowReactions, 'timeline.member.rows', ['member' => $owner]);
        }
        $perPage = $this->rowsPerPage($request);
        $page = $this->withInlineReplies($query($this->viewer(), $owner, StreamRequest::before($request), $perPage), $recentReplies);

        return $this->rows($page, $rowReactions, 'timeline.member.rows', ['member' => $owner, 'per_page' => $perPage]);
    }

    public function tagRows(Request $request, string $tag, TagFeed $query, RecentReplies $recentReplies, ClassicRowReactions $rowReactions): Response|JsonResponse
    {
        if (($after = $this->pollCursor($request)) !== null) {
            $viewer = $this->viewer();

            return $request->wantsJson()
                ? $this->newerCount($query->countNewer($viewer, $tag, $after, self::NEWER_COUNT_CAP + 1))
                : $this->newerRows($query->newer($viewer, $tag, $after), $after, $recentReplies, $rowReactions, 'timeline.tag.rows', ['tag' => HashtagParser::normalize($tag)]);
        }
        $perPage = $this->rowsPerPage($request);
        $page = $this->withInlineReplies($query($this->viewer(), $tag, StreamRequest::before($request), $perPage), $recentReplies);

        return $this->rows($page, $rowReactions, 'timeline.tag.rows', ['tag' => HashtagParser::normalize($tag), 'per_page' => $perPage]);
    }

    public function replies(Request $request, int $timelinePost, ShowTimelinePost $query, ConsumeNotificationRows $feedRows, ClassicRowReactions $rowReactions): Response
    {
        $post = $query($this->viewer(), $timelinePost);
        // A reply's id addresses no list of its own: ShowTimelinePost would re-center it to the
        // root, and answering with the root's list would leak which thread that id belongs to.
        abort_if($post === null || $post->getKey() !== $timelinePost, 404);
        // A page opened before the script asked for a window would take one for the whole thread;
        // refused, its control becomes the link to the thread.
        abort_if($request->query(ReplyWindow::PARAM) === null, 404);
        $window = $this->replyWindow($request, $post);
        $feedRows->markTargetsRead((int) $this->viewer()->getKey(), ...self::targets($window));
        $links = [];
        foreach (['prev' => $window->earlier, 'next' => $window->later] as $rel => $position) {
            if ($position !== null) {
                $links[] = '<'.route('timeline.replies', ['timelinePost' => $post, ReplyWindow::PARAM => $position]).">; rel=\"{$rel}\"";
            }
        }

        $response = response()
            ->view('timeline._replies', ['replies' => $window->rows, ...$rowReactions($this->viewer(), $window->rows)])
            ->header('Cache-Control', 'private, no-store');

        return $links === [] ? $response : $response->header('Link', implode(', ', $links));
    }

    /** @return list<NotificationTarget> */
    private static function targets(ReplyWindow $window): array
    {
        return array_values($window->rows->map(fn (TimelinePost $reply): NotificationTarget => NotificationTarget::timelinePost((int) $reply->getKey()))->all());
    }

    /** The replies this request reads, with all a row draws, as the post's own list. */
    private function replyWindow(Request $request, TimelinePost $post): ReplyWindow
    {
        $window = ReplyWindow::fromRequest($post, $request);
        $window->rows->load([...RecentReplies::WITH, 'images.file']);
        $post->setRelation('replies', $window->rows);

        return $window;
    }

    public function edit(Request $request, TimelinePost $timelinePost): View|RedirectResponse
    {
        abort_unless(PostAccess::canEdit($this->viewer(), $timelinePost), 404);

        // Modern edits in a dialog over the row, so this address is only its thread's.
        if (SurfaceResolver::resolve($request, 'timeline') === SurfaceResolver::MODERN) {
            return redirect()->to(ReplyWindow::address($timelinePost));
        }

        return $this->classicPage('timeline.edit', ['post' => $timelinePost]);
    }

    public function update(UpdateTimelinePostRequest $request, TimelinePost $timelinePost, EditWords $action): JsonResponse|RedirectResponse
    {
        $viewer = $this->viewer();
        try {
            $post = $action($viewer, $timelinePost, $request->validated('body'), $request->toMentions());
        } catch (PostActionException|ModelNotFoundException) {
            abort(404);
        }

        if ($request->wantsJson()) {
            $post->load(['member.avatar.file', 'images.file', 'mentions', 'tags', 'linkCard.image']);

            // The words are what changed: the row keeps the chips and the reply count it was drawn with.
            return response()
                ->json(['post' => TimelinePostSerializer::entry($post, $viewer, [])])
                ->header('Cache-Control', 'private, no-store');
        }

        return redirect()
            ->to(ReplyWindow::address($post))
            ->with('status', __('Saved.'));
    }

    public function showDelete(Request $request, TimelinePost $timelinePost): View|RedirectResponse
    {
        abort_unless(PostAccess::canDelete($this->viewer(), $timelinePost), 404);

        // Modern confirms delete inline (Radix AlertDialog) — send a Modern viewer to the post's thread.
        if (SurfaceResolver::resolve($request, 'timeline') === SurfaceResolver::MODERN) {
            return redirect()->to(ReplyWindow::address($timelinePost));
        }

        return $this->classicPage('timeline.delete', ['post' => $timelinePost]);
    }

    public function delete(Request $request, TimelinePost $timelinePost, DeletePost $action): JsonResponse|RedirectResponse
    {
        abort_unless(PostAccess::canDelete($this->viewer(), $timelinePost), 404);
        // Capture the thread root before the row is gone: deleting a reply returns to its thread,
        // deleting a top-level post returns to the author's timeline.
        $parentId = $timelinePost->in_reply_to_id;
        $authorId = $timelinePost->member_id;
        $deleted = $action->purge($timelinePost);

        if ($deleted && PostAccess::deletesAsAdministrator($this->viewer(), $timelinePost)) {
            app(RecordAdminOperation::class)(
                AdminOperationType::ContentDeleted,
                $this->viewer(),
                (int) $authorId,
                AdminOperationSubject::of($timelinePost),
                (int) $timelinePost->getKey(),
                $timelinePost->created_at === null ? [] : ['posted_at' => $timelinePost->created_at->getTimestamp()],
            );
        }

        // The Classic dialog takes the row off the page itself; it has nowhere to be sent.
        if ($request->wantsJson()) {
            return response()->json(['ok' => true])->header('Cache-Control', 'private, no-store');
        }

        if ($parentId !== null) {
            return redirect()
                ->to(ReplyWindow::addressAfterDeleting((int) $parentId, (int) $timelinePost->getKey()))
                ->with('status', __('Reply deleted.'));
        }

        return redirect()
            ->route('timeline.member', ['member' => $authorId])
            ->with('status', __('Post deleted.'));
    }

    /**
     * A page of rows as a fragment, naming the page after it in a Link header. The URL is built by
     * `route()` rather than echoed from the request, so the client cannot steer where it is sent
     * and a gadget's per_page has to survive to its third page.
     *
     * @param  StreamPage<TimelinePost>  $page
     * @param  array<string, mixed>  $params
     */
    private function rows(StreamPage $page, ClassicRowReactions $rowReactions, string $route, array $params): Response
    {
        $response = response()
            ->view('timeline._rows', ['posts' => $page->rows, ...$rowReactions($this->viewer(), $page->rows)])
            ->header('Cache-Control', 'private, no-store');

        if ($page->hasOlder) {
            $next = route($route, [...$params, 'before' => (string) $page->olderCursor()]);
            $response->header('Link', "<{$next}>; rel=\"next\"");
        }

        return $response;
    }

    /**
     * The client takes its next poll from the Link header and never builds a cursor itself.
     *
     * @param  EloquentCollection<int, TimelinePost>  $posts  newest first
     * @param  array<string, mixed>  $params
     * @param  array<string, string>|null  $nextParams
     */
    private function newerRows(EloquentCollection $posts, StreamCursor $after, RecentReplies $recentReplies, ClassicRowReactions $rowReactions, string $route, array $params, ?array $nextParams = null): Response
    {
        $recentReplies($posts);
        $head = $posts->first();
        $next = route($route, [...$params, ...($nextParams ?? ['after' => (string) ($head === null ? $after : StreamCursor::of($head))])]);

        return response()
            ->view('timeline._rows', ['posts' => $posts, ...$rowReactions($this->viewer(), $posts)])
            ->header('Cache-Control', 'private, no-store')
            ->header('Link', "<{$next}>; rel=\"next\"");
    }

    private function newerCount(int $count): JsonResponse
    {
        return response()
            ->json(['count' => min($count, self::NEWER_COUNT_CAP), 'more' => $count > self::NEWER_COUNT_CAP])
            ->header('Cache-Control', 'private, no-store');
    }

    /** A poll's cursor is one the server handed out, so one that does not parse is refused rather than read as the head. */
    private function pollCursor(Request $request, string $key = 'after'): ?StreamCursor
    {
        // `has`, not a null check: the empty-string middleware turns `after=` into null, which would read as the head.
        if (! $request->query->has($key)) {
            return null;
        }
        $cursor = StreamCursor::tryParse($request->query($key));
        abort_if($cursor === null || ! is_int($cursor->id), 400);

        return $cursor;
    }

    /**
     * @param  StreamPage<TimelinePost>  $page
     * @param  array<string, mixed>  $params
     */
    private function pollUrl(StreamPage $page, ?StreamCursor $before, string $rows, array $params = []): ?string
    {
        if ($before !== null) {
            return null;
        }
        $head = $page->rows->first();

        return route($rows, [...$params, 'after' => (string) ($head === null ? StreamCursor::origin() : StreamCursor::of($head))]);
    }

    private function rowsPerPage(Request $request): int
    {
        // A load-more URL from before the list became a stream: the head served again would be appended twice.
        abort_if($request->query('page') !== null, 400);

        $validated = $request->validate([
            'per_page' => ['integer', 'min:1', 'max:'.RowsPage::MAX],
        ]);

        return (int) ($validated['per_page'] ?? RowsPage::DEFAULT);
    }

    /**
     * @param  StreamPage<TimelinePost>  $page
     * @return StreamPage<TimelinePost>
     */
    private function withInlineReplies(StreamPage $page, RecentReplies $recentReplies): StreamPage
    {
        $recentReplies($page->rows);

        return $page;
    }

    /** @param  StreamPage<TimelinePost>  $page */
    private function stream(StreamPage $page, ?StreamCursor $before, Member $viewer, ReactionAggregates $reactions): ScrollProp
    {
        $chips = $reactions($viewer, TimelinePost::class, $page->rows->modelKeys());

        return StreamProps::scroll($page, fn (TimelinePost $post): array => TimelinePostSerializer::entry($post, $viewer, $chips[$post->getKey()] ?? []), $before);
    }

    /**
     * The Classic pager's two links and the load-more URL; the newer link is the head, as OpenPNE 3's pager offered no way back into a stream.
     *
     * @param  StreamPage<TimelinePost>  $page
     * @param  array<string, mixed>  $params
     * @return array{olderUrl: ?string, newerUrl: ?string, loadMoreUrl: ?string}
     */
    private function streamLinks(StreamPage $page, ?StreamCursor $before, string $screen, string $rows, array $params = []): array
    {
        $older = $page->olderCursor();

        return [
            'olderUrl' => $older === null ? null : route($screen, [...$params, 'before' => (string) $older]),
            'newerUrl' => $before === null ? null : route($screen, $params),
            'loadMoreUrl' => $older === null ? null : route($rows, [...$params, 'before' => (string) $older]),
        ];
    }
}
