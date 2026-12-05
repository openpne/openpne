<?php

namespace App\Features\Member\Actions;

use App\Auth\SessionRevocation;
use App\Models\Member;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Passkeys\Actions\DeletePasskey;

/**
 * For the two contexts with no second-factor proof to demand, the operator CLI and the admin panel;
 * returns whether a second factor was held. Every session is revoked with no except-session.
 */
class ForceDisableMemberMfa
{
    use SyncsCallerInstance;

    public function __construct(
        private readonly DisableTwoFactorAuthentication $disable,
        private readonly DeletePasskey $deletePasskey,
    ) {}

    public function __invoke(Member $member): bool
    {
        [$fresh, $held] = DB::transaction(function () use ($member): array {
            $fresh = Member::whereKey($member->getKey())->lockForUpdate()->firstOrFail();
            $held = $fresh->holdsSecondFactor();

            ($this->disable)($fresh);
            $fresh->forceFill(['mfa_setup_version' => (int) $fresh->mfa_setup_version + 1])->save();
            foreach ($fresh->passkeys()->lockForUpdate()->get() as $passkey) {
                ($this->deletePasskey)($fresh, $passkey);
            }

            // Removing a factor is a credential change: end every session so a stolen one cannot outlive it.
            SessionRevocation::revokeMember($fresh);

            return [$fresh, $held];
        });

        $this->syncCaller($member, $fresh);

        return $held;
    }
}
