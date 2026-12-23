<?php

declare(strict_types=1);

namespace App\Auth\Reauth;

use App\Features\Member\Actions\SyncsCallerInstance;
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
    use SyncsCallerInstance, VerifiesReauthProof;

    public function __construct(private readonly VerifyPasskey $verifyPasskey) {}

    /**
     * The binding's check before a ceremony starts, under the member's lock as the issue makes it.
     *
     * @throws AuthenticationException|ReauthStale
     */
    public function precheck(Member $viewer, GrantBinding $binding): void
    {
        DB::transaction(fn () => $binding->check(Member::whereKey($viewer->getKey())->lockForUpdate()->firstOrFail()));
    }

    /**
     * The code budget is reserved by the caller beforehand, outside the transaction.
     *
     * @throws AuthenticationException when the login no longer holds
     * @throws ReauthStale
     */
    public function withPassword(Session $session, Member $viewer, ReauthPurpose $purpose, ?string $subject, ReauthProof $proof, ?GrantBinding $binding = null): ReauthGrant
    {
        // verifyReauthProof regenerates the session id once the transaction commits.
        $grant = $this->issue($session, $viewer, $purpose, $subject, fn (Member $locked) => $this->verifyReauthProof($locked, $proof, $session), $binding);
        ReauthGrants::remember($session, $grant);
        $binding?->committed($session);

        return $grant;
    }

    /**
     * @throws AuthenticationException when the login no longer holds
     * @throws ReauthStale
     */
    public function withPasskey(Session $session, Member $viewer, ReauthPurpose $purpose, ?string $subject, PublicKeyCredential $credential, PublicKeyCredentialRequestOptions $options, ?GrantBinding $binding = null): ReauthGrant
    {
        $grant = $this->issue($session, $viewer, $purpose, $subject, fn (Member $locked) => ($this->verifyPasskey)($credential, $options, $locked), $binding);
        $session->migrate(true);
        ReauthGrants::remember($session, $grant);
        $binding?->committed($session);

        return $grant;
    }

    /**
     * For adding a first passkey only: the sign-in the session has just made stands for the check.
     *
     * @throws AuthenticationException when the login no longer holds
     * @throws ReauthStale when it does not count, or no longer does
     */
    public function withRecentLogin(Session $session, Member $viewer, PasskeyRegistrationBinding $binding): ReauthGrant
    {
        $grant = $this->issue($session, $viewer, ReauthPurpose::PasskeyAdd, null, function (Member $locked) use ($session): void {
            if (! FirstPasskeyAfterLogin::counts($session, $locked)) {
                throw new ReauthStale;
            }
        }, $binding);
        ReauthGrants::remember($session, $grant);
        $binding->committed($session);

        return $grant;
    }

    /** @param  Closure(Member): mixed  $verify */
    private function issue(Session $session, Member $viewer, ReauthPurpose $purpose, ?string $subject, Closure $verify, ?GrantBinding $binding): ReauthGrant
    {
        [$grant, $locked] = DB::transaction(function () use ($session, $viewer, $purpose, $subject, $verify, $binding): array {
            $locked = Member::whereKey($viewer->getKey())->lockForUpdate()->first();

            // Before the proof is looked at, so an ended login never runs a WebAuthn check or spends a code.
            if ($locked === null || ! ReauthLogin::holds($session, $locked)) {
                throw new AuthenticationException;
            }

            abort_unless($purpose->admits($locked, $subject), 404);
            $binding?->check($locked);

            $verify($locked);

            return [ReauthGrants::issue($session, $locked, $purpose, $binding === null ? $subject : $binding->bind($locked)), $locked];
        });

        // A binding wrote the member's row, which the rest of this request reads from the caller's instance.
        if ($binding !== null) {
            $this->syncCaller($viewer, $locked);
        }

        return $grant;
    }
}
