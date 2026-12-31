<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Actions;

use App\Features\GroupTodo\GroupTodoAccess;
use App\Features\GroupTodo\TodoRules;
use App\Models\Group;
use App\Models\Member;
use App\Models\Todo;
use App\Models\TodoList;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The order that a group, or a member for their own, has given. What is not named, as one that is done or was added
 * meanwhile, keeps its place among the rest, and what is named and not there is passed over. Of two orders at once the later stands.
 */
class PutTodosInOrder
{
    /** @param  list<int>  $ids */
    public function lists(Member $actor, Group $group, array $ids): void
    {
        if (! GroupTodoAccess::canUse($group, $actor)) {
            throw new AuthorizationException;
        }
        DB::transaction(function () use ($actor, $group, $ids): void {
            TodoRules::holdGroup((int) $group->getKey(), $actor);
            self::put(TodoList::query()->where('group_id', $group->getKey()), $ids, newestFirst: false);
        }, attempts: 3);
    }

    /**
     * @param  TodoList|null  $list  null for the member's own
     * @param  list<int>  $ids
     */
    public function __invoke(Member $actor, ?TodoList $list, array $ids): void
    {
        if (! ($list === null ? GroupTodoAccess::canKeepOwn($actor) : GroupTodoAccess::canUse($list->group, $actor))) {
            throw new AuthorizationException;
        }
        DB::transaction(function () use ($actor, $list, $ids): void {
            if ($list !== null) {
                TodoRules::holdGroup((int) $list->group_id, $actor);
            }
            self::put($list === null ? Todo::query()->where('owner_id', $actor->getKey()) : Todo::query()->where('todo_list_id', $list->getKey()), $ids, newestFirst: true);
        }, attempts: 3);
    }

    /**
     * The places that those named have now are given to them in the new order.
     *
     * @param  list<int>  $ids
     * @param  bool  $newestFirst  how those stand that nobody has placed, as they are read
     */
    private static function put(Builder $of, array $ids, bool $newestFirst): void
    {
        // Taken in one order, or two members at once would wait for each other.
        $all = (clone $of)->orderBy('id')->lockForUpdate()->toBase()->get(['id', 'position'])
            ->map(static fn (object $one): array => ['id' => (int) $one->id, 'position' => (int) $one->position])
            ->sortBy([['position', 'asc'], ['id', $newestFirst ? 'desc' : 'asc']])->values()->all();
        $there = array_flip(array_column($all, 'id'));
        $named = array_values(array_filter($ids, static fn (int $id): bool => isset($there[$id])));
        $isNamed = array_flip($named);
        if ($named === []) {
            return;
        }
        $positions = array_column($all, 'position');
        // Two at one place would go by their age and not by this order, and at 0 the next new one would stand above.
        $places = $positions[0] > 0 && count(array_unique($positions)) === count($positions) ? $positions : range(1, count($positions));

        $moved = [];
        foreach ($all as $at => $one) {
            $id = isset($isNamed[$one['id']]) ? array_shift($named) : $one['id'];
            if ($all[$there[$id]]['position'] !== $places[$at]) {
                $moved[$id] = $places[$at];
            }
        }
        foreach (array_chunk($moved, 200, true) as $some) {
            $cases = implode(' ', array_map(static fn (int $id, int $place): string => "when {$id} then {$place}", array_keys($some), $some));
            (clone $of)->whereKey(array_keys($some))->toBase()->update(['position' => DB::raw("case id {$cases} end")]);
        }
    }
}
