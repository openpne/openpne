<?php

namespace App\Features\Member\Actions;

use App\Auth\SessionCredential;
use App\Auth\SessionRevocation;
use App\Models\Member;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Passkey;

/**
 * Returns the removed passkey, or null when the member no longer holds that id — a concurrent double
 * delete must revoke, log and mail once.
 */
class DeleteMemberPasskey
{
    use SyncsCallerInstance;

    public function __construct(private readonly DeletePasskey $delete) {}

    public function __invoke(Member $viewer, int $passkeyId, Session $keep): ?Passkey
    {
        [$passkey, $fresh] = DB::transaction(function () use ($viewer, $passkeyId, $keep): array {
            $fresh = Member::whereKey($viewer->getKey())->lockForUpdate()->firstOrFail();
            if (! SessionCredential::stillHolds($keep, $fresh)) {
                throw new AuthenticationException;
            }

            $passkey = $fresh->passkeys()->whereKey($passkeyId)->lockForUpdate()->first();
            if ($passkey === null) {
                return [null, $fresh];
            }

            ($this->delete)($fresh, $passkey);

            // The codes stand in for a second factor, so they go with the last one
            // (docs/internals/security.md, "Member two-factor authentication").
            if (! $fresh->holdsSecondFactor()) {
                $fresh->forceFill(['two_factor_recovery_codes' => null])->save();
            }

            SessionRevocation::revokeMember($fresh, $keep);

            return [$passkey, $fresh];
        });

        $this->syncCaller($viewer, $fresh);

        return $passkey;
    }
}
