<?php

declare(strict_types=1);

namespace App\Features\Member;

use App\Features\Member\Actions\AdministratorRoleResult;

/** What CutOffMember ended, or the refusal that kept it from beginning. */
final readonly class MemberCutOff
{
    public function __construct(
        public AdministratorRoleResult $role,
        public int $tokens = 0,
        public int $inviteLinks = 0,
        public int $invitations = 0,
        public int $aiDestinations = 0,
    ) {}

    public function refused(): bool
    {
        return ! in_array($this->role, [AdministratorRoleResult::Revoked, AdministratorRoleResult::NotAdministrator], true);
    }
}
