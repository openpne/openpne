<?php

declare(strict_types=1);

namespace App\Features\Member\Actions;

use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\Member\MemberCutOff;
use App\Models\AiCallDestination;
use App\Models\InviteLink;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Support\SecurityLog;
use Illuminate\Support\Facades\DB;

/**
 * Everything one member can enter the site with ends, or can let somebody in by, while the account and its posts
 * stay (docs/internals/administrators.md, "When someone leaves"). The caller authorizes.
 */
class CutOffMember
{
    public function __construct(
        private readonly RevokeAdministrator $revoke,
        private readonly RejectMemberLogin $reject,
        private readonly RecordAdminOperation $record,
    ) {}

    /** The role is null where they held none; a refusal has changed nothing. */
    public function __invoke(Member $member): MemberCutOff
    {
        $role = ($this->revoke)($member);
        if (! $role->succeeded()) {
            return new MemberCutOff($role);
        }

        // Counted before, since the rejection below deletes them.
        $aiAccounts = $member->aiAccounts()->pluck('id');
        $tokens = DB::table('personal_access_tokens')->where('tokenable_type', $member->getMorphClass())->whereIn('tokenable_id', [$member->getKey(), ...$aiAccounts])->count()
            + DB::table('oauth_access_tokens')->whereIn('user_id', [$member->getKey(), ...$aiAccounts])->where('revoked', false)->where('expires_at', '>', now())->count();

        try {
            ($this->reject)($member, null);
        } catch (AdministratorRoleHeld) {
            // Somebody gave the role back in between.
            return new MemberCutOff(AdministratorRoleResult::AlreadyAdministrator);
        }

        [$links, $invitations, $destinations] = DB::transaction(function () use ($member, $aiAccounts): array {
            // The links first, the order a registration through one locks them in.
            $links = InviteLink::where('member_id', $member->getKey())->orderBy('id')->lockForUpdate()->pluck('id');
            $invitations = RegistrationToken::query()->live()->where('inviter_id', $member->getKey())->whereNull('invite_link_id')->count();
            RegistrationToken::where('inviter_id', $member->getKey())->orWhereIn('invite_link_id', $links)->delete();
            InviteLink::whereKey($links)->delete();

            return [$links->count(), $invitations, AiCallDestination::whereIn('member_id', $aiAccounts)->delete()];
        }, attempts: 3);

        for ($i = 0; $i < $links; $i++) {
            ($this->record)(AdminOperationType::InviteLinkStopped, null, (int) $member->getKey());
        }
        if ($invitations > 0) {
            ($this->record)(AdminOperationType::InvitationsRevoked, null, details: ['count' => $invitations]);
        }
        SecurityLog::event('member.cut_off', ['member_id' => (int) $member->getKey(), 'actor' => 'cli']);

        return new MemberCutOff($role, $tokens, $links, $invitations, $destinations);
    }
}
