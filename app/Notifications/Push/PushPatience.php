<?php

declare(strict_types=1);

namespace App\Notifications\Push;

use App\Models\Member;
use App\Outbound\WaitAllowance;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use NotificationChannels\WebPush\PushSubscription;

/**
 * Which of a member's devices a push is sent to, going by how long their push services took before
 * (docs/internals/outbound-http.md, "Time spent on slow servers").
 */
final class PushPatience
{
    /** For how long a device whose service kept the site waiting for no answer is passed over. */
    private const REST_SECONDS = 600;

    /** From here on an answer counts as slow, and at its full time. */
    private const SLOW_SECONDS = 1.0;

    /** The least share of its time a quicker answer counts at; without the discount a lively talk on several devices would run out. */
    private const FAST_WEIGHT = 0.25;

    /** The one time in a row a service may fail to answer before its device rests: a network fails for a moment too. */
    private const FORGIVEN = 1;

    /** How often in a row a push service may fail to answer, whoever it is asked for, before it rests as a whole. */
    private const SERVICE_FORGIVEN = 5;

    private const SERVICE_REST_SECONDS = 120;

    private float $took = 0.0;

    /** @var array<array-key, int> device id => how often in a row its service gave no answer, as last read */
    private array $silent = [];

    /**
     * @param  Collection<array-key, PushSubscription>  $devices
     * @return Collection<array-key, PushSubscription>
     */
    public function reachable(Member $member, Collection $devices): Collection
    {
        if (WaitAllowance::pushesTo((int) $member->getKey())->isSpent()) {
            return $devices->take(0);
        }

        $this->silent = [];
        $isRetrying = false;

        return $devices->reject(function (PushSubscription $device) use (&$isRetrying): bool {
            if (self::count(self::serviceKey($device)) >= self::SERVICE_FORGIVEN) {
                return true;
            }

            $silent = $this->silent[$device->getKey()] = self::count(self::silenceKey($device));
            if ($silent === 0) {
                return false;
            }

            // One a push, or a member with many silent devices would hold up the queue twice as long.
            $passedOver = $silent > self::FORGIVEN || $isRetrying;
            $isRetrying = $isRetrying || ! $passedOver;

            return $passedOver;
        });
    }

    /** Told by the transport, which knows the time but not the device; settle() follows for each request. */
    public function transferred(float $seconds): void
    {
        $this->took += $seconds;
    }

    public function settle(PushSubscription $device, bool $answered): void
    {
        $took = $this->took;
        $this->took = 0.0;

        $isSlow = $took >= self::SLOW_SECONDS;
        WaitAllowance::pushesTo((int) $device->subscribable_id)->spend($took * max(self::FAST_WEIGHT, min(1.0, $took / self::SLOW_SECONDS)));

        $silent = $this->silent[$device->getKey()] ?? 0;
        // A connection refused at once cost nothing, so it counts neither way.
        if (! $answered && $isSlow) {
            Cache::put(self::silenceKey($device), $silent + 1, self::REST_SECONDS);
            Cache::put(self::serviceKey($device), self::count(self::serviceKey($device)) + 1, self::SERVICE_REST_SECONDS);
        } elseif ($answered) {
            if ($silent > 0) {
                Cache::forget(self::silenceKey($device));
            }
            if (self::count(self::serviceKey($device)) > 0) {
                Cache::forget(self::serviceKey($device));
            }
        }
    }

    private static function count(string $key): int
    {
        return (int) rescue(static fn () => Cache::get($key, 0), 0);
    }

    private static function silenceKey(PushSubscription $device): string
    {
        return 'push-silence|'.$device->getKey();
    }

    /** By a hash: the host is the member's to choose, and a cache may refuse a long key. */
    private static function serviceKey(PushSubscription $device): string
    {
        return 'push-silence-of|'.sha1(strtolower((string) parse_url((string) $device->endpoint, PHP_URL_HOST)));
    }
}
