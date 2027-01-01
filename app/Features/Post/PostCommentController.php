<?php

declare(strict_types=1);

namespace App\Features\Post;

use App\Compat\RouteParityRegistry;
use App\Features\Post\Actions\CreateComment;
use App\Features\Post\Actions\DeletePost;
use App\Features\Post\Exceptions\PostActionException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Post\StoreCommentRequest;
use App\Models\Post;
use App\Models\Sticker;
use App\Support\SentOnce;
use App\Support\SurfaceResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The comments of a diary, a topic and an event; an event's own form is {@see GroupEventCommentController}. A refusal is a 404, so that a post's existence is not disclosed. */
class PostCommentController extends Controller
{
    public function store(StoreCommentRequest $request, CreateComment $action, SentOnce $once): RedirectResponse
    {
        $post = $request->commented();
        $sticker = $request->sticker($post->group);

        try {
            $once->write($request, $post::KIND->comments()->model(), fn (): Post => $action($this->viewer(), $post, $sticker instanceof Sticker ? $sticker->name : $request->validated('body'), $request->file('images', []), $request->pollDraft(), $sticker));
        } catch (PostActionException) {
            abort(404);
        }

        return $this->backTo($post)->with('status', __('Comment posted.'));
    }

    public function showDelete(Request $request): View|RedirectResponse
    {
        $comment = $this->comment($request);
        abort_unless(PostAccess::canDelete($this->viewer(), $comment), 404);

        // Modern confirms delete inline (Radix AlertDialog): send a Modern viewer back to the post.
        $diary = $comment::KIND === PostKind::DiaryComment;
        if (SurfaceResolver::resolve($request, $diary ? 'diary' : 'group') === SurfaceResolver::MODERN) {
            return $this->backTo($comment->root());
        }

        // The confirm keeps the context of the pages it sits between, as OpenPNE 3 did.
        $diary ? $this->markLocalNavSubject($comment->root()->member) : $this->markLocalNavGroup($comment->root()->group);

        return view($diary ? 'diary.comment.delete' : 'group-topic.comment-delete', [
            'comment' => $comment,
            'back' => route($comment::KIND->page()[0], $comment->root()),
            'action' => route(str_replace('.show', '', $request->route()->getName()), $comment),
            'pageId' => RouteParityRegistry::bodyId($request->route()->getName()),
        ]);
    }

    public function delete(Request $request, DeletePost $action): RedirectResponse
    {
        $comment = $this->comment($request);
        $post = $comment->root();

        try {
            $action($this->viewer(), $comment);
        } catch (PostActionException) {
            abort(404);
        }

        return $this->backTo($post)->with('status', __('The comment was deleted.'));
    }

    private function backTo(Post $post): RedirectResponse
    {
        return redirect()->route($post::KIND->page()[0], $post);
    }

    private function comment(Request $request): Post
    {
        return PostKind::from($request->route('kind'))->model()::findOrFail($request->route('comment'));
    }
}
