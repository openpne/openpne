<?php

namespace App\Features\GroupEvent;

use App\Features\Group\GroupMembership;
use App\Features\Group\GroupPlace;
use App\Features\Group\Serializers\GroupSerializer;
use App\Features\GroupEvent\Actions\CreateEvent;
use App\Features\GroupEvent\Actions\DeleteEvent;
use App\Features\GroupEvent\Actions\UpdateEvent;
use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Features\GroupEvent\Queries\EventParticipants;
use App\Features\GroupEvent\Queries\ListGroupEvents;
use App\Features\GroupEvent\Queries\ListJoinedGroupEvents;
use App\Features\GroupEvent\Queries\ShowEvent;
use App\Features\GroupEvent\Serializers\GroupEventSerializer;
use App\Features\Home\Serializers\HomeSerializer;
use App\Features\Notifications\ConsumeNotificationRows;
use App\Features\Notifications\NotificationTarget;
use App\Features\Polls\Serializers\PollSerializer;
use App\Features\Reactions\Queries\FriendReactors;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Features\Reactions\ReactionVocabulary;
use App\Features\Stickers\WordSticker;
use App\Files\AttachmentShape;
use App\Files\ImageEdit;
use App\Files\PostAttachments;
use App\Http\Controllers\Concerns\RespondsWithSurface;
use App\Http\Controllers\Controller;
use App\Http\Requests\GroupEvent\StoreEventRequest;
use App\Http\Requests\GroupEvent\UpdateEventRequest;
use App\LinkCard\LinkCardSync;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupEventSlot;
use App\Models\GroupEventWait;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\Database\CountAfterCut;
use App\Support\SnsSettingKey;
use App\Support\Stream\StreamProps;
use App\Support\SurfaceResolver;
use App\Support\ViewerRelations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Board-level gates key on Group and call GroupEventAccess directly; event-level gates go through
 * GroupEventPolicy via Gate. Every failure is a 404.
 */
class GroupEventController extends Controller
{
    use RespondsWithSurface;

    public function recent(Request $request, ListJoinedGroupEvents $query): View|InertiaResponse
    {
        $events = $query($this->viewer());

        return $this->respondWith($request, 'group', [
            SurfaceResolver::CLASSIC => fn () => view('group-event.recent', ['events' => $events]),
            SurfaceResolver::MODERN => function () use ($events) {
                // Loaded here, not in the shared query: the Classic list draws neither.
                CountAfterCut::load($events->getCollection()->load('group.image'), ...GroupEvent::HEADS);

                return Inertia::render('group/event/recent', ['events' => HomeSerializer::activityPaginator($events, OwnEventParts::of($this->viewer(), $events->items()))]);
            },
        ]);
    }

    public function index(Request $request, Group $group, ListGroupEvents $query): View|InertiaResponse
    {
        $viewer = $this->viewer();
        abort_unless(GroupEventAccess::canViewBoard($group, $viewer), 404);
        $events = $query($group);
        $canPost = GroupEventAccess::canPostEvent($group, $viewer);

        return $this->respondWith($request, 'group', [
            SurfaceResolver::CLASSIC => function () use ($group, $events, $canPost) {
                $this->markLocalNavGroup($group);

                return view('group-event.index', [
                    'group' => $group,
                    'events' => $events,
                    'canPost' => $canPost,
                ]);
            },
            SurfaceResolver::MODERN => fn () => Inertia::render('group/event/index', [
                'group' => GroupSerializer::summary($group),
                'events' => GroupEventSerializer::paginator($events, OwnEventParts::of($viewer, $events->items())),
                'canPost' => $canPost,
                'openSections' => GroupPlace::openSections($group, $viewer),
            ]),
        ]);
    }

