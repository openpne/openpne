<?php

namespace App\Features\GroupTopic;

use App\Features\Group\GroupMembership;
use App\Features\Group\GroupPlace;
use App\Features\Group\Serializers\GroupSerializer;
use App\Features\GroupTopic\Actions\CreateTopic;
use App\Features\GroupTopic\Actions\DeleteTopic;
use App\Features\GroupTopic\Actions\UpdateTopic;
use App\Features\GroupTopic\Exceptions\GroupTopicActionException;
use App\Features\GroupTopic\Queries\ListGroupTopics;
use App\Features\GroupTopic\Queries\ListJoinedGroupTopics;
use App\Features\GroupTopic\Queries\ShowTopic;
use App\Features\GroupTopic\Serializers\GroupTopicSerializer;
use App\Features\Home\Serializers\HomeSerializer;
use App\Features\Notifications\ConsumeNotificationRows;
use App\Features\Notifications\NotificationTarget;
use App\Features\Reactions\Queries\FriendReactors;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Features\Reactions\ReactionVocabulary;
use App\Features\Stickers\WordSticker;
use App\Files\ImageEdit;
use App\Http\Controllers\Concerns\RespondsWithSurface;
use App\Http\Controllers\Controller;
use App\Http\Requests\GroupTopic\StoreTopicRequest;
use App\Http\Requests\GroupTopic\UpdateTopicRequest;
use App\LinkCard\LinkCardSync;
use App\Models\Group;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Services\SnsSettingService;
use App\Support\SentOnce;
use App\Support\SnsSettingKey;
use App\Support\Stream\StreamProps;
use App\Support\SurfaceResolver;
use App\Support\ViewerRelations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Board-level gates key on Group and call GroupTopicAccess directly; topic-level gates go through
 * GroupTopicPolicy via Gate. Every failure is a 404, hiding the topic's existence.
 */
class GroupTopicController extends Controller
{
    use RespondsWithSurface;

    public function recent(Request $request, ListJoinedGroupTopics $query): View|InertiaResponse
    {
        $topics = $query($this->viewer());

        return $this->respondWith($request, 'group', [
            SurfaceResolver::CLASSIC => fn () => view('group-topic.recent', ['topics' => $topics]),
            SurfaceResolver::MODERN => function () use ($topics) {
                $topics->getCollection()->load('group.image');

                return Inertia::render('group/topic/recent', ['topics' => HomeSerializer::activityPaginator($topics)]);
            },
        ]);
    }

    public function index(Request $request, Group $group, ListGroupTopics $query): View|InertiaResponse
    {
        $viewer = $this->viewer();
        abort_unless(GroupTopicAccess::canViewBoard($group, $viewer), 404);
        $topics = $query($group);
        $canPost = GroupTopicAccess::canPostTopic($group, $viewer);

        return $this->respondWith($request, 'group', [
            SurfaceResolver::CLASSIC => function () use ($group, $topics, $canPost) {
                $this->markLocalNavGroup($group);

                return view('group-topic.index', [
                    'group' => $group,
                    'topics' => $topics,
                    'canPost' => $canPost,
                ]);
            },
            SurfaceResolver::MODERN => fn () => Inertia::render('group/topic/index', [
                'group' => GroupSerializer::summary($group),
                'topics' => GroupTopicSerializer::paginator($topics),
                'canPost' => $canPost,
                'openSections' => GroupPlace::openSections($group, $viewer),
            ]),
        ]);
    }

    public function show(Request $request, int $topic, ShowTopic $query, LinkCardSync $linkCards, ConsumeNotificationRows $feedRows, ReactionAggregates $reactions, FriendReactors $friendReactors): View|InertiaResponse
    {
        $found = $query($topic);
        abort_if($found === null, 404);
        $viewer = $this->viewer();
        app(ViewerRelations::class)->warmRoles($viewer, [$found->group_id]);
        abort_unless(GroupTopicAccess::canViewTopic($found, $viewer), 404);
        // After the authorization decision, and only on the detail page: a board index renders many
        // topics, and asking on each would queue a page's worth of jobs for someone scrolling past.
        $linkCards->ensure($found);
        $feedRows->markTargetsRead((int) $viewer->getKey(), NotificationTarget::topic((int) $found->getKey()));

        return $this->respondWith($request, 'group', [
            SurfaceResolver::CLASSIC => function () use ($request, $found, $viewer, $linkCards, $reactions, $friendReactors) {
                $this->markLocalNavGroup($found->group);

                $thread = GroupTopicCommentThread::paginate($found, $request->query('order'), $request->query('page'));
                // The comments this page renders, as the root was above: a comment is a body of its
                // own, and this is the page it is read on (LinkCardSync::ensureAll).
                $linkCards->ensureAll($thread->comments);

                $canComment = GroupTopicAccess::canComment($found, $viewer);

                return view('group-topic.show', [
                    'reactionVocabulary' => ReactionVocabulary::offered(),
                    'topicReactions' => $reactions->of($viewer, $found),
                    'commentReactions' => $reactions($viewer, GroupTopicComment::class, $thread->comments->modelKeys()),
                    // Drawn only for who may comment (x-classic.reactions canList), so read only for them.
                    'topicFriendReactors' => $canComment ? $friendReactors->of($viewer, $found) : [],
                    'commentFriendReactors' => $canComment ? $friendReactors($viewer, GroupTopicComment::class, $thread->comments->modelKeys()) : [],
                    'commentReplyLink' => (bool) app(SnsSettingService::class)->get(SnsSettingKey::GroupTopicCommentReply),
                    'topic' => $found,
                    'thread' => $thread,
                    'canComment' => $canComment,
                    'canEdit' => GroupTopicAccess::canEditTopic($found, $viewer),
                    'canDelete' => GroupTopicAccess::canDeleteTopic($found, $viewer),
                ]);
            },
            SurfaceResolver::MODERN => function () use ($request, $found, $viewer, $linkCards, $reactions) {
                $found->loadMissing('member.avatar.file');
                $thread = GroupTopicCommentThread::paginate($found, $request->query('order'), $request->query('page'));
                $linkCards->ensureAll($thread->comments);
                $canComment = GroupTopicAccess::canComment($found, $viewer);

                return Inertia::render('group/topic/show', [
                    'group' => GroupSerializer::summary($found->group),
                    'topic' => GroupTopicSerializer::detail($found, $viewer, $reactions->of($viewer, $found)),
                    'thread' => GroupTopicSerializer::thread($thread, $viewer, $reactions($viewer, GroupTopicComment::class, $thread->comments->modelKeys())),
                    'canComment' => $canComment,
                    'stickers' => $canComment ? WordSticker::offeredIn($found->group, $viewer) : null,
                    'joinPending' => ! $canComment && GroupMembership::isPending($found->group, $viewer),
                    'reactionVocabulary' => ReactionVocabulary::offered(),
                    'renderGeneration' => StreamProps::generation(),
                    'canEdit' => GroupTopicAccess::canEditTopic($found, $viewer),
                    'canDelete' => GroupTopicAccess::canDeleteTopic($found, $viewer),
                    'openSections' => GroupPlace::openSections($found->group, $viewer),
                ]);
            },
        ]);
    }

