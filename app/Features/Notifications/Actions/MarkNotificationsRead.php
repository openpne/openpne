<?php

declare(strict_types=1);

namespace App\Features\Notifications\Actions;

use App\Features\Notifications\Queries\VisibleNotifications;
use App\Models\Member;
use App\Support\ReadOnlySite;
use Illuminate\Database\DetectsConcurrencyErrors;
use Throwable;

class MarkNotificationsRead
{
    use DetectsConcurrencyErrors;

    /**
     * @param  list<string>|null  $ids  null for all of them; one that is not the member's, or not shown, is passed over
     * @param  list<class-string>  $without  kinds of row left alone besides those of a unit switched off
     */
    public function __invoke(Member $member, ?array $ids = null, array $without = []): void
    {
        // InnoDB can roll this statement back when a reaction row is replaced under it
        // (docs/internals/notifications.md, "Reaction rows").
        retry(3, function () use ($member, $ids, $without): void {
            $unread = VisibleNotifications::apply($member->unreadNotifications(), $without);
            if ($ids !== null) {
                $unread->whereKey($ids);
            }
            ReadOnlySite::skip(fn () => $unread->update(['read_at' => now()]));
        }, when: fn (Throwable $e): bool => $this->causedByConcurrencyError($e));
    }
}