    public function show(Request $request, int $event, ShowEvent $query, LinkCardSync $linkCards, ConsumeNotificationRows $feedRows, ReactionAggregates $reactions, FriendReactors $friendReactors): View|InertiaResponse
    {
        $found = $query($event);
        abort_if($found === null, 404);
        $viewer = $this->viewer();
        app(ViewerRelations::class)->warmRoles($viewer, [$found->group_id]);
        abort_unless(GroupEventAccess::canViewEvent($found, $viewer), 404);
        $linkCards->ensure($found);
        $feedRows->markTargetsRead((int) $viewer->getKey(), NotificationTarget::event((int) $found->getKey()));

        return $this->respondWith($request, 'group', [
            SurfaceResolver::CLASSIC => function () use ($request, $found, $viewer, $linkCards, $reactions, $friendReactors) {
                $this->markLocalNavGroup($found->group);

                $thread = GroupEventCommentThread::paginate($found, $request->query('order'), $request->query('page'));
                // The comments this page renders, as the body was above: a comment is a body of its
                // own, and this is the page it is read on (LinkCardSync::ensureAll).
                $linkCards->ensureAll($thread->comments);

                $canComment = GroupEventAccess::canComment($found, $viewer);

                return view('group-event.show', [
                    'reactionVocabulary' => ReactionVocabulary::offered(),
                    'eventReactions' => $reactions->of($viewer, $found),
                    'commentReactions' => $reactions($viewer, GroupEventComment::class, $thread->comments->modelKeys()),
                    // Drawn only for who may comment (x-classic.reactions canList), so read only for them.
                    'eventFriendReactors' => $canComment ? $friendReactors->of($viewer, $found) : [],
                    'commentFriendReactors' => $canComment ? $friendReactors($viewer, GroupEventComment::class, $thread->comments->modelKeys()) : [],
                    'commentReplyLink' => (bool) app(SnsSettingService::class)->get(SnsSettingKey::GroupEventCommentReply),
                    'event' => $found,
                    'thread' => $thread,
                    'canComment' => $canComment,
                    'canEdit' => GroupEventAccess::canEditEvent($found, $viewer),
                    'canDelete' => GroupEventAccess::canDeleteEvent($found, $viewer),
                    'isParticipant' => $found->isParticipant($viewer),
                    'isClosed' => $found->isClosed(),
                    'isExpired' => $found->isExpired(),
                    'isFull' => $found->isFull(),
                    'acceptsWaiting' => $found->accepts_waiting,
                    'waitingCount' => EventWaitingList::countOf($found),
                    'waitingPosition' => EventWaitingList::positionOf($found, $viewer),
                    ...$this->slots($found, $viewer),
                ]);
            },
            SurfaceResolver::MODERN => function () use ($request, $found, $viewer, $linkCards, $reactions) {
                $found->loadMissing('member.avatar.file');
                $thread = GroupEventCommentThread::paginate($found, $request->query('order'), $request->query('page'));
                $linkCards->ensureAll($thread->comments);
                $canComment = GroupEventAccess::canComment($found, $viewer);

                return Inertia::render('group/event/show', [
                    'group' => GroupSerializer::summary($found->group),
                    'event' => GroupEventSerializer::detail($found, $viewer, $reactions->of($viewer, $found)),
                    'thread' => GroupEventSerializer::thread($thread, $viewer, $reactions($viewer, GroupEventComment::class, $thread->comments->modelKeys())),
                    'canComment' => $canComment,
                    'stickers' => $canComment ? WordSticker::offeredIn($found->group, $viewer) : null,
                    'reactionVocabulary' => ReactionVocabulary::offered(),
                    'renderGeneration' => StreamProps::generation(),
                    'canEdit' => GroupEventAccess::canEditEvent($found, $viewer),
                    'canCopy' => GroupEventAccess::canPostEvent($found->group, $viewer),
                    'canDelete' => GroupEventAccess::canDeleteEvent($found, $viewer),
                    'years' => EventYears::beside($found),
                    'yearCandidates' => GroupEventAccess::canPostEvent($found->group, $viewer) ? EventYears::candidates($found) : [],
                    'joinPending' => ! $canComment && GroupMembership::isPending($found->group, $viewer),
                    'isParticipant' => $found->isParticipant($viewer),
                    'roster' => match (true) {
                        $found->isClosed() => 'closed',
                        $found->isExpired() => 'expired',
                        default => 'open',
                    },
                    'isFull' => $found->isFull(),
                    'acceptsWaiting' => $found->accepts_waiting,
                    'waitingCount' => EventWaitingList::countOf($found),
                    'waitingPosition' => EventWaitingList::positionOf($found, $viewer),
                    ...$this->slots($found, $viewer),
                    'openSections' => GroupPlace::openSections($found->group, $viewer),
                ]);
            },
        ]);
    }

