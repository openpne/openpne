<?php

declare(strict_types=1);

namespace App\Features\PasswordHelp;

use App\Auth\LoginAddress;
use App\Auth\MemberSessions;
use App\Models\Member;
use App\Models\PasswordCode;
use App\Models\PasswordHelper;
use App\Models\PasswordHelpRequest;
use App\Support\SecurityLog;
use App\Support\SiteMail;
use App\Support\UserAgentLabel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

/** How a member no mail reaches gets a new password: a code they kept, or a member they chose. */
final class PasswordHelp
{
    /** Crockford's base 32: no letter that reads as a digit. */
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    /** Someone a mail reaches has the mailed link, and needs no other way in beside it. */
    public static function serves(Member $member): bool
    {
        return ! $member->isAiAccount() && ! $member->isReachedByMail();
    }

    /** Whether the member could set a new password without the operator. */
    public static function prepared(Member $member): bool
    {
        return PasswordCode::whereKey($member->getKey())->exists()
            || PasswordHelper::where('member_id', $member->getKey())->whereNotNull('accepted_at')->exists();
    }

    /** How many members a forgotten password would leave to the operator. */
    public static function unpreparedMembers(): int
    {
        return Member::query()->whereNull('owner_member_id')
            ->when(SiteMail::enabled(), static fn (Builder $unmailed): Builder => $unmailed->whereNull('email'))
            ->whereNotIn('id', PasswordCode::query()->select('member_id'))
            ->whereNotIn('id', PasswordHelper::query()->whereNotNull('accepted_at')->select('member_id'))
            ->count();
    }

    public static function find(string $login): ?Member
    {
        $member = LoginAddress::member(Member::query()->whereNull('owner_member_id'), Str::lower(Str::trim($login)));

        return $member !== null && self::serves($member) ? $member : null;
    }

    /** A new code in place of any before, returned the one time it can be read. */
    public static function makeCode(Member $member): string
    {
        $raw = '';
        for ($i = 0; $i < 16; $i++) {
            $raw .= self::ALPHABET[random_int(0, 31)];
        }
        PasswordCode::updateOrCreate(['member_id' => $member->getKey()], ['code_hash' => self::hash($raw), 'created_at' => now()]);

        return implode('-', str_split($raw, 4));
    }

    public static function hash(#[SensitiveParameter] string $code): string
    {
        $typed = strtr(Str::upper((string) preg_replace('/[\s\-]+/', '', mb_convert_kana($code, 'as'))), ['O' => '0', 'I' => '1', 'L' => '1']);

        return hash('sha256', $typed);
    }

    /** @return string the raw token of the page the person waits on */
    public static function ask(?Member $member): string
    {
        $raw = Str::random(40);
        PasswordHelpRequest::create([
            'member_id' => $member?->getKey(),
            'token_hash' => hash('sha256', $raw),
            'digits' => str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT),
            'device' => UserAgentLabel::for(request()->userAgent()),
            'created_at' => now(),
        ]);

        return $raw;
    }

    /** For the operator's command, which vouches for whoever it hands the page to. */
    public static function openByOperator(Member $member): string
    {
        $raw = self::ask($member);
        PasswordHelpRequest::where('token_hash', hash('sha256', $raw))->update(['by_operator' => true, 'approved_at' => now(), 'usable_at' => now(), 'device' => null]);

        return $raw;
    }

    public static function request(#[SensitiveParameter] string $raw): ?PasswordHelpRequest
    {
        return PasswordHelpRequest::where('token_hash', hash('sha256', $raw))->first();
    }

    public static function helps(int $helperId, Member $member): bool
    {
        return self::serves($member) && PasswordHelper::where('member_id', $member->getKey())->where('helper_id', $helperId)->whereNotNull('accepted_at')
            ->whereHas('helper', fn ($helper) => $helper->where('is_login_rejected', false)->whereNull('withdrawal_started_at'))->exists();
    }

    /**
     * Call in a transaction that proved the helper is themselves. A device still signed in is given time to
     * object; with none, nobody would see it, and waiting would guard nothing.
     */
    public static function approve(Member $helper, Member $member, string $digits): ?PasswordHelpRequest
    {
        Member::whereKey($member->getKey())->lockForUpdate()->first();
        if (! self::helps((int) $helper->getKey(), $member)) {
            return null;
        }
        $request = PasswordHelpRequest::where('member_id', $member->getKey())->where('digits', $digits)
            ->whereNull('approved_at')->whereNull('stopped_at')->where('created_at', '>', now()->subMinutes(PasswordHelpRequest::ASK_MINUTES))
            ->lockForUpdate()->latest('id')->first();
        if ($request === null) {
            return null;
        }
        $waits = ! MemberSessions::listable() || MemberSessions::of($member) !== [];
        $request->update(['helper_id' => $helper->getKey(), 'approved_at' => now(), 'usable_at' => $waits ? now()->addHours(PasswordHelpRequest::WAIT_HOURS) : now()]);
        DB::afterCommit(fn () => SecurityLog::event('password.help_approved', ['member_id' => (int) $member->getKey(), 'actor' => (int) $helper->getKey(), 'waits' => $waits]));

        return $request;
    }

    /** What a signed-in device of the member is asked about. */
    public static function awaitingAnswer(Member $member): ?PasswordHelpRequest
    {
        return PasswordHelpRequest::with('helper')->where('member_id', $member->getKey())->whereNotNull('approved_at')->where('by_operator', false)
            ->whereNull('stopped_at')->whereNull('used_at')->where('usable_at', '>', now()->subHours(PasswordHelpRequest::USE_HOURS))->latest('id')->first();
    }

    /**
     * After a helper's reset the ways into the account stay as they are for a while, so that the member's own code
     * still takes it back if the helper did it for themselves.
     */
    public static function hold(Member $member): ?PasswordHelpRequest
    {
        return PasswordHelpRequest::with('helper')->where('member_id', $member->getKey())->where('by_operator', false)
            ->where('used_at', '>', now()->subDays(PasswordHelpRequest::HOLD_DAYS))->whereNull('hold_ended_at')->latest('used_at')->first();
    }
}
