<?php

namespace App\Features\Diary;

use App\Features\Post\PostAccess;
use App\Features\Reactions\Actions\AddReaction;
use App\Features\Reactions\Actions\RemoveReaction;
use App\Features\Reactions\Exceptions\ReactionRefused;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Features\Reactions\Queries\Reactors;
use App\Features\Reactions\ReactionInput;
use App\Features\Reactions\ReactionResponse;
use App\Http\Controllers\Controller;
use App\Models\Diary;
use App\Models\DiaryComment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * A comment is gated at its diary, as commenting is. The gate runs before the emoji is validated,
 * so an invalid payload gets the same 404 as a valid one and the diary id space is not an oracle.
 */
class DiaryReactionController extends Controller
{
    public function store(Request $request, Diary $diary, AddReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        return $this->add($request, $diary, $diary, $action, $reactions);
    }

    public function delete(Request $request, Diary $diary, RemoveReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        return $this->remove($request, $diary, $diary, $action, $reactions);
    }

    public function index(Diary $diary, Reactors $reactors): JsonResponse
    {
        $this->authorizeDiary($diary);

        return response()->json(['groups' => $reactors($this->viewer(), $diary)]);
    }

    public function storeComment(Request $request, DiaryComment $comment, AddReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        return $this->add($request, $comment->diary, $comment, $action, $reactions);
    }

    public function deleteComment(Request $request, DiaryComment $comment, RemoveReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        return $this->remove($request, $comment->diary, $comment, $action, $reactions);
    }

    public function indexComment(DiaryComment $comment, Reactors $reactors): JsonResponse
    {
        $this->authorizeDiary($comment->diary);

        return response()->json(['groups' => $reactors($this->viewer(), $comment)]);
    }

    private function add(Request $request, ?Diary $diary, Diary|DiaryComment $reactable, AddReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        $back = $this->authorizeDiary($diary);
        $emoji = ReactionResponse::emoji($request, ReactionInput::rules(), $reactable, $back);

        return $this->answer($request, fn () => $action($this->viewer(), $reactable, $emoji, new DiaryReactionSurface), $reactable, $reactions, $back);
    }

    private function remove(Request $request, ?Diary $diary, Diary|DiaryComment $reactable, RemoveReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        $back = $this->authorizeDiary($diary);
        $emoji = ReactionResponse::emoji($request, ReactionInput::removeRules(), $reactable, $back);

        return $this->answer($request, fn () => $action($this->viewer(), $reactable, $emoji, new DiaryReactionSurface), $reactable, $reactions, $back);
    }

    private function answer(Request $request, callable $write, Diary|DiaryComment $reactable, ReactionAggregates $reactions, string $back): JsonResponse|RedirectResponse
    {
        try {
            $write();
        } catch (ReactionRefused) {
            abort(404);
        }

        return ReactionResponse::written($request, $reactable, fn () => $reactions->of($this->viewer(), $reactable), $back);
    }

    /**
     * Null is a comment whose diary went between the route binding and this read: gone, so not found.
     */
    private function authorizeDiary(?Diary $diary): string
    {
        abort_unless($diary !== null && PostAccess::canView($this->viewer(), $diary), 404);

        return route('diary.show', $diary);
    }
}
