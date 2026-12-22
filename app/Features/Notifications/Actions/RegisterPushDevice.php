<?php

declare(strict_types=1);

namespace App\Features\Notifications\Actions;

use App\Auth\MemberSessions;
use App\Auth\Reauth\ReauthLogin;
use App\Auth\SessionCredential;
use App\Models\Member;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;

/**
 * Binds a browser's push subscription to the sign-in it was sent from, so ending that sign-in ends its
 * pushes. Asked again under the member lock, since a request that began before a sign-out would
 * otherwise put the device back after it (docs/internals/sessions.md, "Revocation").
 */
class RegisterPushDevice
{
    /**
     * A browser hands out a fresh endpoint whenever its subscription is recreated and the store is
     * writable by anyone signed in, so an unbounded one would grow with every reinstall. Public
     * because a push job's budget is the per-request timeout times this cap
     * (docs/internals/outbound-http.md, "The push endpoint seam").
     */
    public const MAX_DEVICES = 10;

    /** @throws AuthenticationException */
    public function __invoke(Member $member, Session $session, string $endpoint, string $publicKey, string $authToken, string $encoding): void
    {
        DB::transaction(function () use ($member, $session, $endpoint, $publicKey, $authToken, $encoding): void {
            $locked = Member::whereKey($member->getKey())->lockForUpdate()->firstOrFail();
            $login = MemberSessions::currentKey($session);
            if (! SessionCredential::stillHolds($session, $locked) || ReauthLogin::ended($login)) {
                throw new AuthenticationException;
            }

            $locked->updatePushSubscription($endpoint, $publicKey, $authToken, $encoding)
                ->forceFill(['login_key' => $login])->save();

            $this->pruneToCap($locked);
        });
    }

    /**
     * Keep the newest MAX_DEVICES rows; id breaks the tie when a batch shares a timestamp. By id and only
     * when over, since a delete by member can lock other members' rows on InnoDB.
     */
    private function pruneToCap(Member $member): void
    {
        $over = $member->pushSubscriptions()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->pluck('id')
            ->slice(self::MAX_DEVICES);

        if ($over->isNotEmpty()) {
            $member->pushSubscriptions()->whereKey($over->values()->all())->delete();
        }
    }
}
