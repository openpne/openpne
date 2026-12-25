<?php

declare(strict_types=1);

namespace App\Features\AiProposals\Actions;

use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\AiProposals\ProposalLeave;
use App\Models\Member;
use App\Support\SecurityLog;
use Illuminate\Support\Facades\DB;

/** Lets an AI account propose to the administrators, or no longer. What it has proposed already stays to be answered. */
class LetPropose
{
    /**
     * @param  ProposalLeave  $about  what this is about; the other leave stays as it is
     * @param  Member  $actor  the administrator acting from the admin panel
     * @return bool whether anything changed
     */
    public function __invoke(Member $account, Member $actor, ProposalLeave $about, bool $may): bool
    {
        $changed = DB::transaction(static function () use ($account, $about, $may): bool {
            $locked = Member::whereKey($account->getKey())->lockForUpdate()->first();
            if ($locked === null || ! $locked->isAiAccount() || $locked->mayPropose($about) === $may) {
                return false;
            }
            // Direct assignment: outside the model's mass-assignable set.
            $locked->setAttribute($about->value, $may ? now() : null);
            $locked->save();

            return true;
        });

        if ($changed) {
            app(RecordAdminOperation::class)(match ([$about, $may]) {
                [ProposalLeave::Posts, true] => AdminOperationType::ProposingAllowed,
                [ProposalLeave::Posts, false] => AdminOperationType::ProposingStopped,
                [ProposalLeave::Settings, true] => AdminOperationType::ProposingSettingsAllowed,
                [ProposalLeave::Settings, false] => AdminOperationType::ProposingSettingsStopped,
            }, $actor, (int) $account->getKey());
            rescue(fn () => SecurityLog::event($may ? 'ai_proposal.account_allowed' : 'ai_proposal.account_stopped', [
                'member_id' => $account->getKey(),
                'about' => strtolower($about->name),
                'admin_member_id' => $actor->getKey(),
            ]));
        }

        return $changed;
    }
}
