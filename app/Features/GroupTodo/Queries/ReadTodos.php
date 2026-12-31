<?php

declare(strict_types=1);

namespace App\Features\GroupTodo\Queries;

use App\Features\GroupTodo\TodoRules;
use App\Models\Member;
use App\Models\Todo;
use App\Models\TodoList;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** The caller has asked GroupTodoAccess about the group; what is a member's own is asked for by that member alone. */
final class ReadTodos
{
    /** Of what is done, the latest of each list. */
    public const DONE = 50;

    /** Of what nobody has taken on in all the groups of a member, the most urgent. */
    public const FREE = 20;

    /** Of the lists of all the groups of a member, the newest. */
    public const LISTS = 100;

    private const WITH = ['member.avatar.file', 'assignee.avatar.file', 'doneBy.avatar.file'];

    /** @return Collection<int, TodoList> each with its open to-dos in `todos`, its latest done ones in `latestDone` and `done_count` */
    public function lists(int $groupId): Collection
    {
        return TodoList::query()->where('group_id', $groupId)
            ->with([
                'todos' => fn (BuilderContract $todos) => self::ordered($todos->whereNull('done_at'))->with(self::WITH),
                'latestDone' => fn (BuilderContract $done) => $done->limit(self::DONE)->with(self::WITH),
            ])
            ->withCount(['todos as done_count' => fn (Builder $todos) => $todos->whereNotNull('done_at')])
            ->orderBy('id')
            ->get();
    }

    /** @return Collection<int, TodoList> of every group of the member, with no to-dos */
    public function listsOf(Member $member): Collection
    {
        return TodoList::query()->whereIn('group_id', $member->groupMemberships()->select('group_id'))
            ->with('group')->orderByDesc('id')->limit(self::LISTS)->get();
    }

    /**
     * What the group page names: the most urgent, and the plain lists with something left on them.
     *
     * @return array{todos: Collection<int, Todo>, plain: Collection<int, TodoList>} the to-dos with those just done
     */
    public function ahead(int $groupId, int $most): array
    {
        $lists = fn (bool $plain): Builder => TodoList::query()->where('group_id', $groupId)->where('is_plain', $plain)->select('id');
        $of = fn (): Builder => Todo::query()->whereIn('todo_list_id', $lists(false))->with([...self::WITH, 'list']);
        $open = self::ordered($of()->whereNull('done_at'))->limit($most)->get();

        return [
            'todos' => $open->concat(self::justDone($of())->get()),
            'plain' => TodoList::query()->whereKey($lists(true))
                ->withCount(['todos as open_count' => fn (Builder $todos) => $todos->whereNull('done_at')])
                ->whereHas('todos', fn (Builder $todos) => $todos->whereNull('done_at'))
                ->orderBy('id')->get(),
        ];
    }

    /**
     * Over every group of the member. What was done a moment ago is there too, for the page to leave it standing.
     *
     * @return array{assigned: Collection<int, Todo>, free: Collection<int, Todo>, own: Collection<int, Todo>, ownDone: Collection<int, Todo>, ownDoneCount: int}
     */
    public function mine(Member $member): array
    {
        $id = (int) $member->getKey();
        $of = fn (): Builder => Todo::query()
            ->whereIn('todo_list_id', TodoList::query()->where('is_plain', false)->whereIn('group_id', $member->groupMemberships()->select('group_id'))->select('id'))
            ->with([...self::WITH, 'list.group']);
        $own = fn (): Builder => Todo::query()->where('owner_id', $id)->with(self::WITH);

        return [
            'assigned' => self::ordered($of()->where('assignee_id', $id)->whereNull('done_at'))->limit(TodoRules::MOST_OPEN)->get()
                ->concat(self::justDone($of()->where('assignee_id', $id))->get()),
            'free' => self::ordered($of()->whereNull('assignee_id')->whereNull('done_at'))->limit(self::FREE)->get()
                ->concat(self::justDone($of()->whereNull('assignee_id'))->get()),
            'own' => self::ordered($own()->whereNull('done_at'))->get(),
            'ownDone' => $own()->whereNotNull('done_at')->orderByDesc('done_at')->orderByDesc('id')->limit(self::DONE)->get(),
            'ownDoneCount' => $own()->whereNotNull('done_at')->count(),
        ];
    }

    /**
     * The starred first. In each half the late ones, then by day, then what has none.
     *
     * @template T of BuilderContract
     *
     * @param  T  $todos
     * @return T
     */
    private static function ordered(BuilderContract $todos): BuilderContract
    {
        return $todos->orderByDesc('is_starred')->orderByRaw('case when due_date is null then 1 else 0 end')->orderBy('due_date')->orderBy('id');
    }

    /** @param  Builder<Todo>  $todos */
    private static function justDone(Builder $todos): Builder
    {
        return $todos->where('done_at', '>', now()->subHours(12))->orderByDesc('done_at')->orderByDesc('id')->limit(self::DONE);
    }
}
