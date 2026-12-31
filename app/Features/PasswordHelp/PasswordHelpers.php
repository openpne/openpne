<?php

declare(strict_types=1);

namespace App\Features\PasswordHelp;

use App\Auth\External\ExternalSignInOnly;
use App\Auth\MemberSessions;
use App\Auth\PasswordAuthority;
use App\Auth\Reauth\ReauthPurpose;
use App\Models\ExternalAccount;
use App\Models\InviteLink;
use App\Models\Member;
use App\Models\PasswordCode;
use App\Models\PasswordHelper;
use App\Models\PasswordHelpRequest;
use App\Models\PasswordPage;
use App\Notifications\Member\AccountSecurityNotification;
use App\Support\Feature;
use App\Support\SiteMail;
use App\Support\SurfaceResolver;
use App\Support\UserAgentLabel;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

/** A new password with the word of a member chosen before (docs/internals/security.md, "A helper"). */
final class PasswordHelpers
{
    /** Requests of one member that can wait for digits at once: far more than one person can make, so that a stranger does not use them up, and few beside the million numbers. */
    private const ASKING = 1000;

    /**
     * Someone a mail reaches has the mailed link. An administrator's helper would hold the site too, so whoever runs
     * the server is theirs.
     */
    public static function mayHave(Member $member): bool
    {
        return ! $member->isAiAccount() && ! $member->isReachedByMail() && ! $member->isAdministrator();
    }

    /** @return Builder<PasswordHelper> those who could help now */
    private static function able(): Builder
    {
        return PasswordHelper::query()->whereNotNull('accepted_at')
            ->whereHas('helper', static fn (Builder $helper): Builder => $helper->where('is_login_rejected', false)->whereNull('withdrawal_started_at'));
    }

    public static function helps(int $helperId, Member $member): bool
    {
        return self::mayHave($member) && self::able()->where('member_id', $member->getKey())->where('helper_id', $helperId)->exists();
    }

    public static function has(Member $member): bool
    {
        return self::mayHave($member) && self::able()->where('member_id', $member->getKey())->exists();
    }

    /** @return Builder<PasswordHelper> the members with a helper, among those who may have one */
    public static function prepared(): Builder
    {
        return self::able()->whereHas('member', static fn (Builder $member): Builder => $member->whereNull('admin_granted_at'))->select('member_id');
    }

    /** Whether the member is asked to help, or helps already. */
    public static function concerns(Member $member): bool
    {
        return PasswordHelper::where('helper_id', $member->getKey())->exists();
    }

    /** Whether a notification of this reason is answered on the page of the settings about a forgotten password. */
    public static function isAbout(mixed $reason): bool
    {
        return in_array($reason, ['helper_asked', 'helper_agreed', 'helper_left', 'helper_declined', 'help_wanted', 'help_ended', 'help_approved', 'help_approved_at_once', 'code_made'], true);
    }

    /** The last reset with a helper's word that still holds the ways into the account. */
    public static function hold(Member $member): ?PasswordHelpRequest
    {
        return PasswordHelpRequest::with('helper')->where('member_id', $member->getKey())->holding()->latest('used_at')->first();
    }

