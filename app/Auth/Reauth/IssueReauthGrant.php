<?php

declare(strict_types=1);

namespace App\Auth\Reauth;

use App\Models\Member;
use App\Models\ReauthGrant;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRequestOptions;

/** See docs/internals/security.md, "Grants". */
class IssueReauthGrant
{
    use VerifiesReauthProof;

    public function __construct(private readonly VerifyPasskey $verifyPasskey) {}

    /**
     * The code budget is reserved by the caller beforehand, outside the transaction.
     *
     * @throws AuthenticationException when the login no longer holds
     */
    public function withPassword(Session $session, Member $viewer, ReauthPurpose $purpose, ?string $subject, ReauthProof $proof): ReauthGrant
    {
        // verifyReauthProof regenerates the session id once the transaction commits.
        $grant = $this->issue($session, $viewer, $purpose, $subject, fn (Member $locked) => $this->verifyReauthProof($locked, $proof));
        ReauthGrants::remember($session, $grant);

        return $grant;
    }

    /** @throws AuthenticationException when the login no longer holds */
    public function withPasskey(Session $session, Member $viewer, ReauthPurpose $purpose, ?string $subject, PublicKeyCredential $credential, PublicKeyCredentialRequestOptions $options): ReauthGrant
    {
        $grant = $this->issue($session, $viewer, $purpose, $subject, fn (Member $locked) => ($this->verifyPasskey)($credential, $options, $locked));
        $session->migrate(true);
        ReauthGrants::remember($session, $grant);

        return $grant;
    }

    /** @param  Closure(Member): mixed  $verify */
    private function issue(Session $session, Member $viewer, ReauthPurpose $purpose, ?string $subject, Closure $verify): ReauthGrant
    {
        return DB::transaction(function () use ($session, $viewer, $purpose, $subject, $verify): ReauthGrant {
            $locked = Member::whereKey($viewer->getKey())->lockForUpdate()->first();

            // Before the proof is looked at, so an ended login never runs a WebAuthn check or spends a code.
            if ($locked === null || ! ReauthLogin::holds($session, $locked)) {
                throw new AuthenticationException;
            }

            abort_unless($purpose->admits($locked, $subject), 404);

            $verify($locked);

            return ReauthGrants::issue($session, $locked, $purpose, $subject);
        });
    }
}
