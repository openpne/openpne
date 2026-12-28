<?php

declare(strict_types=1);

namespace App\Features\PasswordHelp;

use App\Auth\External\ExternalSignInOnly;
use App\Auth\LoginAddress;
use App\Features\Member\MemberConfigCategory;
use App\Models\Member;
use App\Models\PasswordCode;
use App\Models\PasswordHelper;
use App\Models\PasswordPage;
use App\Support\SiteMail;
use App\Support\SurfaceResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Support\SessionKey;
use SensitiveParameter;

/** How a member no mail reaches gets a new password: a code they kept, or a page the operator prints (docs/internals/security.md, "A forgotten password without mail"). */
final class PasswordHelp
{
    /** Crockford's base 32: no letter that reads as a digit. */
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    private const SHOWN = 'passwordCode';

    /** Whether the settings offer a code: someone a mail reaches keeps the one they have, but needs none. */
    public static function offeredTo(Member $member): bool
    {
        return ! ExternalSignInOnly::inForce() && ! $member->isAiAccount() && (! $member->isReachedByMail() || self::hasCode($member));
    }

    /** Whether the settings have the page: for one's own ways back in, or for those one helps. */
    public static function hasPage(Member $member): bool
    {
        return self::offeredTo($member) || (! ExternalSignInOnly::inForce() && PasswordHelpers::concerns($member));
    }

    public static function hasCode(Member $member): bool
    {
        return PasswordCode::usable()->whereKey($member->getKey())->exists();
    }

    /** Whether changing the password from inside ends something the member had prepared (PasswordHelpers::settle()). */
    public static function endsWithPassword(Member $member): bool
    {
        return (self::hasCode($member) || ! $member->isReachedByMail() && PasswordHelper::where('member_id', $member->getKey())->exists()) && PasswordHelpers::hold($member) === null;
    }

    /** Whether to ask this member to prepare for a forgotten password; not during a hold, when they cannot. */
    public static function unprepared(Member $member): bool
    {
        return ! ExternalSignInOnly::inForce() && ! $member->isAiAccount() && ! $member->isReachedByMail() && ! self::hasCode($member) && ! PasswordHelpers::has($member)
            && PasswordHelpers::hold($member) === null;
    }

    public static function unpreparedMembers(): int
    {
        if (ExternalSignInOnly::inForce()) {
            return 0;
        }

        return Member::query()->whereNull('owner_member_id')
            ->when(SiteMail::enabled(), static fn (Builder $unmailed): Builder => $unmailed->whereNull('email'))
            ->where(static fn (Builder $named): Builder => $named->whereNotNull('email')->orWhereNotNull('login_id'))
            ->whereNotIn('id', PasswordCode::usable()->select('member_id'))
            ->whereNotIn('id', PasswordHelpers::prepared())
            ->count();
    }

    public static function find(string $login): ?Member
    {
        return LoginAddress::member(Member::query()->whereNull('owner_member_id'), Str::lower(Str::trim($login)));
    }

    /** A new code in place of any before, returned the one time it can be read. */
    public static function makeCode(Member $member): string
    {
        $raw = '';
        for ($i = 0; $i < 16; $i++) {
            $raw .= self::ALPHABET[random_int(0, 31)];
        }
        PasswordCode::updateOrCreate(['member_id' => $member->getKey()], ['code_hash' => self::hash($raw), 'created_at' => now(), 'expires_at' => null]);

        return implode('-', str_split($raw, 4));
    }

    public static function hash(#[SensitiveParameter] string $code): string
    {
        $typed = strtr(Str::upper((string) preg_replace('/[\s\p{Pd}\x{2212}\x{30FC}]+/u', '', mb_convert_kana(mb_scrub($code), 'as'))), ['O' => '0', 'I' => '1', 'L' => '1']);

        return hash('sha256', $typed);
    }

    /** Shown by the next page alone: as flash, which Inertia keeps out of the browser's history. */
    public static function showNext(#[SensitiveParameter] string $code): void
    {
        Inertia::flash(self::SHOWN, $code);
    }

    /** The code for a Classic page, which is drawn from the same flash. */
    public static function shown(): ?string
    {
        $code = session(SessionKey::FLASH_DATA)[self::SHOWN] ?? null;

        return is_string($code) ? $code : null;
    }

    /** @return string the raw token of a page that sets the member's password once; one printed before stops working */
    public static function openPage(Member $member): string
    {
        $raw = Str::random(40);
        PasswordPage::updateOrCreate(['member_id' => $member->getKey()], ['token_hash' => hash('sha256', $raw), 'created_at' => now()]);

        return $raw;
    }

    public static function settingsUrl(bool $joined = false): string
    {
        return SurfaceResolver::resolve(request(), 'member') === SurfaceResolver::CLASSIC
            ? route('member.config', ['category' => MemberConfigCategory::PasswordHelp->value] + ($joined ? ['joined' => 1] : []))
            : route('member.config.password-help', $joined ? ['joined' => 1] : []);
    }
}