    public function new(Request $request, Group $group): View|InertiaResponse
    {
        abort_unless(GroupTopicAccess::canPostTopic($group, $this->viewer()), 404);

        return $this->respondWith($request, 'group', [
            SurfaceResolver::CLASSIC => function () use ($group) {
                $this->markLocalNavGroup($group);

                return view('group-topic.new', ['group' => $group]);
            },
            SurfaceResolver::MODERN => fn () => Inertia::render('group/topic/edit', [
                'group' => GroupSerializer::summary($group),
                'topic' => null,
                'composeEditor' => $this->viewer()->composeEditor()->value,
            ]),
        ]);
    }

    public function store(StoreTopicRequest $request, Group $group, CreateTopic $action, SentOnce $once): RedirectResponse
    {
        try {
            $topic = $once->write($request, GroupTopic::class, fn (): GroupTopic => $action($this->viewer(), $group, $request->toData(), $request->file('images', []), $request->pollDraft()));
        } catch (GroupTopicActionException) {
            abort(404);
        }

        return $this->redirectToTopic($request, $topic)->with('status', __('%Topic% posted.'));
    }

    public function edit(Request $request, GroupTopic $topic): View|InertiaResponse
    {
        abort_unless(Gate::allows('update', $topic), 404);
        $topic->loadMissing('group', 'images.file');

        return $this->respondWith($request, 'group', [
            SurfaceResolver::CLASSIC => function () use ($topic) {
                $this->markLocalNavGroup($topic->group);

                return view('group-topic.edit', ['topic' => $topic]);
            },
            SurfaceResolver::MODERN => fn () => Inertia::render('group/topic/edit', [
                'group' => GroupSerializer::summary($topic->group),
                'topic' => GroupTopicSerializer::detail($topic, $this->viewer(), []),
                'composeEditor' => $this->viewer()->composeEditor()->value,
            ]),
        ]);
    }

    public function update(UpdateTopicRequest $request, GroupTopic $topic, UpdateTopic $action): RedirectResponse
    {
        try {
            $action($this->viewer(), $topic, $request->toData(), ImageEdit::fromRequest($request), $request->pollDraft());
        } catch (GroupTopicActionException) {
            abort(404);
        }

        return $this->redirectToTopic($request, $topic)->with('status', __('%Topic% updated.'));
    }

    public function showDelete(Request $request, GroupTopic $topic): View|RedirectResponse
    {
        abort_unless(Gate::allows('delete', $topic), 404);

        if (SurfaceResolver::resolve($request, 'group') === SurfaceResolver::MODERN) {
            return redirect()->route('group.topics.show', $topic);
        }

        return $this->classic('group-topic.delete', ['topic' => $topic]);
    }

    public function delete(Request $request, GroupTopic $topic, DeleteTopic $action): RedirectResponse
    {
        $group = $topic->group;

        try {
            $action($this->viewer(), $topic);
        } catch (GroupTopicActionException) {
            abort(404);
        }

        // OpenPNE 3 returns to the group home after deleting a topic.
        return redirect()->route('group.show', $group)
            ->with('status', __('%Topic% deleted.'));
    }

    /** Both surfaces key off {topic}, so $request selects nothing here. */
    private function redirectToTopic(Request $request, GroupTopic $topic): RedirectResponse
    {
        return redirect()->route('group.topics.show', $topic);
    }

    private function classic(string $view, array $data = []): View
    {
        $group = ($data['topic'] ?? null)?->group;
        if ($group instanceof Group) {
            $this->markLocalNavGroup($group);
        }

        return $this->classicPage($view, $data);
    }
}
