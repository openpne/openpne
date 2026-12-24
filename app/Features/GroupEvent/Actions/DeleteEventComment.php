<?php

namespace App\Features\GroupEvent\Actions;

use App\Features\Group\BoardBumpedAt;
use App\Features\GroupEvent\Exceptions\GroupEventActionException;
use App\Features\GroupEvent\Exceptions\GroupEventActionFailure;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\Polls\PollSweep;
use App\Models\GroupEventComment;
use App\Models\Member;
use App\Models\Reaction;
use Illuminate\Support\Facades\DB;

class DeleteEventComment
{
    public function __invoke(Member $actor, GroupEventComment $comment): void
    {
        if (! GroupEventAccess::canDeleteComment($comment, $actor)) {
            throw new GroupEventActionException(GroupEventActionFailure::CannotDeleteComment);
        }

        $this->purge($comment);
    }

    /** No authorization: the `purge()` half of the Action split (docs/internals/feature-modules.md, "Surface responsibilities"). */
    public function purge(GroupEventComment $comment): void
    {
        // Collect the comment's owned image Files before the cascade drops the *_image link rows;
        // their bytes (irreversible on a backend outside the database) are purged after the row is gone.
        $files = $comment->images()->with('file')->get()->pluck('file')->filter()->all();

        // Unlike OpenPNE 3, the event settles back to its last surviving comment; the numbers stay.
        DB::transaction(function () use ($comment): void {
            // Parent before comment row: the reverse order deadlocks against an event delete.
            $thread = $comment->event()->lockForUpdate()->firstOrFail();
            // The reactions go by nothing: `reactable_id` carries no foreign key.
            Reaction::query()
                ->where('reactable_type', $comment->getMorphClass())
                ->where('reactable_id', $comment->getKey())
                ->delete();
            PollSweep::of($comment->getMorphClass(), [(int) $comment->getKey()]);
            $comment->delete();
            BoardBumpedAt::settle($thread);
        });

        foreach ($files as $file) {
            $file->delete();
        }
    }
}
