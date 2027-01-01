<?php

namespace App\Features\Reactions\Actions;

use App\Features\Post\PostLock;
use App\Features\Reactions\Exceptions\ReactionRefused;
use App\Features\Reactions\ReactorLock;
use App\Models\Member;
use App\Models\Post;
use App\Models\Reaction;
use Illuminate\Support\Facades\DB;

class RemoveReaction
{
    /**
     * Authorization is the caller's. The emoji is not checked against the vocabulary: what a member
     * holds from a retired one must stay removable.
     *
     * @return bool whether a row was deleted
     *
     * @throws ReactionRefused
     */
    public function __invoke(Member $member, Post $reactable, string $emoji): bool
    {
        return DB::transaction(function () use ($member, $reactable, $emoji): bool {
            if (! ReactorLock::hold($member) || ! PostLock::hold($reactable)) {
                throw new ReactionRefused;
            }

            $deleted = Reaction::query()
                ->where('reactable_type', $reactable->getMorphClass())
                ->where('reactable_id', $reactable->getKey())
                ->where('member_id', $member->getKey())
                ->where('emoji', $emoji)
                ->delete();

            if ($deleted > 0) {
                PostLock::touched($reactable);
            }

            return $deleted > 0;
        });
    }
}