    public function new(Request $request, Group $group): View|InertiaResponse
    {
        abort_unless(GroupEventAccess::canPostEvent($group, $this->viewer()), 404);
        $source = $request->has('copy_of')
            ? GroupEventAccess::copySource($group, $this->viewer(), $request->query('copy_of')) ?? abort(404)
            : null;

        return $this->respondWith($request, 'group', [
            SurfaceResolver::CLASSIC => function () use ($group) {
                $this->markLocalNavGroup($group);

                return view('group-event.new', ['group' => $group]);
            },
            SurfaceResolver::MODERN => fn () => Inertia::render('group/event/edit', [
                'group' => GroupSerializer::summary($group),
                'event' => null,
                'copyOf' => $source === null ? null : [
                    ...$this->formValues($source),
                    'openDate' => '',
                    'slots' => $source->slots->map(static fn (GroupEventSlot $slot): array => ['id' => null, 'name' => $slot->name, 'capacity' => $slot->capacity])->all(),
                    'applicationDeadline' => null,
                    'participantCount' => 0,
                    'hasPoll' => false,
                    'heldYearly' => EventYears::looksYearly($source),
                ],
                'composeEditor' => $this->viewer()->composeEditor()->value,
            ]),
        ]);
    }

    public function store(StoreEventRequest $request, Group $group, CreateEvent $action): RedirectResponse
    {
        try {
            $event = $action($this->viewer(), $group, $request->toData(), $request->attachments(), $request->pollDraft());
        } catch (GroupEventActionException) {
            abort(404);
        }
        $source = $request->boolean('same_occasion') ? GroupEventAccess::copySource($group, $this->viewer(), $request->input('copy_of')) : null;
        if ($source !== null) {
            EventYears::link($source, [$event->getKey()]);
        }

        return $this->redirectToEvent($request, $event)->with('status', __('Event posted.'));
    }

    public function edit(Request $request, GroupEvent $event): View|InertiaResponse
    {
        abort_unless(Gate::allows('update', $event), 404);
        $event->loadMissing('group', 'images.file');

        return $this->respondWith($request, 'group', [
            SurfaceResolver::CLASSIC => function () use ($event) {
                $this->markLocalNavGroup($event->group);

                return view('group-event.edit', ['event' => $event]);
            },
            SurfaceResolver::MODERN => fn () => Inertia::render('group/event/edit', [
                'group' => GroupSerializer::summary($event->group),
                'event' => $this->formValues($event),
                'copyOf' => null,
                'composeEditor' => $this->viewer()->composeEditor()->value,
            ]),
        ]);
    }

    public function update(UpdateEventRequest $request, GroupEvent $event, UpdateEvent $action): RedirectResponse
    {
        try {
            $action($this->viewer(), $event, $request->toData(), ImageEdit::fromRequest($request), $request->pollDraft());
        } catch (GroupEventActionException) {
            abort(404);
        }

        return $this->redirectToEvent($request, $event)->with('status', __('Event updated.'));
    }

    public function showDelete(Request $request, GroupEvent $event): View|RedirectResponse
    {
        abort_unless(Gate::allows('delete', $event), 404);

        if (SurfaceResolver::resolve($request, 'group') === SurfaceResolver::MODERN) {
            return redirect()->route('group.events.show', $event);
        }

        return $this->classic('group-event.delete', ['event' => $event]);
    }

    public function delete(Request $request, GroupEvent $event, DeleteEvent $action): RedirectResponse
    {
        $group = $event->group;

        try {
            $action($this->viewer(), $event);
        } catch (GroupEventActionException) {
            abort(404);
        }

        // OpenPNE 3 returns to the community home after deleting an event.
        return redirect()->route('group.show', $group)
            ->with('status', __('Event deleted.'));
    }

    public function memberList(Request $request, GroupEvent $event, EventParticipants $query): View|InertiaResponse
    {
        $viewer = $this->viewer();
        abort_unless(GroupEventAccess::canViewEvent($event, $viewer), 404);
        $participants = $query($event);

        return $this->respondWith($request, 'group', [
            SurfaceResolver::CLASSIC => function () use ($event, $participants) {
                $this->markLocalNavGroup($event->group);

                return view('group-event.member-list', [
                    'event' => $event,
                    'participants' => $participants,
                    'waiting' => $this->waiting($event),
                    'waitingCount' => EventWaitingList::countOf($event),
                    'slots' => EventSlots::overview($event),
                    'nonMembers' => EventNonMembers::shownTo($event, $this->viewer()),
                ]);
            },
            SurfaceResolver::MODERN => function () use ($event, $participants, $viewer) {
                $event->loadMissing('group');

                return Inertia::render('group/event/members', [
                    'group' => GroupSerializer::summary($event->group),
                    'event' => GroupEventSerializer::detail($event, $viewer, []),
                    'participants' => GroupEventSerializer::participantPaginator($participants),
                    'waiting' => $this->waiting($event)->map(static fn (GroupEventWait $wait): array => [...GroupEventSerializer::participant($wait->member), 'slotId' => $wait->group_event_slot_id])->values()->all(),
                    'waitingCount' => EventWaitingList::countOf($event),
                    'slots' => EventSlots::overview($event),
                    'nonMembers' => EventNonMembers::shownTo($event, $viewer),
                    'openSections' => GroupPlace::openSections($event->group, $viewer),
                ]);
            },
        ]);
    }

