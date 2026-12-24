<?php

declare(strict_types=1);

namespace App\Features\Member;

use App\Models\Member;
use Illuminate\Support\Collection;

/**
 * Every caller takes these locks first and the target member's row after.
 * On InnoDB a write to the index can still deadlock with another writer on these gaps, so the action's transaction retries, which Laravel does only for the outermost one (docs/internals/administrators.md, "Locks").
 */
final class AdministratorLock
{
    /**
     * Call it inside the transaction that writes the role.
     *
     * @return Collection<int, int> the administrators' ids, read with a locking read
     */
    public static function hold(): Collection
    {
        // The index is named because MySQL and MariaDB otherwise walk every member on a small site, or on
        // one whose deleted rows are not yet purged, and lock them all.
        return Member::query()
            ->forceIndex('members_admin_granted_at_index')
            ->whereNotNull('admin_granted_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id);
    }
}
