<?php

namespace App\Features\Member\Actions;

use App\Auth\SessionRevocation;
use App\Models\Member;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;

class ConfirmMemberMfa
{
    use MintsRecoveryCodes, SyncsCallerInstance;

    public function __construct(private readonly ConfirmTwoFactorAuthentication $confirm) {}

    /** Returns the fingerprint of the recovery codes minted when this is the member's first second factor. */
    public function __invoke(Member $viewer, string $code, string $exceptSessionId): ?string
    {
        [$fresh, $fingerprint] = DB::transaction(function () use ($viewer, $code, $exceptSessionId): array {
            $fresh = Member::whereKey($viewer->getKey())->lockForUpdate()->firstOrFail();
            abort_if($fresh->hasEnabledTwoFactorAuthentication(), 403);
            abort_if(blank($fresh->two_factor_secret), 403);

            // Fail closed if a concurrent enable rotated the pending secret: the compared ciphertext
            // is the stored one, stable per row.
            if ($viewer->two_factor_secret !== $fresh->two_factor_secret) {
                throw ValidationException::withMessages([
                    'code' => __('Your two-factor settings changed while this page was open. Please try again.'),
                ]);
            }

            $firstFactor = ! $fresh->passkeys()->exists();
            ($this->confirm)($fresh, $code);
            $fingerprint = $firstFactor ? $this->mintRecoveryCodes($fresh) : null;
            SessionRevocation::revokeMember($fresh, $exceptSessionId);

            return [$fresh, $fingerprint];
        });

        $this->syncCaller($viewer, $fresh);

        return $fingerprint;
    }
}