    /**
     * What every page tells the member, since no mail can.
     *
     * @return array<string, mixed>|null
     */
    public static function notice(Member $member): ?array
    {
        if (ExternalSignInOnly::inForce()) {
            return null;
        }

        if ($member->isReachedByMail()) {
            return null;
        }
        // One query, as this is asked on every page.
        $rows = PasswordHelpRequest::with('helper')->where('member_id', $member->getKey())->where('approved_at', '>', now()->subDays(PasswordHelpRequest::HOLD_DAYS + 4))->latest('id')->get();
        $asked = self::mayHave($member) ? $rows->first(static fn (PasswordHelpRequest $row): bool => in_array($row->state(), ['waiting', 'ready'], true)) : null;
        if ($asked !== null) {
            self::waitForDevices($asked, $member);
        }
        $hold = $rows->filter->holds()->sortBy('used_at')->last();
        $held = $hold === null ? [] : ['heldUntil' => $hold->used_at?->addDays(PasswordHelpRequest::HOLD_DAYS)->toIso8601String(), 'refuses' => ReauthPurpose::heldValues()];
        if ($asked !== null && $asked->helper_id !== null && self::helps($asked->helper_id, $member)) {
            return $held + ['kind' => 'asked', 'id' => $asked->id, 'helper' => $asked->helper?->name, 'device' => $asked->device, 'at' => $asked->created_at->toIso8601String(),
                'until' => $asked->usable_at?->toIso8601String(), 'usable' => $asked->state() === 'ready'];
        }

        return $hold === null ? null : $held + ['kind' => 'held', 'id' => $hold->id, 'helper' => $hold->helper?->name, 'device' => $hold->device, 'at' => $hold->used_at?->toIso8601String(),
            'until' => $hold->used_at?->addDays(PasswordHelpRequest::HOLD_DAYS)->toIso8601String(), 'usable' => false,
            'codeMadeAt' => PasswordCode::usable()->find($member->getKey())?->created_at->toIso8601String()];
    }

    /**
     * The settings about helpers, on both looks.
     *
     * @return array<string, mixed>
     */
    public static function page(Member $viewer, bool $classic): array
    {
        $mayHave = self::mayHave($viewer);
        $own = $mayHave ? PasswordHelper::with('helper')->where('member_id', $viewer->getKey())->orderBy('created_at')->orderBy('helper_id')->get() : collect();
        $candidates = $mayHave && Feature::Friend->enabled()
            ? $viewer->friendships()->whereNull('owner_member_id')->whereNotIn('members.id', $own->pluck('helper_id'))->orderBy('name')->orderBy('members.id')->limit(500)->get(['members.id', 'members.name'])
            : collect();
        $shared = $candidates->countBy('name');
        // The other person's browser decides which look their login page has.
        $labels = collect([true, false])->filter(static fn (bool $look): bool => $look === $classic || SurfaceResolver::coexists())
            ->map(static fn (bool $look): string => $look ? __('Can not access your account?') : __('Forgot your password?'))->values();

        return [
            'mayHaveHelpers' => $mayHave && (Feature::Friend->enabled() || $own->isNotEmpty()),
            'held' => self::hold($viewer) !== null,
            'helpers' => $own->map(static fn (PasswordHelper $row): array => ['id' => $row->helper_id, 'name' => $row->helper->name, 'accepted' => $row->accepted_at !== null])->values()->all(),
            // The number tells apart those who share a name; it is the one in the address of their profile.
            'candidates' => $candidates->map(static fn (Member $friend): array => ['id' => (int) $friend->getKey(), 'name' => $shared[$friend->name] > 1 ? "{$friend->name} (ID {$friend->getKey()})" : $friend->name])->values()->all(),
            // By the labels each look has, as the helper reads them out.
            'path' => collect([$labels->count() > 1 ? __('":label" or ":other"', ['label' => $labels[0], 'other' => $labels[1]]) : __('":label"', ['label' => $labels[0]]), SiteMail::enabled() ? __('":label"', ['label' => __('If you sign in with a login ID')]) : null, __('":label"', ['label' => __('If someone helps you')])])
                ->filter()->implode(' → '),
            // Someone who may have no helper by now, as a mail reaches them, keeps their row and is not shown.
            'helping' => PasswordHelper::with('member')->where('helper_id', $viewer->getKey())->orderBy('created_at')->orderBy('member_id')->get()
                ->filter(static fn (PasswordHelper $row): bool => self::mayHave($row->member))
                ->sortBy(static fn (PasswordHelper $row): bool => $row->accepted_at !== null)
                ->map(static fn (PasswordHelper $row): array => ['id' => $row->member_id, 'name' => $row->member->name, 'accepted' => $row->accepted_at !== null,
                    'loginName' => $row->accepted_at === null ? null : $row->member->login_id ?? $row->member->email])->values()->all(),
        ];
    }

