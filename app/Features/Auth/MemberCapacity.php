<?php

declare(strict_types=1);

namespace App\Features\Auth;

use App\Models\Member;
use App\Models\RegistrationToken;
use App\Services\SnsSettingService;
use App\Support\CapacityLock;
use App\Support\SnsSettingKey;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Seats are members who are not AI accounts plus the registration links still live, so an invitation
 * holds its seat until it is used, revoked or expires (docs/internals/capacity.md, "Member capacity").
 */
final class MemberCapacity
{
    public const LOW_WATER = 5;

    public function __construct(private readonly SnsSettingService $settings) {}

    public function limit(): ?int
    {
        $limit = $this->settings->get(SnsSettingKey::MemberCapacity);

        return $limit === null ? null : (int) $limit;
    }

    public function members(): int
    {
        return Member::query()->whereNull('owner_member_id')->count();
    }

    public function pending(): int
    {
        return $this->liveLinks()->count();
    }

    private function liveLinks(): Builder
    {
        return RegistrationToken::query()->live();
    }

    public function remaining(): ?int
    {
        $limit = $this->limit();

        return $limit === null ? null : max(0, $limit - $this->members() - $this->pending());
    }

    /** Whether a new registration link may be issued. */
    public function isFull(): bool
    {
        return $this->remaining() === 0;
    }

    /**
     * Whether a live link may complete: its own seat is already in pending(), so only members count.
     * Counting the invitee's own link here too would refuse the last seat to its holder.
     */
    public function isFullForCompletion(): bool
    {
        $limit = $this->limit();

        return $limit !== null && $this->members() >= $limit;
    }

    public function state(): CapacityState
    {
        $limit = $this->limit();
        if ($limit === null) {
            return CapacityState::Unlimited;
        }

        $members = $this->members();
        $taken = $members + $this->pending();

        return match (true) {
            $members > $limit => CapacityState::Over,
            $taken >= $limit => CapacityState::Full,
            $limit - $taken <= self::LOW_WATER => CapacityState::Low,
            default => CapacityState::Ok,
        };
    }

    /**
     * Issues a link under the lock; a live link $email already holds is its own seat, so re-mailing
     * it is never refused.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     *
     * @throws MemberCapacityReached
     */
    public function reserveToken(string $email, Closure $write): mixed
    {
        return CapacityLock::hold(SnsSettingKey::MemberCapacity, function (?int $limit) use ($email, $write): mixed {
            if ($limit !== null && $this->members() + $this->pending() >= $limit && ! $this->liveLinks()->where('email', $email)->exists()) {
                throw new MemberCapacityReached;
            }

            return $write();
        });
    }

    /**
     * Creates a member under the lock, who holds a seat already by the registration link they came with.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     *
     * @throws MemberCapacityReached
     */
    public function reserveMember(Closure $write): mixed
    {
        return CapacityLock::hold(SnsSettingKey::MemberCapacity, function (?int $limit) use ($write): mixed {
            if ($limit !== null && $this->members() >= $limit) {
                throw new MemberCapacityReached;
            }

            return $write();
        });
    }

    /**
     * The same for one who came without a registration link of their own, so the seats of those who hold one are not theirs.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     *
     * @throws MemberCapacityReached
     */
    public function reserveUninvited(Closure $write): mixed
    {
        return CapacityLock::hold(SnsSettingKey::MemberCapacity, function (?int $limit) use ($write): mixed {
            if ($limit !== null && $this->members() + $this->pending() >= $limit) {
                throw new MemberCapacityReached;
            }

            return $write();
        });
    }
}
