<?php

declare(strict_types=1);

namespace App\Auth\External;

use App\Auth\SessionRevocation;
use App\Models\ExternalAccount;
use App\Models\Member;
use App\Support\ReadOnlySite;
use App\Support\SecurityLog;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Asks the providers again after the accounts they signed members in with, and logs out the member of one that is
 * stopped there (docs/internals/security.md, "Accounts stopped at the provider").
 */
final class AccountWatch
{
    private const int MINUTES_IN_USE = 10;

    private const int MINUTES_AWAY = 60;

    /** A page waits for the answer, so not as long as at a sign-in. */
    private const int WAIT_SECONDS = 4;

    private const int REST_SECONDS = 60;

    private const int SWEEP_SECONDS = 3;

    private const int SWEEP_AT_ONCE = 50;

    /** What an account holds while it is not asked after. */
    public const array NOTHING = ['refresh_token' => null, 'asked_at' => null, 'stopped_at' => null];

    public function __construct(private readonly ProviderClient $client) {}

    /** @return array<string, Provider> the providers that are asked, by the hash of their issuer */
    public static function providers(): array
    {
        $asked = [];
        foreach (Provider::all() as $provider) {
            if ($provider->signsOutStopped) {
                $asked[hash('sha256', $provider->issuer)] = $provider;
            }
        }

        return $asked;
    }

    /** Whether the member's AI connections wait for the member to sign in again. */
    public static function holdsBack(Member $member): bool
    {
        $providers = self::providers();

        return $providers !== [] && ExternalAccount::where('member_id', $member->getKey())->whereIn('issuer_hash', array_keys($providers))->whereNotNull('stopped_at')->exists();
    }

    /** They signed in, by whichever way is open to them. */
    public static function signedIn(Member $member): void
    {
        if (Provider::all() === []) {
            return;
        }
        $watched = array_keys(self::providers());
        $stopped = static fn (): Builder => ExternalAccount::where('member_id', $member->getKey())->whereNotNull('stopped_at');
        $stopped()->whereIn('issuer_hash', $watched)->update(['stopped_at' => null]);
        // Found stopped before the setting was taken out: as new, for when it is back.
        $stopped()->whereNotIn('issuer_hash', $watched)->update(self::NOTHING);
    }

    /** For the member who makes this request, in `$session` where it is a page's; true where every login of theirs has just ended. */
    public function ask(Member $member, ?Session $session = null): bool
    {
        $providers = self::providers();
        if ($providers === [] || ReadOnlySite::declared()) {
            return false;
        }

        $ended = false;
        foreach ($this->due(self::MINUTES_IN_USE, $providers)->where('member_id', $member->getKey())->get() as $account) {
            $ended = $this->askAfter($account, $providers[$account->issuer_hash], $session) || $ended;
        }

        return $ended;
    }

    /** For those who are away, whose devices still get pushes: some at a time, after anyone's request is answered. */
    public function sweep(): void
    {
        $providers = self::providers();
        if ($providers === [] || ReadOnlySite::declared() || Cache::has('external-accounts.sweep') || ! Cache::add('external-accounts.sweep', true, self::REST_SECONDS)) {
            return;
        }

        $until = microtime(true) + self::SWEEP_SECONDS;
        // One that is slow or in trouble does not keep the others from their turn.
        foreach (Arr::shuffle(array_keys($providers)) as $issuer) {
            foreach ($this->due(self::MINUTES_AWAY, [$issuer => $providers[$issuer]])->orderBy('asked_at')->orderBy('id')->limit(self::SWEEP_AT_ONCE)->get() as $account) {
                if (microtime(true) >= $until) {
                    return;
                }
                if (Cache::has(self::resting($issuer))) {
                    break;
                }
                $this->askAfter($account, $providers[$issuer]);
            }
        }
    }

    /** What is left of a provider that is asked no more. */
    public static function forgetUnasked(): int
    {
        return ExternalAccount::whereNotIn('issuer_hash', array_keys(self::providers()))->whereNotNull('asked_at')->update(self::NOTHING);
    }

    /**
     * @param  array<string, Provider>  $providers
     * @return Builder<ExternalAccount>
     */
    private function due(int $minutes, array $providers): Builder
    {
        return ExternalAccount::whereIn('issuer_hash', array_keys($providers))->where(static fn (Builder $any): Builder => $any
            ->whereNull('asked_at')
            ->orWhere(static fn (Builder $held): Builder => $held->whereNotNull('refresh_token')->where('asked_at', '<=', now()->subMinutes($minutes))));
    }

    private static function resting(string $issuer): string
    {
        return 'external-accounts.rest.'.$issuer;
    }

    private function askAfter(ExternalAccount $account, Provider $provider, ?Session $session = null): bool
    {
        // From before the setting, so there is nothing to ask with until they sign in again.
        if ($account->asked_at === null) {
            return $this->end($account, $provider, 'not_asked_before', $session);
        }

        $resting = self::resting($account->issuer_hash);
        if (Cache::has($resting)) {
            return false;
        }
        // One request asks: a provider may take each token only once. None does while the database could not keep the answer.
        if (ReadOnlySite::skip(fn (): int => $this->unchanged($account)->where('asked_at', $account->asked_at)->update(['asked_at' => now()]), 0) !== 1) {
            return false;
        }

        try {
            $token = $account->refresh_token;
        } catch (DecryptException) {
            return $this->end($account, $provider, 'unreadable', $session);
        }

        try {
            $next = $this->client->renew($provider, (string) $token, microtime(true) + self::WAIT_SECONDS);
        } catch (AccountStopped $e) {
            return $this->end($account, $provider, $e->getMessage(), $session);
        } catch (SignInFailed $e) {
            // Nobody is logged out for the provider's own trouble.
            ReadOnlySite::skip(static fn () => Cache::put($resting, true, self::REST_SECONDS));
            SecurityLog::refusal('external_account.unasked', ['provider' => $provider->key, 'reason' => $e->getMessage()]);

            return false;
        }
        if ($next !== $token) {
            ReadOnlySite::skip(fn () => $this->unchanged($account)->update(['refresh_token' => ExternalAccount::sealed($next)]));
        }

        return false;
    }

    /** False where they signed in again meanwhile, or another request was first. */
    private function end(ExternalAccount $account, Provider $provider, string $reason, ?Session $session = null): bool
    {
        $ended = ReadOnlySite::skip(fn (): bool => DB::transaction(function () use ($account, $session): bool {
            $locked = Member::whereKey($account->member_id)->lockForUpdate()->first();
            if ($locked === null || $this->unchanged($account)->update(['refresh_token' => null, 'asked_at' => now(), 'stopped_at' => now()]) !== 1) {
                return false;
            }
            SessionRevocation::revokeStopped($locked, $session);

            return true;
        }, attempts: 3), false);
        if ($ended) {
            SecurityLog::event('external_account.stopped', ['member_id' => $account->member_id, 'provider' => $provider->key, 'reason' => $reason]);
        }

        return $ended;
    }

    /** @return Builder<ExternalAccount> the account while it holds the token it was read with */
    private function unchanged(ExternalAccount $account): Builder
    {
        $token = $account->getRawOriginal('refresh_token');

        return ExternalAccount::whereKey($account->getKey())
            ->when($token === null, static fn (Builder $none): Builder => $none->whereNull('refresh_token'), static fn (Builder $same): Builder => $same->where('refresh_token', $token))
            ->when($account->asked_at === null, static fn (Builder $new): Builder => $new->whereNull('asked_at'));
    }
}
