<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Events;

use App\Models\Member;
use App\Models\Todo;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** Somebody was put in charge of to-dos of a group by another member. */
final class PutInCharge implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    /** @param  non-empty-list<int>  $todoIds */
    private function __construct(
        public readonly Member $by,
        public readonly int $memberId,
        public readonly int $groupId,
        public readonly array $todoIds,
    ) {}

    /**
     * One for each member, however many to-dos they were given at once. Who took something on is told nothing.
     *
     * @param  list<Todo>  $todos  those whose assignee was just set, of one group
     */
    public static function tell(Member $by, int $groupId, array $todos): void
    {
        $given = [];
        foreach ($todos as $todo) {
            if ($todo->assignee_id !== null && (int) $todo->assignee_id !== (int) $by->getKey()) {
                $given[(int) $todo->assignee_id][] = (int) $todo->getKey();
            }
        }
        foreach ($given as $memberId => $ids) {
            event(new self($by, $memberId, $groupId, $ids));
        }
    }
}