    /**
     * The digits come from the token and the token holds its time, so the page of a name nobody has, or of a member
     * without a helper, looks the same and nothing is stored for it.
     *
     * @return string the raw token of the page the person waits on
     */
    public static function ask(?Member $member): string
    {
        if ($member === null || ! self::has($member)) {
            return self::token();
        }

        return DB::transaction(static function () use ($member): string {
            Member::whereKey($member->getKey())->lockForUpdate()->firstOrFail();
            $taken = PasswordHelpRequest::where('member_id', $member->getKey())->asking()->pluck('digits')->flip();
            do {
                $raw = self::token();
            } while ($taken->has(self::digits($raw)));

            if ($taken->count() < self::ASKING) {
                PasswordHelpRequest::create([
                    'member_id' => $member->getKey(), 'token_hash' => hash('sha256', $raw), 'digits' => self::digits($raw),
                    'device' => UserAgentLabel::for(request()->userAgent()), 'created_at' => now(),
                ]);
            }

            return $raw;
        }, attempts: 3);
    }

    private static function token(): string
    {
        return sprintf('%08x', now()->getTimestamp()).Str::random(32);
    }

    public static function find(#[SensitiveParameter] string $raw): ?PasswordHelpRequest
    {
        return PasswordHelpRequest::with('member')->where('token_hash', hash('sha256', $raw))->first();
    }

    /** What the page of a token nothing is stored for says. */
    public static function stateOfNobody(#[SensitiveParameter] string $raw): string
    {
        $asked = hexdec(substr($raw, 0, 8));

        return $asked <= now()->getTimestamp() && $asked > now()->subMinutes(PasswordHelpRequest::ASK_MINUTES)->getTimestamp() ? 'asking' : 'over';
    }

    public static function digits(#[SensitiveParameter] string $raw): string
    {
        return str_pad((string) (hexdec(substr(hash_hmac('sha256', $raw, (string) config('app.key')), 0, 12)) % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /**
     * In the transaction that proved the helper is themselves, both rows locked. A device still signed in is given
     * time to object; with none nobody would see it, and waiting would guard nothing.
     */
    public static function approve(Member $helper, Member $member, string $digits): ?PasswordHelpRequest
    {
        if (! self::helps((int) $helper->getKey(), $member)) {
            return null;
        }
        $request = PasswordHelpRequest::where('member_id', $member->getKey())->asking()->where('digits', $digits)->lockForUpdate()->first();
        if ($request === null) {
            return null;
        }
        $waits = ! MemberSessions::listable() || MemberSessions::of($member) !== [];
        $request->update(['helper_id' => $helper->getKey(), 'approved_at' => now(), 'usable_at' => $waits ? now()->addHours(PasswordHelpRequest::WAIT_HOURS) : now()->subSecond()]);

        return $request;
    }

    /**
     * One let through at once waits after all when a device is signed in by the time it is used. A sign-in may have come
     * since, and a request under way that moves its session to a new id leaves no row for a moment.
     */
    public static function waitForDevices(PasswordHelpRequest $asked, Member $member): void
    {
        if ($asked->state() === 'ready' && $asked->skippedWait() && MemberSessions::of($member) !== []) {
            PasswordHelpRequest::whereKey($asked->getKey())->whereColumn('usable_at', '<', 'approved_at')->whereNull('used_at')->whereNull('stopped_at')
                ->update(['usable_at' => now()->addHours(PasswordHelpRequest::WAIT_HOURS)]);
            $asked->refresh();
        }
    }

    /** Friends only, and never one who could not agree. */
    public static function propose(Member $member, Member $helper): bool
    {
        if (! Feature::Friend->enabled() || ! self::mayHave($member) || $helper->isAiAccount() || ! DB::table('friendships')->where('member_id', $member->getKey())->where('friend_id', $helper->getKey())->exists()) {
            return false;
        }

        return PasswordHelper::insertOrIgnore(['member_id' => $member->getKey(), 'helper_id' => $helper->getKey(), 'created_at' => now()]) === 1;
    }

    /** One row for each pair and reason unread, so that asking and removing over and over fills nobody's list. */
    public static function tell(?Member $told, string $reason, Member $other): void
    {
        rescue(function () use ($told, $reason, $other): void {
            $notice = new AccountSecurityNotification($reason, null, $other->name);
            $told?->unreadNotifications()->where('type', AccountSecurityNotification::class)->limit(50)->get()
                ->filter(fn (DatabaseNotification $row): bool => $row->data == $notice->toArray($told))->each->delete();
            $told?->notify($notice);
        });
    }

    /**
     * What a new password leaves of the other ways to set one, in the transaction that wrote it. Whoever knew the old
     * password may have made the code or chosen the helpers, so both end with it. A helper's word is worth less: the code
     * goes on working through the hold it begins, and a password set from inside changes nothing of that.
     */
    public static function settle(Member $locked, Session|PasswordAuthority $authority, ?int $keepAccount = null): void
    {
        $id = (int) $locked->getKey();
        PasswordPage::whereKey($id)->delete();
        // The notices of a sign-in that was not the member's say to change the password, which has to be enough.
        ExternalAccount::where('member_id', $id)->when($keepAccount !== null, static fn (Builder $others): Builder => $others->whereKeyNot($keepAccount))->delete();
        PasswordHelpRequest::where('member_id', $id)->whereNull('used_at')->whereNull('stopped_at')->update(['stopped_at' => now()]);
        self::takeBackGiven($id);

        if ($authority instanceof RequestAuthority) {
            PasswordCode::usable()->whereKey($id)
                ->update(['expires_at' => now()->addDays(PasswordHelpRequest::HOLD_DAYS)]);

            return;
        }

        $holding = PasswordHelpRequest::where('member_id', $id)->holding();
        if ($authority instanceof Session && $holding->exists()) {
            return;
        }
        // The code just used has made room for its successor.
        if (! $authority instanceof CodeAuthority) {
            PasswordCode::whereKey($id)->delete();
        }
        $holding->update(['hold_ended_at' => now()]);
        $helpers = PasswordHelper::with('helper')->where('member_id', $id)->whereNotNull('accepted_at')->get();
        PasswordHelper::where('member_id', $id)->delete();
        DB::afterCommit(static fn () => $helpers->each(static fn (PasswordHelper $row) => self::tell($row->helper, 'help_ended', $locked)));
    }

    /**
     * Whoever was in this account may have given its word to someone, or have made a link that lets somebody in and makes
     * them its friend. In the caller's transaction; but neither the members who asked nor the links are locked, so a row
     * that another request holds is passed by and taken after the commit. That is tried again when a request is in the way,
     * and never a failure of the change that has been made.
     */
    public static function takeBackGiven(int $memberId): void
    {
        $words = static fn () => PasswordHelpRequest::where('helper_id', $memberId)->whereNull('used_at')->whereNull('stopped_at');
        $links = static fn () => InviteLink::where('member_id', $memberId)->where('without_email', true);

        PasswordHelpRequest::whereKey($words()->lock('for update skip locked')->pluck('id'))->update(['stopped_at' => now()]);
        // Closed, not deleted yet: the delete reaches the registrations begun through a link, which another request may hold.
        InviteLink::whereKey($links()->lock('for update skip locked')->pluck('id'))->update(['max_uses' => 0, 'expires_at' => now()]);

        DB::afterCommit(static function () use ($words, $links): void {
            rescue(static fn () => DB::transaction(static fn () => $words()->update(['stopped_at' => now()]), attempts: 5));
            rescue(static fn () => DB::transaction(static fn () => $links()->delete(), attempts: 5));
        });
    }
}
