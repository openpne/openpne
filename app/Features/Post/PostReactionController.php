<?php

declare(strict_types=1);

namespace App\Features\Post;

use App\Features\Reactions\Actions\AddReaction;
use App\Features\Reactions\Actions\RemoveReaction;
use App\Features\Reactions\Exceptions\ReactionRefused;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Features\Reactions\Queries\Reactors;
use App\Features\Reactions\ReactionInput;
use App\Features\Reactions\ReactionResponse;
use App\Features\Timeline\ReplyWindow;
use App\Http\Controllers\Controller;
use App\Models\Post;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The reactions of a post of any kind; {@see PostKind::reactionRoutes()} names the routes. */
class PostReactionController extends Controller
{
    public function store(Request $request, AddReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        return $this->write($request, $action, ReactionInput::rules(), $reactions);
    }

    /**
     * The emoji is checked for shape only, never against the vocabulary: a member holds reactions
     * from whatever the site offered at the time, and narrowing it must not strand them.
     */
    public function delete(Request $request, RemoveReaction $action, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        return $this->write($request, $action, ReactionInput::removeRules(), $reactions);
    }

    public function index(Request $request, Reactors $reactors): JsonResponse
    {
        $post = $this->post($request);
        abort_unless(PostAccess::canView($this->viewer(), $post), 404);

        return response()->json(['groups' => $reactors($this->viewer(), $post)]);
    }

    private function write(Request $request, AddReaction|RemoveReaction $action, array $rules, ReactionAggregates $reactions): JsonResponse|RedirectResponse
    {
        $post = $this->post($request);
        abort_unless(PostAccess::canAnswer($this->viewer(), $post), 404);
        $back = self::screen($post);
        $emoji = ReactionResponse::emoji($request, $rules, $post, $back);

        try {
            $action($this->viewer(), $post, $emoji);
        } catch (ReactionRefused) {
            abort(404);
        }

        return ReactionResponse::written($request, $post, fn () => $reactions->of($this->viewer(), $post), $back);
    }

    private function post(Request $request): Post
    {
        $kind = PostKind::from($request->route('kind'));
        $post = $kind->model()::findOrFail($request->route($kind->reactionRoutes()[2]));
        abort_unless($kind !== PostKind::Talk || (int) $request->route('group') === (int) $post->group_id, 404);

        return $post;
    }

    /** A reply's own URL only redirects into its thread, and `m` makes the talk page the one holding the message. */
    private static function screen(Post $post): string
    {
        return match ($post::KIND) {
            PostKind::Timeline => ReplyWindow::address($post),
            PostKind::Talk => route('group.talk.show', ['group' => $post->group_id, 'm' => $post->getKey()]),
            default => route($post::KIND->page()[0], $post->root()),
        };
    }
}
