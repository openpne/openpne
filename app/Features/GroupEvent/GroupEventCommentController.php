<?php

namespace App\Features\GroupEvent;

use App\Compat\RouteParityRegistry;
use App\Features\GroupEvent\Actions\SubmitEventComment;
use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Features\Post\Actions\DeletePost;
use App\Features\Post\Exceptions\PostActionException;
use App\Features\Post\PostAccess;
use App\Http\Controllers\Controller;
use App\Http\Requests\GroupEvent\StoreEventCommentRequest;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\Sticker;
use App\Support\SentOnce;
use App\Support\SurfaceResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * OpenPNE 3 posts participation through the same comment-create endpoint, as Classic does: the participate/cancel
 * buttons toggle the roster and then save the required comment, while "comment only" just saves it.
 * A roster guard failure is an in-app error, not a 404; the 404s are the membership gate's.
 */
class GroupEventCommentController extends Controller
{
    public function store(StoreEventCommentRequest $request, int $event, SubmitEventComment $submit, SentOnce $once): RedirectResponse
    {
        $found = GroupEvent::findOrFail($event);
        $sticker = $request->sticker($found->group);
        $body = $sticker instanceof Sticker ? $sticker->name : $request->validated('body');
        $images = $request->file('images', []);

        // OpenPNE 3 toggles the roster unless the "comment only" button (name=comment) was pressed.
        $toggleRoster = ! $request->filled('comment');

        try {
            $asked = match (true) {
                $request->has('participate') => true,
                $request->has('cancel') => false,
                default => null,
            };
            $joined = $asked;
            // Sent again, the roster is left alone too: a button that flips would take back what the first press did.
            $once->unlessWritten($request, GroupEventComment::class, function () use (&$joined, $submit, $found, $body, $images, $toggleRoster, $request, $sticker, $asked): void {
                $joined = $submit($this->viewer(), $found, $body, $images, $toggleRoster, $request->pollDraft(), $sticker, $asked);
            }, fn (): bool => $asked === null || $found->isParticipant($this->viewer()) === $asked);
        } catch (GroupEventActionException $e) {
            // Without a roster message it is the membership gate (defensive; the request already enforces it).
            return $this->redirectToEvent($request, $found)->with('error', $e->reason->rosterMessage() ?? abort(404));
        }

        return $this->redirectToEvent($request, $found)->with('status', $this->postedMessage($joined));
    }

    public function showDelete(Request $request, GroupEventComment $comment): View|RedirectResponse
    {
        abort_unless(PostAccess::canDelete($this->viewer(), $comment), 404);

        if (SurfaceResolver::resolve($request, 'group') === SurfaceResolver::MODERN) {
            return redirect()->route('group.events.show', $comment->event);
        }

        $this->markLocalNavGroup($comment->event->group);

        return view('group-event.comment-delete', [
            'comment' => $comment,
            'pageId' => RouteParityRegistry::bodyId('group.events.comment.delete.show'),
        ]);
    }

    public function delete(Request $request, GroupEventComment $comment, DeletePost $action): RedirectResponse
    {
        $event = $comment->event;

        try {
            $action($this->viewer(), $comment);
        } catch (PostActionException) {
            abort(404);
        }

        return $this->redirectToEvent($request, $event)->with('status', __('The comment was deleted.'));
    }

    /** Both surfaces key off {event}, so $request selects nothing here. */
    private function redirectToEvent(Request $request, GroupEvent $event): RedirectResponse
    {
        return redirect()->route('group.events.show', $event);
    }

    /** A toggle reports joined/left; a comment-only post ($joined === null) just confirms the comment. */
    private function postedMessage(?bool $joined): string
    {
        return match ($joined) {
            true => __('You joined the event.'),
            false => __('You left the event.'),
            null => __('Comment posted.'),
        };
    }
}
