<?php

namespace App\Features\GroupEvent;

use App\Features\Group\BoardReactionSurface;
use App\Features\Reactions\Actions\AddReaction;
use App\Features\Reactions\Actions\RemoveReaction;
use App\Features\Reactions\Exceptions\ReactionRefused;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Features\Reactions\Queries\Reactors;
use App\Features\Reactions\ReactionResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Reactions\StoreReactionRequest;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Reacting takes the board's write permission, as commenting does; the reactor list its read permission.
 * The gate runs before the emoji is validated, so an invalid payload gets the same 404 as a valid one.
 */
class GroupEventReactionController extends Controller
{
    public function store(Request $request, GroupEvent $event, AddReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        return $this->add($request, $event, $event, $action, $reactions);
    }

    public function delete(Request $request, GroupEvent $event, RemoveReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        return $this->remove($request, $event, $event, $action, $reactions);
    }

    public function index(Request $request, GroupEvent $event, Reactors $reactors): JsonResponse|Response
    {
        abort_unless(GroupEventAccess::canViewEvent($this->board($event), $this->viewer()), 404);

        return ReactionResponse::reactors($request, $reactors($event));
    }

    public function storeComment(Request $request, GroupEventComment $comment, AddReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        return $this->add($request, $comment->event, $comment, $action, $reactions);
    }

    public function deleteComment(Request $request, GroupEventComment $comment, RemoveReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        return $this->remove($request, $comment->event, $comment, $action, $reactions);
    }

    public function indexComment(Request $request, GroupEventComment $comment, Reactors $reactors): JsonResponse|Response
    {
        abort_unless(GroupEventAccess::canViewEvent($this->board($comment->event), $this->viewer()), 404);

        return ReactionResponse::reactors($request, $reactors($comment));
    }

    private function add(Request $request, ?GroupEvent $event, GroupEvent|GroupEventComment $reactable, AddReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        $board = $this->board($event);
        abort_unless(GroupEventAccess::canComment($board, $this->viewer()), 404);
        $back = route('group.events.show', $board);
        $emoji = ReactionResponse::emoji($request, (new StoreReactionRequest)->rules(), $reactable, $back);

        return $this->answer($request, fn () => $action($this->viewer(), $reactable, $emoji, new BoardReactionSurface), $reactable, $reactions, $back);
    }

    private function remove(Request $request, ?GroupEvent $event, GroupEvent|GroupEventComment $reactable, RemoveReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        $board = $this->board($event);
        abort_unless(GroupEventAccess::canComment($board, $this->viewer()), 404);
        $back = route('group.events.show', $board);
        $emoji = ReactionResponse::emoji($request, StoreReactionRequest::removeRules(), $reactable, $back);

        return $this->answer($request, fn () => $action($this->viewer(), $reactable, $emoji, new BoardReactionSurface), $reactable, $reactions, $back);
    }

    private function answer(Request $request, callable $write, GroupEvent|GroupEventComment $reactable, ReactionAggregates $reactions, string $back): JsonResponse|RedirectResponse
    {
        try {
            $write();
        } catch (ReactionRefused) {
            abort(404);
        }

        return ReactionResponse::written($request, $reactable, fn () => $reactions->of($this->viewer(), $reactable), $back);
    }

    /** Null, or an event whose group went, is a board deleted between the route binding and this read: gone, so not found. */
    private function board(?GroupEvent $event): GroupEvent
    {
        abort_unless($event !== null && $event->group !== null, 404);

        return $event;
    }
}
