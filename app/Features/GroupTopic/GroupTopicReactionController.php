<?php

namespace App\Features\GroupTopic;

use App\Features\Group\BoardReactionSurface;
use App\Features\Reactions\Actions\AddReaction;
use App\Features\Reactions\Actions\RemoveReaction;
use App\Features\Reactions\Exceptions\ReactionRefused;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Features\Reactions\Queries\Reactors;
use App\Features\Reactions\ReactionResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Reactions\StoreReactionRequest;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Reacting takes the board's write permission, as commenting does; the reactor list its read permission.
 * The gate runs before the emoji is validated, so an invalid payload gets the same 404 as a valid one.
 */
class GroupTopicReactionController extends Controller
{
    public function store(Request $request, GroupTopic $topic, AddReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        return $this->add($request, $topic, $topic, $action, $reactions);
    }

    public function delete(Request $request, GroupTopic $topic, RemoveReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        return $this->remove($request, $topic, $topic, $action, $reactions);
    }

    public function index(Request $request, GroupTopic $topic, Reactors $reactors): JsonResponse|Response
    {
        abort_unless(GroupTopicAccess::canViewTopic($this->board($topic), $this->viewer()), 404);

        return ReactionResponse::reactors($request, $reactors($topic));
    }

    public function storeComment(Request $request, GroupTopicComment $comment, AddReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        return $this->add($request, $comment->topic, $comment, $action, $reactions);
    }

    public function deleteComment(Request $request, GroupTopicComment $comment, RemoveReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        return $this->remove($request, $comment->topic, $comment, $action, $reactions);
    }

    public function indexComment(Request $request, GroupTopicComment $comment, Reactors $reactors): JsonResponse|Response
    {
        abort_unless(GroupTopicAccess::canViewTopic($this->board($comment->topic), $this->viewer()), 404);

        return ReactionResponse::reactors($request, $reactors($comment));
    }

    private function add(Request $request, ?GroupTopic $topic, GroupTopic|GroupTopicComment $reactable, AddReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        $board = $this->board($topic);
        abort_unless(GroupTopicAccess::canComment($board, $this->viewer()), 404);
        $back = route('group.topics.show', $board);
        $emoji = ReactionResponse::emoji($request, (new StoreReactionRequest)->rules(), $reactable, $back);

        return $this->answer($request, fn () => $action($this->viewer(), $reactable, $emoji, new BoardReactionSurface), $reactable, $reactions, $back);
    }

    private function remove(Request $request, ?GroupTopic $topic, GroupTopic|GroupTopicComment $reactable, RemoveReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        $board = $this->board($topic);
        abort_unless(GroupTopicAccess::canComment($board, $this->viewer()), 404);
        $back = route('group.topics.show', $board);
        $emoji = ReactionResponse::emoji($request, StoreReactionRequest::removeRules(), $reactable, $back);

        return $this->answer($request, fn () => $action($this->viewer(), $reactable, $emoji, new BoardReactionSurface), $reactable, $reactions, $back);
    }

    private function answer(Request $request, callable $write, GroupTopic|GroupTopicComment $reactable, ReactionAggregates $reactions, string $back): JsonResponse|RedirectResponse
    {
        try {
            $write();
        } catch (ReactionRefused) {
            abort(404);
        }

        return ReactionResponse::written($request, $reactable, fn () => $reactions->of($this->viewer(), $reactable), $back);
    }

    /** Null, or a topic whose group went, is a board deleted between the route binding and this read: gone, so not found. */
    private function board(?GroupTopic $topic): GroupTopic
    {
        abort_unless($topic !== null && $topic->group !== null, 404);

        return $topic;
    }
}
