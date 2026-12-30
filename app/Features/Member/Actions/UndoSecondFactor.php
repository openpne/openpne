<?php

declare(strict_types=1);

namespace App\Features\Member\Actions;

use App\Auth\External\ExternalSignInOnly;
use App\Auth\SessionRevocation;
use App\Features\AiAccount\AiAccountTokens;
use App\Features\AiAccount\MemberTokens;
use App\Features\Member\ExternalAccounts;
use App\Features\Member\UndoableRegistration;
use App\Features\Member\UndoableRegistrations;
use App\Features\PasswordHelp\PasswordHelpers;
use App\Models\ExternalAccount;
use App\Models\Member;
use App\Models\PasswordCode;
use App\Models\PasswordHelper;
use App\Models\PasswordHelpRequest;
use App\Models\PasswordPage;
use App\Models\SecondFactorUndo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Passkeys\Actions\DeletePasskey;

/**
 * Takes back what the link stands for and leaves the member to set a new password by mail
 * (docs/internals/security.md, "Taking back a registration"). Every session is revoked with none kept.
 */
class UndoSecondFactor
{
    public function __construct(
        private readonly DisableTwoFactorAuthentication $disable,
        private readonly DeletePasskey $deletePasskey,
    ) {}

    /** @return array{Member, Collection<int, UndoableRegistration>, bool}|null what it took back and whether an earlier registration could be too; null when the link takes nothing back any more */
    public function __invoke(SecondFactorUndo $found): ?array
    {
        // Hashed before the transaction, which takes SQLite's write lock at BEGIN.
        $unusable = Hash::make(Str::random(64));

        return DB::transaction(function () use ($found, $unusable): ?array {
            // The member's row before the link's, the order a registration takes them in.
            $member = Member::whereKey($found->member_id)->lockForUpdate()->first();
            $undo = $member === null ? null : SecondFactorUndo::whereKey($found->id)->lockForUpdate()->first();
            if ($member === null || $undo === null) {
                return null;
            }

            $registrations = UndoableRegistrations::from($undo, $member);
            if ($registrations->isEmpty()) {
                return null;
            }

            foreach ($registrations as $registration) {
                if ($registration->passkey !== null) {
                    ($this->deletePasskey)($member, $registration->passkey);
                } else {
                    ($this->disable)($member);
                    $member->forceFill(['mfa_setup_version' => (int) $member->mfa_setup_version + 1]);
                }
            }

            // A registration the member does not recognize leaves neither the codes nor the password to be trusted.
            $member->forceFill(['two_factor_recovery_codes' => null, 'password' => $unusable])->save();
            PasswordPage::whereKey($member->getKey())->delete();
            // Where nothing else signs them in, only what their address connects again: the rest would shut the member out as well.
            (ExternalSignInOnly::inForce() ? ExternalAccounts::replaceable($member) : ExternalAccount::where('member_id', $member->getKey()))->delete();
            PasswordCode::whereKey($member->getKey())->delete();
            PasswordHelper::where('member_id', $member->getKey())->delete();
            PasswordHelpRequest::where('member_id', $member->getKey())->whereNull('used_at')->update(['stopped_at' => now()]);
            PasswordHelpers::takeBackGiven((int) $member->getKey());

            SessionRevocation::revokeMember($member);
            AiAccountTokens::revokeOwnedBy($member);
            MemberTokens::deleteOAuth($member);
            $earlier = UndoableRegistrations::before($undo, $member)->isNotEmpty();
            UndoableRegistrations::forgetFrom($undo);

            return [$member, $registrations, $earlier];
        }, attempts: 3);
    }
}
