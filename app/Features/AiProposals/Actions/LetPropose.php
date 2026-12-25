<?php

declare(strict_types=1);

namespace App\Features\AiProposals\Actions;

use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationType;
use App\Models\Member;
use App\Support\SecurityLog;
use Illuminate\Support\Facades\DB;

/** Lets an AI account propose to the administrators, or no longer. What it has proposed already stays to be answered. */
class LetPropose
{
    /**
     * @param  Member  $actor  the administrator acting from the admin panel
     * @return bool whether anything changed
     */
    public function __invoke(Member $account, Member $actor, bool $may): bool
    {
        $changed = DB::transaction(static function () use ($account, $may): bool {
            $locked = Member::whereKey($account->getKey())->lockForUpdate()->first();
            if ($locked === null || ! $locked->isAiAccount() || $locked->mayPropose() === $may) {
                return false;
            }
            // Direct assignment: outside the model's mass-assignable set.
            $locked->proposes_since = $may ? now() : null;
            $locked->save();

            return true;
        });

        if ($changed) {
            app(RecordAdminOperation::class)($may ? AdminOperationType::ProposingAllowed : AdminOperationType::ProposingStopped, $actor, (int) $account->getKey());
            rescue(fn () => SecurityLog::event($may ? 'ai_proposal.account_allowed' : 'ai_proposal.account_stopped', [
                'member_id' => $account->getKey(),
                'admin_member_id' => $actor->getKey(),
            ]));
        }

        return $changed;
    }
}
