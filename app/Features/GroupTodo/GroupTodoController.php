<?php

declare(strict_types=1);

namespace App\Features\GroupTodo;

use App\Features\Group\GroupPlace;
use App\Features\Group\Serializers\GroupSerializer;
use App\Features\GroupTalk\GroupTalkPermissions;
use App\Features\GroupTalk\Queries\GroupTalkMessages;
use App\Features\GroupTalk\Queries\ReplyReferences;
use App\Features\GroupTalk\Serializers\GroupMessageSerializer;
use App\Features\GroupTodo\Actions\AddMessageToTodos;
use App\Features\GroupTodo\Actions\CreateTodo;
use App\Features\GroupTodo\Actions\DeleteTodo;
use App\Features\GroupTodo\Actions\DeleteTodoList;
use App\Features\GroupTodo\Actions\ImportTodos;
use App\Features\GroupTodo\Actions\MarkTodoDone;
use App\Features\GroupTodo\Actions\PutTodosInOrder;
use App\Features\GroupTodo\Actions\SaveTodoList;
use App\Features\GroupTodo\Actions\TakeTodo;
use App\Features\GroupTodo\Actions\UpdateTodo;
use App\Features\GroupTodo\Data\TodoData;
use App\Features\GroupTodo\Queries\AssignablePeople;
use App\Features\GroupTodo\Queries\ReadTodos;
use App\Features\GroupTodo\Serializers\TodoSerializer;
use App\Features\Notifications\ConsumeNotificationRows;
use App\Features\Notifications\NotificationTarget;
use App\Http\Controllers\Controller;
use App\Http\Requests\GroupTodo\ImportTodosRequest;
use App\Http\Requests\GroupTodo\TodoListRequest;
use App\Http\Requests\GroupTodo\TodoOrderRequest;
use App\Http\Requests\GroupTodo\TodoRequest;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Models\Todo;
use App\Models\TodoList;
use App\Support\CookiePrefix;
use App\Support\SameOriginReferer;
use App\Support\SentOnce;
use App\Support\SurfaceResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The to-dos of a group, and what a member has to do in all of theirs. Modern only, as OpenPNE 3 had none. */
class GroupTodoController extends Controller
{
    /** The cookie with the list this browser had open last. */
    private const LAST = 'openpne-todo-list';

    /** What it says for what the member has to do, in place of the number of a list. */
    private const OWN = 'own';

    private const LAST_KEPT_DAYS = 180;

    public function __construct(private readonly ReadTodos $todos) {}

    public function mine(Request $request, ConsumeNotificationRows $feedRows): Response
    {
        $viewer = $this->viewer();
        $list = $this->opened($request, $viewer, null);
        // Read before what it stands for, so that a change between the two is seen as one.
        $mark = $this->todos->mark($viewer, null, $list);
        $mine = $list === null ? $this->todos->mine($viewer) : null;
        if ($mine !== null) {
            $feedRows->markTargetsRead((int) $viewer->getKey(), ...array_map(NotificationTarget::todos(...), $mine['assigned']->map(static fn (Todo $todo): int => (int) $todo->list->group_id)->unique()->values()->all()));
        } else {
            $feedRows->markTargetsRead((int) $viewer->getKey(), NotificationTarget::todos((int) $list->group_id));
        }

        return self::render($list === null ? route('group.todo.own', absolute: false) : route('group.todo.list', $list, false), $list, 'group/todo/mine', [
            'lists' => TodoSerializer::choice($this->todos->choice($viewer, null)),
            'list' => $mine === null ? TodoSerializer::list($this->todos->one($list), $list->group) : null,
            'mine' => $mine === null ? null : [
                'todos' => TodoSerializer::todos($mine['assigned']->concat($mine['own'])->concat($mine['ownDone'])),
                'doneCount' => $mine['ownDoneCount'] + $mine['assigned']->whereNotNull('done_at')->count(),
            ],
            'mineLeft' => $this->todos->leftToDo($viewer),
            'groups' => Group::query()->whereIn('id', $viewer->groupMemberships()->select('group_id'))->orderBy('id')->get(['id', 'name'])
                ->map(static fn (Group $group): array => ['id' => $group->getKey(), 'name' => $group->name]),
            'mark' => $mark,
        ]);
    }

