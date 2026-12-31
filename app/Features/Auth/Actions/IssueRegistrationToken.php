<?php

namespace App\Features\Auth\Actions;

use App\Features\Auth\AddressRegisteredMeanwhile;
use App\Features\Auth\MemberCapacity;
use App\Features\Auth\MemberCapacityReached;
use App\Features\Auth\RegistrationLinkUnusable;
use App\Features\Auth\RegistrationMode;
use App\Features\Auth\RegistrationTokenSource;
use App\Mail\Template\MailUrlMapper;
use App\Models\AdminRoleInvite;
use App\Models\InviteLink;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Notifications\Auth\RegistrationLinkNotification;
use App\Rules\NewEmailAddress;
use App\Rules\NewLoginId;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * A known address returns AlreadyMember without issuing or mailing, so a caller that shows the same
 * screen either way reveals nothing about which addresses are registered. The email is lowercased
 * here because Fortify's lowercase_usernames runs only in Fortify's own controller, which this flow
 * bypasses.
 */
class IssueRegistrationToken
{
    public function __construct(private readonly MemberCapacity $capacity) {}

    public function __invoke(
        string $email,
        RegistrationTokenSource $source = RegistrationTokenSource::Selfservice,
        ?Member $inviter = null,
        ?string $message = null,
        ?InviteLink $link = null,
    ): IssueResult {
        $email = Str::lower(Str::trim($email));
        [$result, $raw] = $this->issue($email, $source, $inviter, link: $link);

        if ($raw !== null) {
            // An invite link's maker is not named, as on its screen: whoever finds the link could ask for this mail.
            Notification::route('mail', $email)->notify(
                new RegistrationLinkNotification($raw, app()->getLocale(), $source, $link === null ? $inviter?->name : null, $message),
            );
        }

        return $result;
    }

    /**
     * The link itself instead of a mail carrying it: nothing shows the address can receive mail, so
     * the caller vouches for it, which only the operator's commands may (docs/internals/security.md,
     * "Registration links").
     *
     * @param  (Closure(CarbonInterface): void)|null  $alongside  written in the transaction that writes the link, given the link's creation time, so neither is kept without the other
     */
    public function unmailedLink(string $email, RegistrationTokenSource $source, ?Closure $alongside = null): IssueResult|string
    {
        [$result, $raw] = $this->issue(Str::lower(Str::trim($email)), $source, null, $alongside);

        return $raw === null ? $result : MailUrlMapper::resolve('member/register?token='.$raw);
    }

    /**
     * The raw token alone, for an address an access proxy or an identity provider vouched for on the request that asks
     * (docs/internals/security.md, "Signing in through an access proxy" and "Without a password").
     *
     * @param  bool  $toMailbox  whether an administrator's invitation to the address still has to be answered from its mail
     *
     * @throws RegistrationLinkUnusable where the invite link was stopped, or such an invitation made, meanwhile
     */
    public function unmailedToken(string $email, RegistrationTokenSource $source, ?Member $inviter = null, ?InviteLink $link = null, bool $toMailbox = false): IssueResult|string
    {
        $email = Str::lower(Str::trim($email));
        $invited = self::invited($email)->first();
        // One the mode has stopped since does not stand in the way of whom a provider registers.
        $renews = $invited !== null && ($source !== RegistrationTokenSource::Provider || RegistrationMode::current()->allows($invited->source, AdminRoleInvite::liveFor($email)));
        [$result, $raw] = $this->issue($email, $source, $inviter, link: $link, renews: $renews, toMailbox: $toMailbox);

        return $raw ?? $result;
    }

    /** Whether someone chose to invite the address and that link still works. */
    public static function isInvited(string $email): bool
    {
        return self::invited(Str::lower($email))->exists();
    }

    /** @return Builder<RegistrationToken> */
    private static function invited(string $email): Builder
    {
        return RegistrationToken::where('email', $email)->live()->whereIn('source', RegistrationTokenSource::PERSONAL);
    }

    /**
     * @param  string  $email  already trimmed and lowercased, and one NewEmailAddress accepts (anything else throws)
     * @param  (Closure(CarbonInterface): void)|null  $alongside
     * @return array{IssueResult, ?string} the raw token only when one was issued
     */
    private function issue(string $email, RegistrationTokenSource $source, ?Member $inviter, ?Closure $alongside = null, ?InviteLink $link = null, bool $renews = false, bool $toMailbox = false): array
    {
        $loginId = $source === RegistrationTokenSource::AdminRoleInvite && NewLoginId::accepts($email);
        if (! $loginId && ! NewEmailAddress::accepts($email)) {
            throw new InvalidArgumentException('A registration link is only issued for an address NewEmailAddress accepts.');
        }

        // Case-insensitive so the no-op holds on any collation: members.email is lowercased on the
        // app's own creation paths, but an upgraded row can be verbatim mixed-case, and a
        // case-sensitive store (SQLite/PostgreSQL) would otherwise miss it and leak a token + mail.
        if ($loginId ? Member::where('login_id', $email)->exists() : Member::whereRaw('lower(email) = ?', [$email])->exists()) {
            return [IssueResult::AlreadyMember, null];
        }

        // A single atomic upsert, so two concurrent first requests cannot race the unique index into a
        // 500, and the provenance columns are overwritten on every issuance so a self re-request never
        // inherits a prior invite's provenance.
        $raw = Str::random(40);
        $write = static function () use ($email, $loginId, $raw, $source, $inviter, $alongside, $link, $renews, $toMailbox): void {
            if ($link !== null) {
                // The link ahead of the token, the order CompleteRegistration and StopInviteLink lock them in.
                if (InviteLink::whereKey($link->getKey())->sharedLock()->first() === null) {
                    throw new RegistrationLinkUnusable(refused: false);
                }
            }

            if ($link !== null || $renews) {
                // Whoever holds the link can enter any address, so a personal invitation to it is mailed again rather than replaced by one that ends with the link.
                if (self::invited($email)->update(['token' => hash('sha256', $raw)]) > 0) {
                    self::leaveToMailbox($email, $toMailbox);

                    return;
                }
            }

            $createdAt = now();
            RegistrationToken::upsert(
                [[
                    'email' => $email,
                    'token' => hash('sha256', $raw),
                    'source' => $source->value,
                    'inviter_id' => $inviter?->getKey(),
                    'invite_link_id' => $link?->getKey(),
                    'created_at' => $createdAt,
                ]],
                ['email'],
                ['token', 'source', 'inviter_id', 'invite_link_id', 'created_at'],
            );

            if ($alongside !== null) {
                $alongside($createdAt);
            }

            self::leaveToMailbox($email, $toMailbox);

            // Plain, since a locking read deadlocks with registrations of neighbouring addresses, and correct only while no consistent read precedes the upsert in this transaction (CapacityLock::hold's counts follow its lock).
            if (Member::where($loginId ? 'login_id' : 'email', $email)->exists()) {
                throw new AddressRegisteredMeanwhile;
            }
        };

        try {
            $this->capacity->reserveToken($email, $write);
        } catch (MemberCapacityReached) {
            return [IssueResult::CapacityFull, null];
        } catch (AddressRegisteredMeanwhile) {
            return [IssueResult::AlreadyMember, null];
        }

        return [IssueResult::Issued, $raw];
    }

    /** Asked after the write, which waits for an invitation being made to the same address. */
    private static function leaveToMailbox(string $email, bool $toMailbox): void
    {
        if ($toMailbox && AdminRoleInvite::liveFor($email)) {
            throw new RegistrationLinkUnusable(refused: false);
        }
    }
}
