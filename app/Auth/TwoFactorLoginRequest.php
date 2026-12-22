<?php

namespace App\Auth;

use App\Models\Member;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\FailedTwoFactorLoginResponse;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest as FortifyTwoFactorLoginRequest;

/**
 * Fortify's, with the challenge ended once its member is gone, banned, revoked since the password was
 * checked, or without the authenticator app (docs/internals/sessions.md, "Revocation").
 */
class TwoFactorLoginRequest extends FortifyTwoFactorLoginRequest
{
    public const GENERATION = 'login.generation';

    public function hasChallengedUser()
    {
        return $this->challengedUser !== null || $this->standingMember() !== null;
    }

    public function challengedUser()
    {
        if ($this->challengedUser !== null) {
            return $this->challengedUser;
        }

        $member = $this->standingMember();

        if ($member === null) {
            throw new HttpResponseException($this->wantsJson()
                ? app(FailedTwoFactorLoginResponse::class)->toResponse($this)
                : redirect()->route('login'));
        }

        return $this->challengedUser = $member;
    }

    public function hasValidCode()
    {
        if (! $this->code) {
            return false;
        }

        $member = $this->challengedUser();
        $budget = app(LoginCodeBudget::class);
        $budget->reserve($member);

        // Compared on the locked row, so a factor removed or a login revoked since the request began
        // completes nothing, and one code sent twice at once is accepted once.
        $valid = DB::transaction(function () use ($member): bool {
            $locked = Member::whereKey($member->getKey())->lockForUpdate()->first();

            return $locked !== null
                && $this->stands($locked)
                && app(TwoFactorAuthenticationProvider::class)->verify(
                    Fortify::currentEncrypter()->decrypt($locked->two_factor_secret), $this->code,
                );
        });

        if ($valid) {
            $budget->clear($member);
            $this->session()->forget(['login.id', self::GENERATION]);
        }

        return $valid;
    }

    public function validRecoveryCode()
    {
        return tap(parent::validRecoveryCode(), fn ($code) => $code && $this->session()->forget(self::GENERATION));
    }

    private function standingMember(): ?Member
    {
        $id = $this->session()->get('login.id');
        $member = $id === null ? null : Member::find($id);

        if ($member !== null && $this->stands($member)) {
            return $member;
        }

        $this->session()->forget(['login.id', 'login.remember', self::GENERATION]);

        return null;
    }

    /** A challenge begun before the generation existed carries none and counts as 0, the column's default. */
    private function stands(Member $member): bool
    {
        return ! $member->is_login_rejected
            && $member->hasEnabledTwoFactorAuthentication()
            && (int) $this->session()->get(self::GENERATION, 0) === (int) $member->session_generation;
    }
}