    /** @return array{slots: list<array<string, mixed>>, slotId: int|null, waitingSlotId: int|null} the reader's own beside them all */
    private function slots(GroupEvent $event, Member $viewer): array
    {
        $slots = EventSlots::overview($event);

        return [
            'slots' => $slots,
            'slotId' => $slots === [] ? null : EventSlots::of($event, $viewer)?->getKey(),
            'waitingSlotId' => $slots === [] ? null : EventWaitingList::everyoneOf($event)->where('member_id', $viewer->getKey())->first()?->group_event_slot_id,
        ];
    }

    /** @return Collection<int, GroupEventWait> in turn, at most EventWaitingList::NAMES in all */
    private function waiting(GroupEvent $event): Collection
    {
        $split = $event->slots->isNotEmpty();
        if (! $split && $event->capacity === null) {
            return new Collection;
        }

        return EventWaitingList::everyoneOf($event)
            ->when($split, static fn (Builder $query) => $query->whereIntegerInRaw('group_event_slot_id', $event->slots->whereNotNull('capacity')->modelKeys()), static fn (Builder $query) => $query->whereNull('group_event_slot_id'))
            ->with('member.avatar.file')
            ->limit(EventWaitingList::NAMES)
            ->get();
    }

    /** One answer for both surfaces, though only Modern has a button for it. */
    public function calendar(Request $request, GroupEvent $event): Response|RedirectResponse
    {
        abort_unless(GroupEventAccess::canViewEvent($event, $this->viewer()), 404);

        // The Modern login goes on to where a guest was heading as an Inertia visit, which cannot take a file.
        if ($request->hasHeader('X-Inertia')) {
            return redirect()->route('group.events.show', $event);
        }

        return response(EventCalendarFile::contents($event, route('group.events.show', $event)), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => EventCalendarFile::disposition($event),
        ]);
    }

    /**
     * Form-shaped: the date widgets need Y-m-d, not the ISO datetime the detail carries.
     *
     * @return array<string, mixed>
     */
    private function formValues(GroupEvent $event): array
    {
        ['images' => $images, 'files' => $files] = PostAttachments::partition($event->loadMissing('images.file')->images);

        return [
            'id' => $event->getKey(),
            'name' => $event->name,
            'body' => $event->body,
            'format' => $event->format->value,
            'openDate' => $event->open_date->format('Y-m-d'),
            'openTime' => $event->open_time,
            'openDateComment' => $event->open_date_comment ?? '',
            'area' => $event->area ?? '',
            'applicationDeadline' => $event->application_deadline?->format('Y-m-d'),
            'capacity' => $event->capacity,
            'acceptsWaiting' => $event->accepts_waiting,
            'slots' => $event->slots->map(static fn (GroupEventSlot $slot): array => ['id' => $slot->getKey(), 'name' => $slot->name, 'capacity' => $slot->capacity])->all(),
            'participantCount' => $event->participantCount(),
            'hasPoll' => PollSerializer::of($event, $this->viewer()) !== null,
            'images' => $images->map([GroupEventSerializer::class, 'image'])->all(),
            'files' => $files->map([AttachmentShape::class, 'of'])->all(),
        ];
    }

    /** Both surfaces key off {event}, so $request selects nothing here. */
    private function redirectToEvent(Request $request, GroupEvent $event): RedirectResponse
    {
        return redirect()->route('group.events.show', $event);
    }

    private function classic(string $view, array $data = []): View
    {
        $group = ($data['event'] ?? null)?->group;
        if ($group instanceof Group) {
            $this->markLocalNavGroup($group);
        }

        return $this->classicPage($view, $data);
    }
}