    public function show(Request $request, Group $group, ConsumeNotificationRows $feedRows): Response|RedirectResponse
    {
        $viewer = $this->viewer();
        abort_unless(GroupTodoAccess::canUse($group, $viewer), 404);
        if (SurfaceResolver::resolve($request, 'group') === SurfaceResolver::CLASSIC) {
            return redirect()->route('group.show', $group);
        }

        $feedRows->markTargetsRead((int) $viewer->getKey(), NotificationTarget::todos((int) $group->getKey()));
        $list = $this->opened($request, $viewer, $group);
        $mark = $this->todos->mark($viewer, (int) $group->getKey(), $list);

        return self::render($list === null ? route('group.todo.show', $group, false) : route('group.todo.show.list', [$group, $list], false), $list, 'group/todo/index', [
            'group' => GroupSerializer::summary($group),
            'lists' => TodoSerializer::choice($this->todos->choice($viewer, (int) $group->getKey())),
            'list' => $list === null ? null : TodoSerializer::list($this->todos->one($list), $group),
            'mark' => $mark,
            'openSections' => GroupPlace::openSections($group, $viewer),
        ]);
    }

    /**
     * Whatever address led to it, the page has that of the list on it, or a tick or a look for changes would open the one that this
     * browser has had open since, or that another member has put first. An address of its own for each, with no query to tell
     * them apart, also has Inertia drop an answer that comes after another list was opened.
     *
     * @param  array<string, mixed>  $props
     */
    private static function render(string $address, ?TodoList $list, string $component, array $props): Response
    {
        // A group with no list yet leaves it as it was.
        if ($list !== null || $component === 'group/todo/mine') {
            Cookie::queue(CookiePrefix::apply(self::LAST), $list === null ? self::OWN : (string) $list->getKey(), self::LAST_KEPT_DAYS * 24 * 60);
        }
        $named = request()->query('todo');
        Inertia::resolveUrlUsing(static fn (): string => $address.(is_string($named) && ctype_digit($named) ? "#todo-{$named}" : ''));
        $page = Inertia::render($component, $props);
        Inertia::resolveUrlUsing(null);

        return $page;
    }

