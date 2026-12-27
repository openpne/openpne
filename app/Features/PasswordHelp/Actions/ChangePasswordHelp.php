<?php

declare(strict_types=1);

namespace App\Features\PasswordHelp\Actions;

use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthPurpose;
use App\Features\PasswordHelp\PasswordHelp;
use App\Models\Member;
use App\Models\PasswordHelper;
use App\Support\Feature;
use App\Support\SecurityLog;
use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/** What a member who proved who they are changes about their own ways back in. */
final class ChangePasswordHelp
{
    /** @return string the code, readable this one time */
    public function makeCode(Session $session, Member $member, #[SensitiveParameter] ?string $grant): string
    {
        $code = $this->proven($session, $member, $grant, static fn (Member $locked): string => PasswordHelp::makeCode($locked));
        SecurityLog::event('password.code_made', ['member_id' => (int) $member->getKey()]);

        return $code;
    }

    public function askHelper(Session $session, Member $member, #[SensitiveParameter] ?string $grant, int $helperId): void
    {
        $this->proven($session, $member, $grant, static function (Member $locked) use ($helperId): void {
            abort_unless(Feature::Friend->enabled() && $locked->friendships()->whereNull('owner_member_id')->whereKey($helperId)->exists(), 404);
            PasswordHelper::firstOrCreate(['member_id' => $locked->getKey(), 'helper_id' => $helperId], ['created_at' => now()]);
        });
    }

    /**
     * @template T
     *
     * @param  Closure(Member): T  $write
     * @return T
     */
    private function proven(Session $session, Member $member, #[SensitiveParameter] ?string $grant, Closure $write): mixed
    {
        return DB::transaction(static function () use ($session, $member, $grant, $write): mixed {
            $locked = Member::whereKey($member->getKey())->lockForUpdate()->firstOrFail();
            ReauthGrants::claim($session, $locked, ReauthPurpose::PasswordHelpSetup, null, $grant);

            return $write($locked);
        });
    }
}
