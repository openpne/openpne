<?php

namespace App\Features\Timeline;

use App\Features\Reactions\Actions\AddReaction;
use App\Features\Reactions\Actions\RemoveReaction;
use App\Features\Reactions\Exceptions\ReactionRefused;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Features\Reactions\Queries\Reactors;
use App\Features\Reactions\ReactionResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Reactions\StoreReactionRequest;
use App\Models\TimelinePost;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Reacting takes the thread's clearance, not the posting switch: the switch stops authoring, and
 * a site with it off still receives the automatic lines a reaction is the one answer to. The gate
 * runs before the emoji is validated, so an invalid payload gets the same 404 as a valid one.
 */
class TimelineReactionController extends Controller
{
    public function store(Request $request, TimelinePost $timelinePost, AddReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        $this->authorizeThread($timelinePost);
        $emoji = ReactionResponse::emoji($request, (new StoreReactionRequest)->rules(), $timelinePost, $this->screen($timelinePost));

        try {
            $action($this->viewer(), $timelinePost, $emoji, new TimelineReactionSurface);
        } catch (ReactionRefused) {
            abort(404);
        }

        return $this->state($request, $timelinePost, $reactions);
    }

    public function delete(Request $request, TimelinePost $timelinePost, RemoveReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        $this->authorizeThread($timelinePost);
        $emoji = ReactionResponse::emoji($request, StoreReactionRequest::removeRules(), $timelinePost, $this->screen($timelinePost));

        try {
            $action($this->viewer(), $timelinePost, $emoji, new TimelineReactionSurface);
        } catch (ReactionRefused) {
            abort(404);
        }

        return $this->state($request, $timelinePost, $reactions);
    }

    public function index(Request $request, TimelinePost $timelinePost, Reactors $reactors): JsonResponse|Response
    {
        $this->authorizeThread($timelinePost);

        return ReactionResponse::reactors($request, $reactors($timelinePost));
    }

    private function authorizeThread(TimelinePost $post): void
    {
        abort_unless(TimelineAccess::canViewThread($this->viewer(), $post), 404);
    }

    private function state(Request $request, TimelinePost $post, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        return ReactionResponse::written($request, $post, fn () => $reactions->of($this->viewer(), $post), $this->screen($post));
    }

    /** A reply's own URL only redirects to its thread, so a page answer goes to the thread directly. */
    private function screen(TimelinePost $post): string
    {
        return route('timeline.show', ['timelinePost' => $post->in_reply_to_id ?? $post->getKey()]);
    }
}
