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

    /** Of the lists of all the groups of a member, to choose from. */
    public const CHOICE = 1000;

    private const WITH = ['member.avatar.file', 'assignee.avatar.file', 'doneBy.avatar.file'];

    /** @return Collection<int, TodoList> each as one() reads it */
    public function lists(int $groupId): Collection
    {
        return self::whole(TodoList::query()->where('group_id', $groupId)->orderBy('position'));
    }

    /** With its open to-dos in `todos`, its latest done ones in `latestDone` and `done_count`. */
    public function one(TodoList $list): TodoList
    {
        return self::whole(TodoList::query()->whereKey($list->getKey()))->first() ?? $list->setRelations(['todos' => new Collection, 'latestDone' => new Collection]);
    }

    /**
     * @param  Builder<TodoList>  $lists
     * @return Collection<int, TodoList>
     */
    private static function whole(Builder $lists): Collection
    {
        return $lists
            ->with([
                'todos' => fn (BuilderContract $todos) => self::ordered($todos->whereNull('done_at'))->with(self::WITH),
                'latestDone' => fn (BuilderContract $done) => $done->limit(self::DONE)->with(self::WITH),
            ])
            ->withCount(['todos as done_count' => fn (Builder $todos) => $todos->whereNotNull('done_at')])
            ->orderBy('id')
            ->get()
            // A plain list does not show the days that some of its to-dos may keep, so nothing stands by them.
            ->each(static fn (TodoList $list) => $list->is_plain
                ? $list->setRelation('todos', $list->todos->sortBy([['is_starred', 'desc'], ['position', 'asc'], ['id', 'desc']])->values())
                : null);
    }

    /**
     * The lists there are to choose from, with how many are left on each in `open_count`: of one group, or of every group of the
     * member, group by group.
     *
     * @return Collection<int, TodoList>
     */
    public function choice(Member $member, ?int $groupId): Collection
    {
        return TodoList::query()
            ->when($groupId === null, fn (Builder $lists) => $lists->whereIn('group_id', $member->groupMemberships()->select('group_id')), fn (Builder $lists) => $lists->where('group_id', $groupId))
            ->with('group')
            ->withCount(['todos as open_count' => fn (Builder $todos) => $todos->whereNull('done_at')])
            ->orderBy('group_id')->orderBy('position')->orderBy('id')->limit(self::CHOICE)->get();
    }

    /** What is in this member's charge and still to be done, with their own. */
    public function leftToDo(Member $member): int
    {
        return self::ofGroups($member)->where('assignee_id', $member->getKey())->whereNull('done_at')->count()
            + Todo::query()->where('owner_id', $member->getKey())->whereNull('done_at')->count();
    }

    /**
     * Changes when anything does that the page shows of the lists to choose from and of the one that is open. An open page asks
     * for it again and again, so it reads no more than that.
     *
     * @param  TodoList|null  $list  null for what the member has to do, or, in a group, where there is no list
     */
    public function mark(Member $member, ?int $groupId, ?TodoList $list): string
    {
        $shown = match (true) {
            $list !== null => Todo::query()->where('todo_list_id', $list->getKey()),
            $groupId !== null => null,
            default => Todo::query()->where(fn (Builder $either) => $either->where('owner_id', $member->getKey())
                ->orWhere(fn (Builder $assigned) => $assigned->where('assignee_id', $member->getKey())->whereIn('todo_list_id', self::listsWithPeople($member)))),
        };

        return md5((string) json_encode([
            $this->choice($member, $groupId)->map(static fn (TodoList $one): array => [$one->getKey(), $one->name, $one->is_plain, $one->getAttribute('open_count')]),
            $groupId === null ? $this->leftToDo($member) : null,
            $shown === null ? null : (clone $shown)->whereNull('done_at')->orderBy('id')->toBase()->get(['id', 'title', 'note', 'due_date', 'is_starred', 'position', 'assignee_id']),
            $shown === null ? null : (clone $shown)->whereNotNull('done_at')->count(),
            $shown === null ? null : (clone $shown)->whereNotNull('done_at')->orderByDesc('done_at')->orderByDesc('id')->limit(self::DONE)->toBase()
                ->get(['id', 'title', 'note', 'due_date', 'is_starred', 'assignee_id', 'done_at']),
        ]));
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
                ->orderBy('position')->orderBy('id')->get(),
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
        $of = fn (): Builder => self::ofGroups($member)->with([...self::WITH, 'list.group']);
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

    /** @return Builder<Todo> on the lists that have people, of every group of the member */
    private static function ofGroups(Member $member): Builder
    {
        return Todo::query()->whereIn('todo_list_id', self::listsWithPeople($member));
    }

    /** @return Builder<TodoList> */
    private static function listsWithPeople(Member $member): Builder
    {
        return TodoList::query()->where('is_plain', false)->whereIn('group_id', $member->groupMemberships()->select('group_id'))->select('id');
    }

    /**
     * The starred first. In each half the late ones, then by day, then what has none. Where that says nothing, in the order they
     * were put in, with what was added since above them, the newest first.
     *
     * @template T of BuilderContract
     *
     * @param  T  $todos
     * @return T
     */
    private static function ordered(BuilderContract $todos): BuilderContract
    {
        return $todos->orderByDesc('is_starred')->orderByRaw('case when due_date is null then 1 else 0 end')->orderBy('due_date')->orderBy('position')->orderByDesc('id');
    }

    /** @param  Builder<Todo>  $todos */
    private static function justDone(Builder $todos): Builder
    {
        return $todos->where('done_at', '>', now()->subHours(12))->orderByDesc('done_at')->orderByDesc('id')->limit(self::DONE);
    }
}
