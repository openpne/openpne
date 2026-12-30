<?php

declare(strict_types=1);

namespace App\Features\Member\Actions;

use App\Auth\SessionRevocation;
use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\AiAccount\AiAccountTokens;
use App\Features\AiAccount\MemberTokens;
use App\Features\Member\AdministratorLock;
use App\Features\Member\ExternalAccounts;
use App\Models\Member;
use App\Support\SecurityLog;
use Illuminate\Support\Facades\DB;

/**
 * For a member whose account at the provider was replaced by another, which their address connects at its next sign-in, and so only at a provider that owns its addresses
 * (docs/internals/security.md, "External sign-in only"). Refuses an actor as DisableMemberMfaByAdministrator does.
 */
final class DisconnectAccountsByAdministrator
{
    /** @return int|null how many there were; null for an actor who is no longer the administrator the request read */
    public function __invoke(Member $member, Member $actor): ?int
    {
        $count = DB::transaction(static function () use ($member, $actor): ?int {
            if (! AdministratorLock::hold()->contains((int) $actor->getKey())
                || (int) Member::whereKey($actor->getKey())->lockForUpdate()->value('admin_generation') !== (int) $actor->admin_generation) {
                return null;
            }
            $locked = Member::whereKey($member->getKey())->lockForUpdate()->firstOrFail();
            $stopped = ExternalAccounts::replaceable($locked)->whereNotNull('stopped_at')->exists();
            $count = ExternalAccounts::replaceable($locked)->delete();
            if ($count > 0) {
                SessionRevocation::revokeMember($locked);
            }
            if ($stopped) {
                // What held their AI connections back goes with the account, and nobody may be left to sign in.
                MemberTokens::deleteAll($locked);
                AiAccountTokens::revokeOwnedBy($locked);
            }

            return $count;
        }, attempts: 3);

        if ($count > 0) {
            app(RecordAdminOperation::class)(AdminOperationType::AccountsDisconnected, $actor, (int) $member->getKey());
            SecurityLog::event('external_account.disconnected', ['member_id' => $member->getKey(), 'via' => 'admin', 'admin_member_id' => $actor->getKey()]);
        }

        return $count;
    }
}
