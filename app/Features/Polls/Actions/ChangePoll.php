<?php

declare(strict_types=1);

namespace App\Features\Polls\Actions;

use App\Features\Polls\Exceptions\PollRefused;
use App\Features\Polls\PollHost;
use App\Features\Reactions\ReactorLock;
use App\Models\Member;
use App\Models\Poll;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The one path of every write to a poll that stands: the member, then the locks of the post it is in, then
 * the poll's own row, as a reaction's (docs/internals/reactions.md, "One write path, one lock per surface").
 */
class ChangePoll
{
    /**
     * Authorization is the caller's.
     *
     * @param  Closure(Poll): bool  $change  handed the locked row; whether it changed anything a reader sees
     *
     * @throws PollRefused
     */
    public function __invoke(Member $member, Poll $poll, Closure $change): void
    {
        DB::transaction(function () use ($member, $poll, $change): void {
            $host = $poll->pollable;
            $surface = $host === null ? null : PollHost::surface($host);

            if ($surface === null || ! ReactorLock::hold($member) || ! $surface->hold($host)) {
                throw new PollRefused;
            }

            $locked = Poll::query()->whereKey($poll->getKey())->lockForUpdate()->first() ?? throw new PollRefused;

            if ($change($locked)) {
                $surface->touched($host);
            }
        }, attempts: 3);
    }
}
