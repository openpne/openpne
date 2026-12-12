<?php

namespace App\Features\GroupTalk;

use App\Features\GroupTalk\Actions\AddMessageReaction;
use App\Features\GroupTalk\Actions\RemoveMessageReaction;
use App\Features\GroupTalk\Exceptions\GroupTalkActionException;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Features\Reactions\Queries\Reactors;
use App\Features\Reactions\ReactionResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Reactions\StoreReactionRequest;
use App\Models\Group;
use App\Models\GroupMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Adding and removing are two URLs rather than one toggle, so a tap that is retried, doubled or
 * racing the poll settles where the member pointed.
 * The gate runs before the emoji is validated, so an invalid payload gets the same 404 as a valid one.
 */
class GroupTalkReactionController extends Controller
{
    public function store(Request $request, Group $group, GroupMessage $message, AddMessageReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        $this->authorizeWrite($group, $message);
        $emoji = ReactionResponse::emoji($request, (new StoreReactionRequest)->rules(), $message, $this->screen($group, $message));

        try {
            $action($this->viewer(), $message, $emoji);
        } catch (GroupTalkActionException) {
            abort(404);
        }

        return $this->state($request, $group, $message, $reactions);
    }

    /**
     * The emoji is checked for shape only, never against the vocabulary: a member holds reactions
     * from whatever the site offered at the time, and narrowing it must not strand them.
     */
    public function delete(Request $request, Group $group, GroupMessage $message, RemoveMessageReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        $this->authorizeWrite($group, $message);
        $emoji = ReactionResponse::emoji($request, StoreReactionRequest::removeRules(), $message, $this->screen($group, $message));

        try {
            $action($this->viewer(), $message, $emoji);
        } catch (GroupTalkActionException) {
            abort(404);
        }

        return $this->state($request, $group, $message, $reactions);
    }

    public function index(Request $request, Group $group, GroupMessage $message, Reactors $reactors): JsonResponse|Response
    {
        abort_unless($message->group_id === $group->getKey(), 404);
        abort_unless(GroupTalkAccess::canView($group, $this->viewer()), 404);

        return ReactionResponse::reactors($request, $reactors($message));
    }

    private function authorizeWrite(Group $group, GroupMessage $message): void
    {
        abort_unless($message->group_id === $group->getKey(), 404);
        abort_unless(GroupTalkAccess::canPost($group, $this->viewer()), 404);
    }

    private function state(Request $request, Group $group, GroupMessage $message, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        return ReactionResponse::written($request, $message, fn () => $reactions->of($this->viewer(), $message), $this->screen($group, $message));
    }

    /** `m` makes the talk page the one holding the message, however far back it is. */
    private function screen(Group $group, GroupMessage $message): string
    {
        return route('group.talk.show', ['group' => $group, 'm' => $message->getKey()]);
    }
}
