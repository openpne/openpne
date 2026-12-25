<?php

declare(strict_types=1);

namespace App\Features\Polls\Actions;

use App\Features\Polls\Events\PollVoted;
use App\Features\Polls\Exceptions\PollRefused;
use App\Models\Member;
use App\Models\Poll;
use Illuminate\Support\Facades\DB;

class CastVote
{
    public function __construct(private readonly ChangePoll $change) {}

    /**
     * $chosen is the state asked for rather than a toggle, so a press that is doubled or retried settles
     * where the member pointed. Authorization is the caller's.
     *
     * @return bool false when the poll had ended, and nothing was written
     *
     * @throws PollRefused
     */
    public function __invoke(Member $member, Poll $poll, int $optionId, bool $chosen): bool
    {
        $open = true;

        ($this->change)($member, $poll, function (Poll $locked) use ($member, $optionId, $chosen, &$open): bool {
            // Asked under the lock, so no vote lands after the author has ended it.
            if ($locked->hasEnded()) {
                return $open = false;
            }
            if (! $locked->options()->whereKey($optionId)->exists()) {
                throw new PollRefused;
            }

            $votes = DB::table('poll_votes')->where('poll_id', $locked->getKey())->where('member_id', $member->getKey());

            if (! $chosen) {
                return self::changed($votes->where('poll_option_id', $optionId)->delete() > 0, $member, $locked);
            }

            // Read first: an empty range deleted would lock the gap where another poll's votes go in.
            $others = $locked->is_multiple ? [] : (clone $votes)->where('poll_option_id', '!=', $optionId)->pluck('id')->all();
            $moved = $others === [] ? 0 : DB::table('poll_votes')->whereIntegerInRaw('id', $others)->delete();
            $added = DB::table('poll_votes')->insertOrIgnore([
                'poll_id' => $locked->getKey(),
                'poll_option_id' => $optionId,
                'member_id' => $member->getKey(),
                'created_at' => now(),
            ]);

            return self::changed($moved + $added > 0, $member, $locked);
        });

        return $open;
    }

    /** A press repeated changes nothing and is told to nobody. */
    private static function changed(bool $changed, Member $member, Poll $poll): bool
    {
        if ($changed) {
            PollVoted::dispatch((int) $poll->getKey(), (int) $member->getKey());
        }

        return $changed;
    }
}
