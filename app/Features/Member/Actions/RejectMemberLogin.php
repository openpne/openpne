<?php

namespace App\Features\Member\Actions;

use App\Auth\SessionRevocation;
use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\AiAccount\AiAccountTokens;
use App\Features\AiAccount\MemberTokens;
use App\Features\PasswordHelp\PasswordHelpers;
use App\Models\Member;
use App\Models\PasswordHelpRequest;
use App\Support\SecurityLog;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** The caller authorizes; nothing here checks the actor. */
class RejectMemberLogin
{
    use SyncsCallerInstance;

    /**
     * @param  Member  $actor  the administrator acting from the admin panel
     * @param  array<string, mixed>  $by  what led to it, for the record's details
     *
     * @throws AdministratorRoleHeld
     */
    public function __invoke(Member $member, Member $actor, array $by = []): void
    {
        // Defensive: the admin UI hides the action for id 1, so reaching here is a programming error.
        if ((int) $member->getKey() === 1) {
            throw new RuntimeException('The primary member cannot have login rejected.');
        }

        // One transaction, so the tokens die with the flag; the sessions are revoked as well, so lifting the
        // ban brings none back.
        $banned = DB::transaction(function () use ($member): bool {
            // Re-read under the row's lock, which GrantAdministrator takes too, so a grant committed since the caller read the member is seen.
            $locked = Member::whereKey($member->getKey())->lockForUpdate()->first();
            if ($locked === null) {
                return false;
            }

            if ($locked->isAdministrator()) {
                throw new AdministratorRoleHeld;
            }

            // Direct assignment: is_login_rejected is outside the model's mass-assignable set.
            $locked->is_login_rejected = true;
            $locked->save();
            SessionRevocation::revokeMember($locked);
            $this->syncCaller($member, $locked);
            // Every token, not just the MCP ones: a ban ends every foothold, whatever minted it.
            MemberTokens::deleteAll($member);

            // Only the AI account's tokens: it has no session to end, and banning the account itself
            // would need a symmetric un-ban.
            AiAccountTokens::revokeOwnedBy($member);
            PasswordHelpRequest::where('member_id', $locked->getKey())->whereNull('used_at')->whereNull('stopped_at')->update(['stopped_at' => now()]);
            PasswordHelpers::takeBackGiven((int) $locked->getKey());

            return true;
        });

        if (! $banned) {
            return;
        }

        app(RecordAdminOperation::class)(AdminOperationType::MemberBanned, $actor, (int) $member->getKey(), details: $by);
        SecurityLog::event('member.banned', [
            'member_id' => $member->getKey(),
            'admin_member_id' => $actor->getKey(),
        ]);
    }
}
