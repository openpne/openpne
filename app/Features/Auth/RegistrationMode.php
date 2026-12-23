<?php

namespace App\Features\Auth;

use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use Illuminate\Support\Facades\DB;

/**
 * Who may create an account, mirroring OpenPNE 3's invite_mode. OpenPNE 3 defaulted to invite-only
 * and 404'd the open self-registration entry unless invite_mode was set to open — OpenPNE keeps that
 * floor, so open self-registration is opt-in, not the default.
 */
enum RegistrationMode: string
{
    case Open = 'open';            // Anyone may self-register at /register (behind the CAPTCHA).
    case Invite = 'invite';        // Members invite (/invite); no open self-registration entry.
    case AdminOnly = 'admin_only'; // Only an admin may invite; members cannot.
    case Closed = 'closed';        // Registration suspended: even a valid token cannot complete.

    /**
     * The configured mode from the admin `registration_mode` setting. Falls back to the (restrictive)
     * Invite default on an unset/unknown value, so a missing row or a typo never opens registration.
     */
    public static function current(): self
    {
        return self::tryFrom((string) app(SnsSettingService::class)->get(SnsSettingKey::RegistrationMode))
            ?? self::Invite;
    }

    /** The stored mode past every cache, its row share-locked to the end of the caller's transaction so a mode change commits wholly before or after it. */
    public static function locked(): self
    {
        $stored = DB::table('sns_settings')->where('key', SnsSettingKey::RegistrationMode->value)->sharedLock()->value('value');

        return self::tryFrom((string) SnsSettingKey::RegistrationMode->decode($stored === null ? null : (string) $stored)) ?? self::Invite;
    }

    /** Admin-facing label (translation key) for the current mode; matches the settings page options. */
    public function label(): string
    {
        return match ($this) {
            self::Open => 'Anyone can register',
            self::Invite => 'Invite only',
            self::AdminOnly => 'Admin invite only',
            self::Closed => 'Registration closed',
        };
    }

    /** Whether the open self-registration entry (/register) is exposed; the other modes 404 it. */
    public function allowsOpenRegistration(): bool
    {
        return $this === self::Open;
    }

    /** Whether a logged-in member may invite others. */
    public function allowsMemberInvite(): bool
    {
        return $this === self::Open || $this === self::Invite;
    }

    /** Whether an admin may invite: always, short of a global suspend. */
    public function allowsAdminInvite(): bool
    {
        return $this !== self::Closed;
    }

    /**
     * Re-checked at completion so a tightened mode is retroactive: switching to admin_only stops
     * outstanding self and member links from completing. Closed makes every branch false but the
     * administrator invite's, which in every mode completes only while the address's invite is live.
     *
     * @param  bool  $adminRoleInviteLive  whether the token's address has a live AdminRoleInvite row
     */
    public function allows(RegistrationTokenSource $source, bool $adminRoleInviteLive = false): bool
    {
        return match ($source) {
            RegistrationTokenSource::Selfservice => $this->allowsOpenRegistration(),
            RegistrationTokenSource::MemberInvite, RegistrationTokenSource::InviteLink => $this->allowsMemberInvite(),
            RegistrationTokenSource::AdminInvite => $this->allowsAdminInvite(),
            RegistrationTokenSource::AdminRoleInvite => $adminRoleInviteLive,
        };
    }
}
