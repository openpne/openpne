<?php

declare(strict_types=1);

namespace App\Features\PasswordHelp;

use App\Auth\Reauth\ReauthProof;
use App\Auth\Reauth\ReauthPurpose;
use App\Auth\Reauth\ReauthTargetGone;
use App\Auth\Reauth\VerifiesReauthProof;
use App\Auth\SessionCredential;
use App\Features\Friend\FriendRequestLock;
use App\Models\Member;
use App\Models\PasswordHelper;
use App\Models\PasswordHelpRequest;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/** What a member does about helpers once they have shown that it is them. */
final class ChangePasswordHelpers
{
    use VerifiesReauthProof;

    /** @return Member|null the helper asked; null when they had been asked before */
    public function add(Member $viewer, int $helperId, ReauthProof $proof, Session $session): ?Member
    {
        return $this->proven($viewer, $helperId, ReauthPurpose::PasswordHelperAdd, (string) $helperId, $proof, $session,
            static fn (Member $locked, Member $helper): ?Member => PasswordHelpers::propose($locked, $helper) ? $helper : null);
    }

    public function remove(Member $viewer, int $helperId, ReauthProof $proof, Session $session): ?Member
    {
        return $this->proven($viewer, $helperId, ReauthPurpose::PasswordHelperRemove, (string) $helperId, $proof, $session,
            static fn (Member $locked, Member $helper): ?Member => PasswordHelper::end((int) $locked->getKey(), $helperId) ? $helper : null);
    }

    /** @return PasswordHelpRequest|null null when the digits are not on a page that waits */
    public function give(Member $viewer, int $memberId, string $digits, ReauthProof $proof, Session $session): ?PasswordHelpRequest
    {
        return $this->proven($viewer, $memberId, ReauthPurpose::PasswordHelpGive, "{$memberId}-{$digits}", $proof, $session,
            static fn (Member $locked, Member $member): ?PasswordHelpRequest => PasswordHelpers::approve($locked, $member, $digits));
    }

    /** The helper ends it, which takes no check. @return bool|null whether they had agreed; null when there was nothing to end */
    public function leave(Member $helper, int $memberId): ?bool
    {
        try {
            return DB::transaction(static function () use ($helper, $memberId): ?bool {
                FriendRequestLock::acquire($helper, (new Member)->forceFill(['id' => $memberId]));
                $row = PasswordHelper::of($memberId, (int) $helper->getKey())->first();

                return $row !== null && PasswordHelper::end($memberId, (int) $helper->getKey()) ? $row->accepted_at !== null : null;
            }, attempts: FriendRequestLock::ATTEMPTS);
        } catch (ModelNotFoundException) {
            return null; // The member has withdrawn, and the help with them.
        }
    }

    /**
     * @template T
     *
     * @param  Closure(Member, Member): T  $write
     * @return T
     */
    private function proven(Member $viewer, int $otherId, ReauthPurpose $purpose, string $subject, ReauthProof $proof, Session $session, Closure $write): mixed
    {
        return DB::transaction(function () use ($viewer, $otherId, $purpose, $subject, $proof, $session, $write): mixed {
            // Before any plain read, which would show what was there before the wait for the lock.
            try {
                FriendRequestLock::acquire($viewer, (new Member)->forceFill(['id' => $otherId]));
            } catch (ModelNotFoundException) {
                throw new ReauthTargetGone;
            }
            $locked = Member::whereKey($viewer->getKey())->lockForUpdate()->firstOrFail();
            if (! SessionCredential::stillHolds($session, $locked)) {
                throw new AuthenticationException;
            }
            // Again under the lock and before the proof, so that a check for something gone spends nothing.
            if (! $purpose->admits($locked, $subject)) {
                throw new ReauthTargetGone;
            }
            $this->verifyReauthProof($locked, $proof, $session);

            return $write($locked, Member::whereKey($otherId)->lockForUpdate()->firstOrFail());
        }, attempts: FriendRequestLock::ATTEMPTS);
    }
}