    /** What an open page asks for, to read itself again only once something has changed. */
    public function mark(Request $request): JsonResponse
    {
        $viewer = $this->viewer();
        $asked = $request->validate(['group' => ['nullable', 'integer', 'min:1'], 'list' => ['nullable', 'integer', 'min:1']]);
        $group = isset($asked['group']) ? Group::query()->find((int) $asked['group']) : null;
        $list = isset($asked['list']) ? self::usableList((int) $asked['list'], $viewer) : null;
        abort_if(isset($asked['group']) && ($group === null || ! GroupTodoAccess::canUse($group, $viewer)), 404);

        return response()->json([
            // Of a list that is gone, none: the page that shows it is to be read again.
            'mark' => isset($asked['list']) && $list === null ? null : $this->todos->mark($viewer, $group === null ? null : (int) $group->getKey(), $list),
        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * The list a page opens on: the one a link names, or the one that a to-do it names is on, else the last one this browser had
     * open. On the page of no group that may also be what the member has to do, said by null, which a group's has only without a list.
     */
    private function opened(Request $request, Member $viewer, ?Group $group): ?TodoList
    {
        $ofPage = static fn (?TodoList $list): ?TodoList => $list !== null && ($group === null || (int) $list->group_id === (int) $group->getKey()) ? $list : null;
        $id = static fn (mixed $sent): int => is_string($sent) && preg_match('/^[1-9]\d{0,17}$/D', $sent) === 1 ? (int) $sent : 0;

        if ($id($request->query('todo')) > 0) {
            $todo = self::usable($id($request->query('todo')), $viewer);
            if ($todo !== null && ($group === null || $ofPage($todo->list) !== null)) {
                return $todo->list;
            }
        }
        if ($request->routeIs('group.todo.own')) {
            return null;
        }

        return $ofPage(self::usableList($id($request->route('list')), $viewer))
            ?? $ofPage(self::usableList($id($request->cookie(CookiePrefix::apply(self::LAST))), $viewer))
            ?? $group?->todoLists()->orderBy('position')->orderBy('id')->first()?->setRelation('group', $group);
    }

    private static function usableList(int $id, Member $member): ?TodoList
    {
        $list = $id > 0 ? TodoList::query()->with('group')->find($id) : null;

        return $list !== null && GroupTodoAccess::canUse($list->group, $member) ? $list : null;
    }

    /** For the form, which asks once somebody writes in it: a group may have thousands of members. */
    public function people(Request $request, Group $group, AssignablePeople $people): JsonResponse
    {
        $viewer = $this->viewer();
        abort_unless(GroupTodoAccess::canUse($group, $viewer), 404);
        $name = $request->query('q');
        $found = $people($group, $viewer, is_string($name) ? Str::trim(mb_substr($name, 0, 100)) : '');

        return response()->json([
            'people' => $found->take(AssignablePeople::MOST)->map(static fn (Member $one): array => ['id' => $one->getKey(), 'name' => $one->name, 'isAi' => $one->isAiAccount()])->values(),
            'more' => $found->count() > AssignablePeople::MOST,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(TodoRequest $request, Group $group, CreateTodo $create, SentOnce $once): RedirectResponse
    {
        $data = $request->todo();
        $list = $group->todoLists()->find($data->listId);
        if ($list === null) {
            // The list is gone from the page this leads to, and the field with it.
            return $this->toWhereItWasSentFrom($request, $group)->with('error', $gone = __('Someone has deleted this list.'))->withErrors(['title' => $gone]);
        }
        $once->write($request, Todo::class, fn (): Todo => $create($this->viewer(), $list->setRelation('group', $group), $data), fn (Todo $made): bool => $made->done_at === null);

        return $this->toWhereItWasSentFrom($request, $group);
    }

    /** Answered as an edit of the message is, for the talk to draw it again where it stands. */
    public function storeFromMessage(TodoRequest $request, Group $group, int $message, AddMessageToTodos $add, ReplyReferences $replies): JsonResponse
    {
        $viewer = $this->viewer();
        abort_unless(GroupPlace::openSections($group, $viewer)['talk'], 404);
        $found = GroupMessage::query()->whereBelongsTo($group)->find($message);
        $found = ($found === null ? null : $add($viewer, $found->setRelation('group', $group), $request->todo()))
            ?? throw ValidationException::withMessages(['title' => __('Someone has deleted this message.')]);
        $found->load(GroupTalkMessages::WITH);

        return response()->json([
            // The row keeps the chips it was drawn with.
            'message' => GroupMessageSerializer::message($found, GroupTalkPermissions::for($group, $viewer), [], $replies->of($group, $found)),
            'version' => (int) $found->reactions_version,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function storeOwn(TodoRequest $request, CreateTodo $create, SentOnce $once): RedirectResponse
    {
        $once->write($request, Todo::class, fn (): Todo => $create($this->viewer(), null, $request->todo()), fn (Todo $made): bool => $made->done_at === null);

        return $this->toWhereItWasSentFrom($request);
    }

    public function import(ImportTodosRequest $request, Group $group, ImportTodos $import, SentOnce $once): RedirectResponse
    {
        $viewer = $this->viewer();
        $first = $once->write($request, Todo::class, function () use ($request, $group, $import, $viewer): Todo {
            if ($request->validated('list') === null) {
                return $import->intoNewList($viewer, $group, $request->validated('name'), $request->todos())[0];
            }
            $list = $group->todoLists()->find($request->validated('list'))
                ?? throw ValidationException::withMessages(['list' => __('Someone has deleted this list.')]);

            return $import($viewer, $list->setRelation('group', $group), $request->todos())[0];
        });

        return $this->toList($request, $first->list)->with('status', self::imported(count($request->todos())));
    }

    public function importOwn(ImportTodosRequest $request, ImportTodos $import, SentOnce $once): RedirectResponse
    {
        $once->write($request, Todo::class, fn (): Todo => $import($this->viewer(), null, $request->todos())[0]);

        return $this->toWhereItWasSentFrom($request)->with('status', self::imported(count($request->todos())));
    }

    private static function imported(int $count): string
    {
        return $count === 1 ? __('1 to-do added') : __(':count to-dos added', ['count' => $count]);
    }

    public function update(TodoRequest $request, UpdateTodo $update): RedirectResponse
    {
        if ($update($this->viewer(), $request->target(), $request->over(...)) === null) {
            throw ValidationException::withMessages(['title' => __('This to-do has been deleted.')]);
        }

        return $this->toWhereItWasSentFrom($request);
    }

    public function done(Request $request, int $todo, MarkTodoDone $mark): RedirectResponse
    {
        $done = $request->boolean('done');
        $found = self::usable($todo, $this->viewer());
        $back = $this->toWhereItWasSentFrom($request);
        try {
            return $found !== null && $mark($this->viewer(), $found, $done) !== null ? $back : $back->with('error', __('This to-do has been deleted.'));
        } catch (ValidationException $refused) {
            // A tick has no field to stand under.
            return $back->with('error', $refused->getMessage());
        }
    }

    public function take(Request $request, int $todo, TakeTodo $take): RedirectResponse
    {
        $viewer = $this->viewer();
        $found = self::usable($todo, $viewer);
        $back = $this->toWhereItWasSentFrom($request);
        $now = $found?->list === null ? null : $take($viewer, $found);

        return match (true) {
            $now === null => $back->with('error', __('This to-do has been deleted.')),
            (int) $now->assignee_id !== (int) $viewer->getKey() => $back->with('error', __('Someone else has just taken this on.')),
            default => $back,
        };
    }

    /** The state is said and not turned round, as a tick's is. */
    public function star(Request $request, int $todo, UpdateTodo $update): RedirectResponse
    {
        $starred = $request->boolean('starred');
        $found = self::usable($todo, $this->viewer());
        $now = $found === null ? null : $update($this->viewer(), $found, static fn (Todo $now): TodoData => TodoInput::over($now, ['starred' => $starred]));
        $back = $this->toWhereItWasSentFrom($request);

        return $now === null ? $back->with('error', __('This to-do has been deleted.')) : $back;
    }

    /** One already gone is what was asked for: a second press, or another member's, is no error. */
    public function delete(Request $request, int $todo, DeleteTodo $delete): RedirectResponse
    {
        $found = self::usable($todo, $this->viewer());
        if ($found !== null) {
            $delete($this->viewer(), $found);
        }

        return $this->toWhereItWasSentFrom($request);
    }

    /** For the talk, which asks once somebody makes a to-do there. */
    public function lists(Group $group): JsonResponse
    {
        abort_unless(GroupTodoAccess::canUse($group, $this->viewer()), 404);

        return response()->json([
            'lists' => $group->todoLists()->orderBy('position')->orderBy('id')->get()->map(static fn (TodoList $list): array => ['id' => $list->getKey(), 'name' => $list->name, 'plain' => $list->is_plain]),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function storeList(TodoListRequest $request, Group $group, SaveTodoList $save, SentOnce $once): RedirectResponse
    {
        return $this->toList($request, $once->write($request, TodoList::class, fn (): TodoList => $save($this->viewer(), $group, null, $request->validated('name'), $request->boolean('plain'))));
    }

    public function updateList(TodoListRequest $request, Group $group, int $list, SaveTodoList $save): RedirectResponse
    {
        $found = $group->todoLists()->find($list)
            ?? throw ValidationException::withMessages(['name' => __('Someone has deleted this list.')]);
        $save($this->viewer(), $group, $found, $request->validated('name'), $request->has('plain') ? $request->boolean('plain') : null);

        return $this->toWhereItWasSentFrom($request, $group);
    }

    public function deleteList(Request $request, Group $group, int $list, DeleteTodoList $delete): RedirectResponse
    {
        abort_unless(GroupTodoAccess::canUse($group, $this->viewer()), 404);
        $found = $group->todoLists()->find($list);
        if ($found !== null) {
            $delete($this->viewer(), $found->setRelation('group', $group));
        }

        return $this->toWhereItWasSentFrom($request, $group);
    }

    public function orderLists(TodoOrderRequest $request, Group $group, PutTodosInOrder $put): RedirectResponse
    {
        $put->lists($this->viewer(), $group, $request->ids());

        return $this->toWhereItWasSentFrom($request, $group);
    }

    public function order(TodoOrderRequest $request, Group $group, int $list, PutTodosInOrder $put): RedirectResponse
    {
        $found = $group->todoLists()->find($list);
        $back = $this->toWhereItWasSentFrom($request, $group);
        if ($found === null) {
            return $back->with('error', __('Someone has deleted this list.'));
        }
        $put($this->viewer(), $found->setRelation('group', $group), $request->ids());

        return $back;
    }

    public function orderOwn(TodoOrderRequest $request, PutTodosInOrder $put): RedirectResponse
    {
        $put($this->viewer(), null, $request->ids());

        return $this->toWhereItWasSentFrom($request);
    }

    /** One that is not the member's to use answers as one that is not there. */
    public static function usable(int $id, Member $member): ?Todo
    {
        $todo = Todo::query()->with('list.group')->find($id);

        return $todo !== null && GroupTodoAccess::canUseTodo($todo, $member) ? $todo : null;
    }

    /** On the page it was sent from, which may be the group's or the member's own, opened on the list that was made. */
    private function toList(Request $request, TodoList $list): RedirectResponse
    {
        $ofGroup = str_starts_with(SameOriginReferer::or($request, ''), route('group.show', $list->group_id).'/');

        return redirect($ofGroup ? route('group.todo.show.list', [$list->group_id, $list]) : route('group.todo.list', $list), 303);
    }

    private function toWhereItWasSentFrom(Request $request, ?Group $group = null): RedirectResponse
    {
        return redirect(SameOriginReferer::or($request, $group === null ? route('group.todo.mine') : route('group.todo.show', $group)), 303);
    }
}
