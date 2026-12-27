<?php

namespace App\Upgrade\Steps;

use App\Support\Visibility;
use App\Upgrade\ActiveMember;
use App\Upgrade\Audience;
use App\Upgrade\Column;
use App\Upgrade\SourceRef;
use App\Upgrade\UpgradeStep;

/**
 * OpenPNE 3 `member` → OpenPNE `members`, activated members only (ActiveMember). The login email,
 * password hash, profile-page visibility and locale live in the `member_config` KV table, so they
 * are pulled in by correlated subquery, latest row per name; the password lands as the bare MD5 for
 * PasswordWrap, since INSERT...SELECT bypasses the `hashed` cast.
 */
class MemberUpgrade extends UpgradeStep
{
    protected string $source = 'member';

    protected string $target = 'members';

    public function columns(): array
    {
        return [
            'id' => Column::source('id'),
            'name' => Column::source('name'),
            'email' => Column::expr($this->memberConfigCoalesce('pc_address', 'mobile_address'), uses: ['id']),
            'password' => Column::expr($this->memberConfigValueLatest('password'), uses: ['id']),
            'is_login_rejected' => Column::source('is_login_rejected'),
            'profile_visibility' => Column::expr($this->profileVisibilityExpr(), uses: ['id']),
            'locale' => Column::expr($this->localeExpr(), uses: ['id']),
            'last_login_at' => Column::expr($this->memberConfigDatetimeLatest('lastLogin'), uses: ['id']),
            'inviter_id' => Column::expr($this->inviterExpr(), uses: ['invite_member_id']),
            'created_at' => Column::source('created_at'),
            'updated_at' => Column::source('updated_at'),
        ];
    }

    public function targetDefaults(): array
    {
        // No OpenPNE 3 source: PasswordWrap sets password_scheme, a member sets up MFA after the move,
        // and the rest are new since OpenPNE 3 (no migrated member is an AI account, an administrator or mid-withdrawal).
        return ['email_verified_at', 'password_scheme', 'remember_token',
            'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at',
            'avatar_color', 'owner_member_id', 'admin_granted_at', 'admin_generation', 'session_generation', 'mfa_setup_version', 'withdrawal_started_at', 'proposes_since', 'proposes_settings_since', 'is_callable_by_ai', 'login_id'];
    }

    /** NULL is a member who never saved the choice; the page offered only these two tiers (docs/internals/member-profile.md, "Profile page audience"). */
    public function audiences(): array
    {
        return [new Audience('profile_visibility', ['profile_page_public_flag' => [
            $this->memberConfigValueLatest('profile_page_public_flag'),
            [null, Visibility::Members->openPne3PublicFlag(), Visibility::Open->openPne3PublicFlag()],
        ]])];
    }

    /** Only activated members are carried; ActiveMember explains what the inactive rows are. */
    public function filter(): ?string
    {
        return ActiveMember::predicate();
    }

    public function filterColumns(): array
    {
        return ['is_active'];
    }

    /** The address of its own OpenPNE 3 kept for phones, which its login took too. */
    public function mobileAddressSql(): string
    {
        return $this->memberConfigValueLatest('mobile_address');
    }

    /** First non-empty `member_config` value across the given names, else NULL. */
    private function memberConfigCoalesce(string ...$names): string
    {
        $parts = array_map(
            fn (string $name): string => "NULLIF({$this->memberConfigValueLatest($name)}, '')",
            $names,
        );

        return 'COALESCE('.implode(', ', $parts).')';
    }

    /** The latest `member_config` value for a name (no (member_id, name) unique exists), else NULL. */
    private function memberConfigValueLatest(string $name): string
    {
        return $this->memberConfigLatest('`value`', $name);
    }

    /**
     * The typed `value_datetime` of the latest row, not the free-text `value` copy OpenPNE 3 writes
     * beside it: strict sql_mode would abort the step on a malformed text date. A site converted from OpenPNE 2
     * holds the zero date for a member who never signed in.
     */
    private function memberConfigDatetimeLatest(string $name): string
    {
        return $this->memberConfigLatest(Column::zeroDateAsNull('`value_datetime`'), $name);
    }

    private function memberConfigLatest(string $select, string $name): string
    {
        return "(SELECT {$select} FROM ".SourceRef::table('member_config')." WHERE `member_id` = `member`.`id` AND `name` = '{$name}' ORDER BY `id` DESC LIMIT 1)";
    }

    /**
     * The inviter, or NULL for one the upgrade does not carry. OpenPNE 3 clears the reference when an
     * inviter withdraws and shows no name for one that never activated.
     */
    private function inviterExpr(): string
    {
        return 'CASE WHEN '.ActiveMember::referenceGuard('member', 'invite_member_id').' THEN `member`.`invite_member_id` ELSE NULL END';
    }

    /**
     * member_config[language] (e.g. ja_JP, en_US) → a SUPPORTED_LOCALES slug, or NULL for an
     * unrecognised value so the request-time chain (session/Accept-Language) decides instead.
     */
    private function localeExpr(): string
    {
        $lang = $this->memberConfigValueLatest('language');

        return "CASE WHEN {$lang} LIKE 'ja%' THEN 'ja' WHEN {$lang} LIKE 'en%' THEN 'en' ELSE NULL END";
    }

    /**
     * The member's own profile_page_public_flag alone: the SNS-wide override travels as
     * SnsSettingKey::ProfileVisibilityPolicy and is applied on read (docs/internals/member-profile.md, "Profile page audience").
     */
    private function profileVisibilityExpr(): string
    {
        return sprintf(
            "CASE %s WHEN '4' THEN %d ELSE %d END",
            $this->memberConfigValueLatest('profile_page_public_flag'),
            Visibility::Open->value,
            Visibility::Members->value,
        );
    }
}
