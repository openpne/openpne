<?php

declare(strict_types=1);

namespace App\Outbound;

use Illuminate\Support\Facades\RateLimiter;

/**
 * How long the queue may spend, in a stretch of time, on servers whose address a member chose. One
 * process often sends everything a site has to send, so without an end to it slow servers would hold up
 * the mails as well (docs/internals/outbound-http.md, "Time spent on slow servers"). A cache that fails
 * is reported and holds up nothing: the work itself matters more than its count.
 */
final readonly class WaitAllowance
{
    /** A quicker answer is no slow one: many links to one quick site must not run out. */
    private const float SLOW_SECONDS = 3.0;

    private function __construct(private string $key, private int $seconds, private int $per) {}

    /** Whether the mails wait behind the link cards: without a worker those have a process of their own (StoredDeliveries). */
    public static function holdsUpMails(): bool
    {
        $connection = config('queue.connections.'.config('queue.default'));
        if (($connection['driver'] ?? null) === 'failover') {
            $connection = config('queue.connections.'.($connection['connections'][0] ?? ''));
        }

        return in_array($connection['driver'] ?? null, ['database', 'redis', 'beanstalkd', 'sqs'], true);
    }

    /** For every link card of the site together: a URL is one card whoever writes it, so there is no member to count by. */
    public static function linkCards(): self
    {
        return new self('wait|link-cards', seconds: 100, per: 300);
    }

    /** For the slow answers of the host this URL names, so that a server that is down puts off its own cards and no others. */
    public static function linkCardsOf(string $url): self
    {
        return new self('wait|link-cards|'.sha1(strtolower((string) parse_url($url, PHP_URL_HOST))), seconds: 40, per: 300);
    }

    /** For the pushes to one member, all devices together. */
    public static function pushesTo(int $memberId): self
    {
        return new self('wait|push|'.$memberId, seconds: 60, per: 600);
    }

    /** For the calls to the receivers of one member's AI accounts together. */
    public static function callsFor(int $ownerId): self
    {
        return new self('wait|ai-calls|'.$ownerId, seconds: 60, per: 600);
    }

    public function isSpent(): bool
    {
        return (bool) rescue(fn (): bool => RateLimiter::tooManyAttempts($this->key, $this->seconds * 1000), false);
    }

    /** How long until the time counts from nothing again. */
    public function secondsUntilRenewed(): int
    {
        return (int) rescue(fn (): int => max(0, min($this->per, RateLimiter::availableIn($this->key))), 0);
    }

    public function spendIfSlow(float $seconds): void
    {
        if ($seconds >= self::SLOW_SECONDS) {
            $this->spend($seconds);
        }
    }

    public function spend(float $seconds): void
    {
        rescue(fn () => RateLimiter::increment($this->key, $this->per, max(1, (int) round($seconds * 1000))));
    }
}
