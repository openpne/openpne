<?php

declare(strict_types=1);

namespace App\Features\PasswordHelp\Actions;

use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthPurpose;
use App\Features\PasswordHelp\PasswordHelp;
use App\Models\Member;
use App\Models\PasswordHelpRequest;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

final class GivePasswordHelp
{
    /** @return PasswordHelpRequest|null null when the digits are not those on the person's screen */
    public function __invoke(Session $session, Member $helper, Member $member, string $digits, #[SensitiveParameter] ?string $grant): ?PasswordHelpRequest
    {
        return DB::transaction(static function () use ($session, $helper, $member, $digits, $grant): ?PasswordHelpRequest {
            $locked = Member::whereKey($helper->getKey())->lockForUpdate()->firstOrFail();
            ReauthGrants::claim($session, $locked, ReauthPurpose::PasswordHelpGive, null, $grant);

            return PasswordHelp::approve($locked, $member, $digits);
        });
    }
}
