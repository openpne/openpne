<?php

namespace App\Features\GroupTalk;

use App\Casts\CivilDate;
use App\Features\Group\GroupMembership;
use App\Features\Group\GroupPlace;
use App\Features\Group\Serializers\GroupSerializer;
use App\Features\GroupCalendar\GroupCalendarAccess;
use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Features\GroupTalk\Actions\DeleteGroupMessage;
use App\Features\GroupTalk\Actions\MarkTalkRead;
use App\Features\GroupTalk\Actions\SetTalkNotifyLevel;
use App\Features\GroupTalk\Actions\UpdateGroupMessage;
use App\Features\GroupTalk\Exceptions\GroupTalkActionException;
use App\Features\GroupTalk\Queries\GroupTalkMentionCandidates;
use App\Features\GroupTalk\Queries\GroupTalkMessages;
use App\Features\GroupTalk\Queries\JoinedTalkRooms;
use App\Features\GroupTalk\Queries\ReplyReferences;
use App\Features\GroupTalk\Queries\TalkAbsenceDigest;
use App\Features\GroupTalk\Queries\TalkUnreadSnapshot;
use App\Features\GroupTalk\Queries\TouchedGroupMessages;
use App\Features\GroupTalk\Serializers\GroupMessageSerializer;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Features\Offline\OfflineFiles;
use App\Features\Reactions\Queries\FriendReactors;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Features\Reactions\ReactionVocabulary;
use App\Features\Stickers\PictureSticker;
use App\Features\Stickers\WordSticker;
use App\Http\Controllers\Concerns\RespondsWithSurface;
use App\Http\Controllers\Controller;
use App\Http\Requests\GroupTalk\MarkTalkReadRequest;
use App\Http\Requests\GroupTalk\StoreGroupMessageRequest;
use App\Http\Requests\GroupTalk\UpdateGroupMessageRequest;
use App\LinkCard\LinkCardSync;
use App\Live\LiveHub;
use App\Mail\Template\MailTemplate;
use App\Mail\Template\MailTemplateService;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\GroupMessageSend;
use App\Models\Member;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Support\Feature;
use App\Support\ReadOnlySite;
use App\Support\SurfaceResolver;
use App\Support\ViewerRelations;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class GroupTalkController extends Controller
{
    use RespondsWithSurface;

    /** The Classic page, OpenPNE 3's community timeline count; Modern keeps GroupTalkMessages::PER_PAGE. */
    public const CLASSIC_PAGE = 20;

    public function show(Request $request, Group $group, GroupTalkMessages $query, TalkUnreadSnapshot $unread, ReactionAggregates $reactions, TalkAbsenceDigest $digest, ReplyReferences $replies, LinkCardSync $linkCards, MarkTalkRead $markRead, FriendReactors $friendReactors): View|InertiaResponse
    {
        $viewer = $this->viewer();
        app(ViewerRelations::class)->warmRoles($viewer, [$group->getKey()]);
        abort_unless(GroupTalkAccess::canView($group, $viewer), 404);
        $permissions = GroupTalkPermissions::for($group, $viewer);
        // Resolved after the gate, so a link into a conversation the viewer may not read changes
        // nothing about the refusal.
        $anchor = $this->liveMessage($group, $request->query('m'));

        return $this->respondWith($request, 'group', [
            SurfaceResolver::CLASSIC => fn (): View => $this->classicScreen($request, $group, $viewer, $permissions, $anchor, $query, $reactions, $replies, $linkCards, $markRead, $friendReactors),
            SurfaceResolver::MODERN => fn (): InertiaResponse => $this->modernScreen($group, $viewer, $permissions, $anchor, $anchor === null ? CivilDate::named($request->query('day')) : null, $query, $unread, $reactions, $digest, $replies, $linkCards),
        ]);
    }

    /**
     * OpenPNE 3's community timeline, newest first: an anchor opens at the top of its page, and the
     * head page is what the member has now seen, so it is marked read as far as it rendered
     * (docs/internals/group-talk.md, "The Classic screen").
     */
    private function classicScreen(Request $request, Group $group, Member $viewer, GroupTalkPermissions $permissions, ?GroupMessage $anchor, GroupTalkMessages $query, ReactionAggregates $reactions, ReplyReferences $replies, LinkCardSync $linkCards, MarkTalkRead $markRead, FriendReactors $friendReactors): View
    {
        $this->markLocalNavGroup($group);

        $before = GroupTalkCursor::tryParse($request->query('before'));
        $page = match (true) {
            $anchor !== null => $query->upTo($group, GroupTalkCursor::of($anchor), self::CLASSIC_PAGE),
            $before !== null => $query->before($group, $before, self::CLASSIC_PAGE),
            default => $query->latest($group, self::CLASSIC_PAGE),
        };
        $linkCards->ensureAll($page->messages);
        $messages = $page->messages->reverse()->values();

        $isHead = $before === null && ! $page->hasNewer;
        if ($isHead && $permissions->canPost && $messages->isNotEmpty()) {
            try {
                ReadOnlySite::skip(fn () => $markRead($viewer, $group, (int) $messages->first()->getKey()));
            } catch (GroupTalkActionException) {
                // A membership that ended between the gate and here: nothing to mark.
            }
        }

        $oldest = $page->hasOlder ? $page->messages->first() : null;
        $olderCursor = $oldest === null ? null : (string) GroupTalkCursor::of($oldest);

        return view('group-talk.index', [
            'group' => $group,
            'messages' => $messages,
            'parents' => $replies($group, $page->messages),
            'talkReactions' => $reactions($viewer, GroupMessage::class, $page->messages->modelKeys()),
            'talkFriendReactors' => $friendReactors($viewer, GroupMessage::class, $page->messages->modelKeys()),
            'reactionVocabulary' => ReactionVocabulary::offered(),
            'permissions' => $permissions,
            'canPost' => $permissions->canPost,
            'notifyLevel' => $permissions->canPost ? GroupTalkPermissions::notifyLevel($group, $viewer) : null,
            'newMessagesNotified' => $permissions->canPost && self::newMessagesNotified($viewer),
            'replyTo' => $permissions->canPost ? $this->liveMessage($group, $request->query('reply') ?? old('reply_to_message_id')) : null,
            'olderUrl' => $olderCursor === null ? null : route('group.talk.show', ['group' => $group, 'before' => $olderCursor]),
            'newerUrl' => $isHead ? null : route('group.talk.show', $group),
            'loadMoreUrl' => $olderCursor === null ? null : route('group.talk.rows', ['group' => $group, 'before' => $olderCursor]),
            'pollUrl' => $isHead ? $this->pollUrl($group, $messages->first()) : null,
        ]);
    }

    /** 204 for one deleted since, or of a group the author may no longer read: written, and nothing to show. */
    private function alreadyWritten(GroupMessageSend $send, Member $viewer, ReplyReferences $replies): JsonResponse|Response
    {
        $message = $send->message;
        if ($message === null || ! GroupTalkAccess::canView($message->group, $viewer)) {
            return response()->noContent();
        }
        $reactions = app(ReactionAggregates::class)($viewer, GroupMessage::class, [$message->getKey()]);

        return response()->json(GroupMessageSerializer::message($message, GroupTalkPermissions::for($message->group, $viewer), $reactions[$message->getKey()] ?? [], $replies->of($message->group, $message)));
    }

    /**
     * Every talk of the member's room list as its page would open now, for the member's own device to keep
     * (docs/internals/offline.md). Nothing is marked read and no link card is asked for.
     */
    public function offline(Request $request, JoinedTalkRooms $rooms, GroupTalkMessages $query, TalkUnreadSnapshot $unread, ReactionAggregates $reactions, ReplyReferences $replies): JsonResponse
    {
        $viewer = $this->viewer();
        $groups = $rooms->ordered($viewer)->limit(Feature::GroupTalk->enabled() ? JoinedTalkRooms::PER_PAGE : 0)->get();
        // The talks whose stamp has changed (PageStamps), when the device names them.
        $only = $request->query('only');
        if (is_string($only)) {
            $groups = $groups->whereIn('id', array_map(intval(...), explode(',', $only)))->values();
        }
        app(ViewerRelations::class)->warmRoles($viewer, $groups->modelKeys());

        return response()->json([
            'memberId' => $viewer->getKey(),
            'rooms' => $groups
                ->map(fn (Group $group): array => $this->modernProps($group, $viewer, GroupTalkPermissions::for($group, $viewer), $query->latest($group), TalkReactionVersion::of($group), $unread($group, $viewer), $reactions, $replies))
                ->values(),
            'files' => OfflineFiles::urls(),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function modernScreen(Group $group, Member $viewer, GroupTalkPermissions $permissions, ?GroupMessage $anchor, ?string $day, GroupTalkMessages $query, TalkUnreadSnapshot $unread, ReactionAggregates $reactions, TalkAbsenceDigest $digest, ReplyReferences $replies, LinkCardSync $linkCards): InertiaResponse
    {
        $reactionsVersion = TalkReactionVersion::of($group);
        $anchor ??= $day === null ? null : $query->firstFrom($group, $day);
        $page = $anchor === null ? $query->latest($group) : $query->around($group, GroupTalkCursor::of($anchor));
        // Talk has no detail page, so its reads are where a card is asked for, and only for the rows
        // they render (docs/internals/link-cards.md, "The conversation page is talk's detail page").
        $linkCards->ensureAll($page->messages);
        $snapshot = $unread($group, $viewer);

        $props = [
            ...$this->modernProps($group, $viewer, $permissions, $page, $reactionsVersion, $snapshot, $reactions, $replies),
            'anchor' => $anchor === null ? null : ['messageId' => $anchor->getKey(), 'day' => $day],
            'live' => LiveHub::ticket(LiveHub::room((int) $group->getKey()), $viewer),
        ];

        // Absent rather than null below the threshold, where no digest query runs at all.
        $absence = $digest($group, $viewer, $snapshot);
        if ($absence !== null) {
            $props['unreadDigest'] = $absence;
        }

        return Inertia::render('group/talk/index', $props);
    }

    /**
     * @param  array{count: int, at: CarbonImmutable, id: int}|null  $snapshot
     * @return array<string, mixed>
     */
    private function modernProps(Group $group, Member $viewer, GroupTalkPermissions $permissions, GroupTalkPage $page, int $reactionsVersion, ?array $snapshot, ReactionAggregates $reactions, ReplyReferences $replies): array
    {
        return [
            'group' => GroupSerializer::summary($group),
            'page' => GroupMessageSerializer::page($page, $permissions, $reactions($viewer, GroupMessage::class, $page->messages->map(fn (GroupMessage $message): int => (int) $message->getKey())->all()), $replies($group, $page->messages)),
            'anchor' => null,
            'canPost' => $permissions->canPost,
            'canAddToCalendar' => Feature::GroupCalendar->enabled() && GroupCalendarAccess::canWrite($group, $viewer),
            'canPostTopic' => Feature::GroupTopic->enabled() && GroupTopicAccess::canPostTopic($group, $viewer),
            // Whether what is said here is read by fewer people than a diary may be.
            'membersOnly' => $group->topic_read_access === TopicReadAccess::MembersOnly,
            // Only a member holds a cursor or a notification choice, so only a member is offered either.
            'isMember' => $permissions->canPost,
            'joinPending' => ! $permissions->canPost && GroupMembership::isPending($group, $viewer),
            'notifyLevel' => $permissions->canPost ? GroupTalkPermissions::notifyLevel($group, $viewer)?->value : null,
            'newMessagesNotified' => $permissions->canPost && self::newMessagesNotified($viewer),
            // Fixed at render time: the divider names the line the reader opened on, while the
            // shared `unread` badge prop goes on tracking the live count.
            'talkUnreadSnapshot' => GroupMessageSerializer::unreadSnapshot($snapshot),
            // The set travels with the page so that nothing in the bundle holds a copy of it.
            'reactionVocabulary' => ReactionVocabulary::offered(),
            'stickers' => WordSticker::offeredIn($group, $viewer),
            'openSections' => GroupPlace::openSections($group, $viewer),
            // Sent whether or not reactions are on: a late link card is reported through it too.
            'reactionsVersion' => $reactionsVersion,
            'live' => null,
        ];
    }

    private function pollUrl(Group $group, ?GroupMessage $newest): string
    {
        $cursor = $newest === null ? new GroupTalkCursor(CarbonImmutable::createFromTimestamp(0, date_default_timezone_get()), 0) : GroupTalkCursor::of($newest);

        return route('group.talk.rows', ['group' => $group, 'after' => (string) $cursor]);
    }

    /**
     * Best-effort by contract: a deleted message, another group's id, or anything that does not parse
     * is simply no message — the newest page opens, and no reply is offered — rather than a refusal.
     */
    private function liveMessage(Group $group, mixed $id): ?GroupMessage
    {
        if (is_int($id)) {
            $id = (string) $id;
        }
        if (! is_string($id) || ! ctype_digit($id)) {
            return null;
        }

        return GroupMessage::query()->where('group_id', $group->getKey())->with('author')->find((int) $id);
    }

    /**
     * A page of Classic rows, the next page named in a Link header. With `after` it is the poll of
     * the head page instead: the messages after it, newest first, left unread for the page to mark,
     * and the next poll's URL in the Link header.
     */
    public function rows(Request $request, Group $group, GroupTalkMessages $query, ReactionAggregates $reactions, ReplyReferences $replies, LinkCardSync $linkCards, FriendReactors $friendReactors): Response
    {
        $viewer = $this->viewer();
        app(ViewerRelations::class)->warmRoles($viewer, [$group->getKey()]);
        abort_unless(GroupTalkAccess::canView($group, $viewer), 404);
        $permissions = GroupTalkPermissions::for($group, $viewer);

        $after = GroupTalkCursor::tryParse($request->query('after'));
        // Unlike `before`, an `after` that does not parse is refused: answered as the head, it would put that page atop the list.
        abort_if($request->query->has('after') && $after === null, 400);
        $before = GroupTalkCursor::tryParse($request->query('before'));
        $page = match (true) {
            $after !== null => $query->after($group, $after),
            $before !== null => $query->before($group, $before, self::CLASSIC_PAGE),
            default => $query->latest($group, self::CLASSIC_PAGE),
        };
        $linkCards->ensureAll($page->messages);

        $newest = $page->messages->last();

        $response = response()
            ->view('group-talk._rows', [
                'messages' => $page->messages->reverse()->values(),
                'parents' => $replies($group, $page->messages),
                'talkReactions' => $reactions($viewer, GroupMessage::class, $page->messages->modelKeys()),
                'talkFriendReactors' => $friendReactors($viewer, GroupMessage::class, $page->messages->modelKeys()),
                'reactionVocabulary' => ReactionVocabulary::offered(),
                'permissions' => $permissions,
            ])
            ->header('Cache-Control', 'private, no-store');

        if ($after !== null) {
            $next = $newest === null ? route('group.talk.rows', ['group' => $group, 'after' => (string) $after]) : $this->pollUrl($group, $newest);

            return $response->header('Link', "<{$next}>; rel=\"next\"");
        }

        if ($page->hasOlder && ($oldest = $page->messages->first()) !== null) {
            $next = route('group.talk.rows', ['group' => $group, 'before' => (string) GroupTalkCursor::of($oldest)]);
            $response->header('Link', "<{$next}>; rel=\"next\"");
        }

        return $response;
    }

    /**
     * A cursor that does not parse is simply no cursor: a position is not a permission, and the gate
     * has already decided the audience.
     */
    public function messages(Request $request, Group $group, GroupTalkMessages $query, TouchedGroupMessages $touched, ReactionAggregates $reactions, ReplyReferences $replies, LinkCardSync $linkCards): JsonResponse
    {
        $viewer = $this->viewer();
        app(ViewerRelations::class)->warmRoles($viewer, [$group->getKey()]);
        abort_unless(GroupTalkAccess::canView($group, $viewer), 404);

        $context = GroupTalkCursor::tryParse($request->query('context'));
        $after = GroupTalkCursor::tryParse($request->query('after'));
        $before = GroupTalkCursor::tryParse($request->query('before'));
        $only = $request->query('only');
        $day = CivilDate::named($request->query('day'));
        $opensOn = $day === null ? null : $query->firstFrom($group, $day);
        $reactionsAfter = $this->reactionsAfter($request->query('reactionsAfter'));

        $snapshot = $reactionsAfter === null ? null : TalkReactionVersion::of($group);

        $page = match (true) {
            is_string($only) => $query->only($group, array_map(intval(...), explode(',', $only))),
            $opensOn !== null => $query->around($group, GroupTalkCursor::of($opensOn)),
            $context !== null => $query->around($group, $context),
            $after !== null => $query->after($group, $after),
            $before !== null => $query->before($group, $before),
            default => $query->latest($group),
        };

        $linkCards->ensureAll($page->messages);

        $permissions = GroupTalkPermissions::for($group, $viewer);
        $payload = GroupMessageSerializer::page($page, $permissions, $reactions($viewer, GroupMessage::class, $page->messages->map(fn (GroupMessage $message): int => (int) $message->getKey())->all()), $replies($group, $page->messages));

        if ($opensOn !== null) {
            $payload['opensOn'] = $opensOn->getKey();
        }
        if ($reactionsAfter !== null) {
            $payload += $this->touched($touched($group, $reactionsAfter), $group, $permissions, $snapshot ?? 0, $reactions, $replies);
        }
        if ($request->boolean('live')) {
            $payload['live'] = LiveHub::ticket(LiveHub::room((int) $group->getKey()), $viewer);
        }

        return response()->json($payload);
    }

    /**
     * Unparseable is read as absent rather than refused, exactly as a malformed cursor is: a poll
     * that 422s would take the whole conversation off the screen over a watermark.
     */
    private function reactionsAfter(mixed $value): ?int
    {
        return is_string($value) && ctype_digit($value) ? (int) $value : null;
    }

    /**
     * A capped page reports the last row it returned rather than the snapshot, so nothing the cap
     * left behind is stepped over.
     *
     * @param  Collection<int, GroupMessage>  $rows  one over the cap, as the query returns them
     * @return array{touched: list<array>, reactionsVersion: int}
     */
    private function touched(Collection $rows, Group $group, GroupTalkPermissions $permissions, int $snapshot, ReactionAggregates $reactions, ReplyReferences $replies): array
    {
        $capped = $rows->count() > GroupTalkMessages::PER_PAGE;
        $rows = $rows->take(GroupTalkMessages::PER_PAGE);
        $chips = $reactions($permissions->member, GroupMessage::class, $rows->map(fn (GroupMessage $message): int => (int) $message->getKey())->all());
        $parents = $replies($group, $rows);

        return [
            'touched' => $rows->map(fn (GroupMessage $message): array => GroupMessageSerializer::message($message, $permissions, $chips[$message->getKey()] ?? [], $parents))->values()->all(),
            'reactionsVersion' => $capped ? (int) $rows->last()->reactions_version : $snapshot,
        ];
    }

    /** Gated on posting rather than reading: the roster is not a non-member's to browse. */
    public function mentionCandidates(Request $request, Group $group, GroupTalkMentionCandidates $query): JsonResponse
    {
        $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        $viewer = $this->viewer();
        abort_unless(GroupTalkAccess::canPost($group, $viewer), 404);

        return response()->json([
            'candidates' => array_map(
                [MemberRefSerializer::class, 'ref'],
                $query($viewer, $group, $request->string('q')->value())->all(),
            ),
        ]);
    }

    public function store(StoreGroupMessageRequest $request, Group $group, CreateGroupMessage $action, ReplyReferences $replies): JsonResponse|RedirectResponse|Response
    {
        $viewer = $this->viewer();
        $sendKey = $request->validated('send_key');
        // A device that kept the message may be signed in as someone else by now.
        abort_if($request->validated('sender_id') !== null && (int) $request->validated('sender_id') !== (int) $viewer->getKey(), 409);
        // Ahead of the gate: whether it was written is answered to its author wherever they stand now.
        if ($sendKey !== null && ($written = GroupMessageSend::named($viewer, $sendKey)) !== null) {
            return $this->alreadyWritten($written, $viewer, $replies);
        }
        // Gated before the reply id is resolved: the resolve's 422 would otherwise be an existence
        // oracle over a group the viewer may not post to.
        abort_unless(GroupTalkAccess::canPost($group, $viewer), 404);
        $inReplyTo = $this->replyTo($group, $request->replyToMessageId());

        $picture = PictureSticker::picked($request->input('sticker'), $group, $request->pickedImages() !== []);

        try {
            $message = $picture === null
                ? $action($viewer, $group, $request->validated('body'), $request->mentions(), $request->pickedImages(), inReplyTo: $inReplyTo, sticker: $request->pollDraft() === null ? $request->sticker() : null, poll: $request->pollDraft(), sendKey: $sendKey, writtenAt: $request->writtenAt())
                : $action($viewer, $group, $picture->name, inReplyTo: $inReplyTo, sticker: $picture, sendKey: $sendKey, writtenAt: $request->writtenAt());
        } catch (GroupTalkActionException) {
            abort(404);
        } catch (UniqueConstraintViolationException $e) {
            // The same message, sent twice at once: the other request wrote it.
            $written = $sendKey === null ? null : GroupMessageSend::named($viewer, $sendKey);

            return $written === null ? throw $e : $this->alreadyWritten($written, $viewer, $replies);
        }

        // The Classic form: back to the head of the conversation, where the message now leads.
        if (! $request->wantsJson()) {
            return redirect()->route('group.talk.show', $group)->with('status', __('Message posted.'));
        }

        $message->setRelation('author', $viewer->loadMissing('avatar.file'));
        // PostImages writes the join rows through the relation without populating it, so the
        // serializer would otherwise lazy-load one query per attachment.
        $message->loadMissing('images.file', 'pictureSticker.file');

        return response()->json(
            // A message a moment old has no reactions, so the empty chip row is passed rather than
            // queried for.
            GroupMessageSerializer::message($message, GroupTalkPermissions::for($group, $viewer), [], $replies->of($group, $message)),
            201,
        );
    }

    /**
     * Nothing is locked between this resolve and the insert: a parent deleted in that window leaves
     * a dangling reference, which is the state deleting one produces anyway.
     */
    private function replyTo(Group $group, ?int $id): ?GroupMessage
    {
        if ($id === null) {
            return null;
        }

        $message = GroupMessage::query()->where('group_id', $group->getKey())->whereKey($id)->first();

        if ($message === null) {
            throw ValidationException::withMessages([
                'reply_to_message_id' => __('The message you are replying to has been deleted.'),
            ])->redirectTo(route('group.talk.show', $group));
        }

        return $message;
    }

    public function read(MarkTalkReadRequest $request, Group $group, MarkTalkRead $action): Response
    {
        abort_unless(GroupTalkAccess::canView($group, $this->viewer()), 404);

        try {
            $action($this->viewer(), $group, $request->messageId());
        } catch (GroupTalkActionException) {
            abort(404);
        }

        return response()->noContent();
    }

    public function setNotifyLevel(Request $request, Group $group, SetTalkNotifyLevel $action): Response|RedirectResponse
    {
        abort_unless(GroupTalkAccess::canView($group, $this->viewer()), 404);
        $level = TalkNotifyLevel::tryFrom((string) $request->validate(['level' => ['present', 'nullable', Rule::enum(TalkNotifyLevel::class)]])['level']);

        try {
            $action($this->viewer(), $group, $level);
        } catch (GroupTalkActionException) {
            abort(404);
        }

        if (! $request->wantsJson()) {
            return redirect()->route('group.talk.show', $group)->with('status', __('Settings updated.'));
        }

        return response()->noContent();
    }

    /** What a room with no choice of its own does, for the words beside that option. */
    private static function newMessagesNotified(Member $viewer): bool
    {
        return $viewer->wantsNotification(NotificationKind::GroupTalkNewMessage, NotificationChannel::Web)
            || ($viewer->isReachedByMail() && $viewer->wantsNotification(NotificationKind::GroupTalkNewMessage, NotificationChannel::Mail)
                && app(MailTemplateService::class)->isEnabled(MailTemplate::GroupTalkMessageNotified));
    }

    public function edit(Request $request, Group $group, GroupMessage $message): View|RedirectResponse
    {
        abort_unless($message->group_id === $group->getKey(), 404);
        abort_unless(GroupTalkPermissions::for($group, $this->viewer())->canEdit($message), 404);

        // Modern edits in a dialog over the row, so this address is only the message's place.
        if (SurfaceResolver::resolve($request, 'group') === SurfaceResolver::MODERN) {
            return redirect()->route('group.talk.show', ['group' => $group, 'm' => $message->getKey()]);
        }

        $this->markLocalNavGroup($group);

        return view('group-talk.edit', ['group' => $group, 'message' => $message->load('mentions', 'images.file')]);
    }

    public function update(UpdateGroupMessageRequest $request, Group $group, GroupMessage $message, UpdateGroupMessage $action, ReplyReferences $replies): JsonResponse|RedirectResponse
    {
        $viewer = $this->viewer();

        try {
            $message = $action($viewer, $message, $request->validated('body'), $request->mentions());
        } catch (GroupTalkActionException) {
            abort(404);
        }

        if ($request->wantsJson()) {
            $message->load(GroupTalkMessages::WITH);

            return response()->json([
                // The words are what changed: the row keeps the chips it was drawn with.
                'message' => GroupMessageSerializer::message($message, GroupTalkPermissions::for($group, $viewer), [], $replies->of($group, $message)),
                // Which of this answer and a poll's is the later one.
                'version' => (int) $message->reactions_version,
            ])->header('Cache-Control', 'private, no-store');
        }

        return redirect()->route('group.talk.show', ['group' => $group, 'm' => $message->getKey()])->with('status', __('Saved.'));
    }

    public function showDelete(Request $request, Group $group, GroupMessage $message): View|RedirectResponse
    {
        abort_unless($message->group_id === $group->getKey(), 404);
        abort_unless(GroupTalkPermissions::for($group, $this->viewer())->canDelete($message), 404);

        // Modern confirms in its own action bar; the Classic viewer without the dialog script lands here.
        if (SurfaceResolver::resolve($request, 'group') === SurfaceResolver::MODERN) {
            return redirect()->route('group.talk.show', ['group' => $group, 'm' => $message->getKey()]);
        }

        $this->markLocalNavGroup($group);

        return view('group-talk.delete', ['group' => $group, 'message' => $message->load('author.avatar.file', 'mentions', 'images.file', 'pictureSticker.file')]);
    }

    public function delete(Request $request, Group $group, GroupMessage $message, DeleteGroupMessage $action): JsonResponse|RedirectResponse
    {
        abort_unless($message->group_id === $group->getKey(), 404);

        try {
            $action($this->viewer(), $message);
        } catch (GroupTalkActionException) {
            abort(404);
        }

        // The Classic dialog takes the row off the page itself; it has nowhere to be sent.
        if ($request->wantsJson()) {
            return response()->json(['ok' => true])->header('Cache-Control', 'private, no-store');
        }

        return redirect()->route('group.talk.show', $group)->with('status', __('Message deleted.'));
    }
}
