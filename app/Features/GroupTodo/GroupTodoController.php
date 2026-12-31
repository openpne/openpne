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
use App\Http\Requests\GroupTodo\TodoRequest;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Models\Todo;
use App\Models\TodoList;
use App\Support\SameOriginReferer;
use App\Support\SurfaceResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The to-dos of a group, and what a member has to do in all of theirs. Modern only, as OpenPNE 3 had none. */
class GroupTodoController extends Controller
{
    public function __construct(private readonly ReadTodos $todos) {}

    public function mine(ConsumeNotificationRows $feedRows): Response
    {
        $viewer = $this->viewer();
        $mine = $this->todos->mine($viewer);
        $feedRows->markTargetsRead((int) $viewer->getKey(), ...array_map(NotificationTarget::todos(...), $mine['assigned']->map(static fn (Todo $todo): int => (int) $todo->list->group_id)->unique()->values()->all()));

        return Inertia::render('group/todo/mine', [
            'assigned' => TodoSerializer::todos($mine['assigned']),
            'free' => TodoSerializer::todos($mine['free']),
            'own' => TodoSerializer::todos($mine['own']->concat($mine['ownDone'])),
            'ownDoneCount' => $mine['ownDoneCount'],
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

        return Inertia::render('group/todo/index', [
            'group' => GroupSerializer::summary($group),
            'lists' => TodoSerializer::lists($this->todos->lists((int) $group->getKey())),
            'openSections' => GroupPlace::openSections($group, $viewer),
        ]);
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

    public function store(TodoRequest $request, Group $group, CreateTodo $create): RedirectResponse
    {
        $data = $request->todo();
        $list = $group->todoLists()->find($data->listId);
        if ($list === null) {
            // The list is gone from the page this leads to, and the field with it.
            return $this->toWhereItWasSentFrom($request, $group)->with('error', $gone = __('Someone has deleted this list.'))->withErrors(['title' => $gone]);
        }
        $create($this->viewer(), $list->setRelation('group', $group), $data);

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

    public function storeOwn(TodoRequest $request, CreateTodo $create): RedirectResponse
    {
        $create($this->viewer(), null, $request->todo());

        return $this->toWhereItWasSentFrom($request);
    }

    public function import(ImportTodosRequest $request, Group $group, ImportTodos $import): RedirectResponse
    {
        $viewer = $this->viewer();
        if ($request->validated('list') === null) {
            $made = $import->intoNewList($viewer, $group, $request->validated('name'), $request->todos());
        } else {
            $list = $group->todoLists()->find($request->validated('list'))
                ?? throw ValidationException::withMessages(['list' => __('Someone has deleted this list.')]);
            $made = $import($viewer, $list->setRelation('group', $group), $request->todos());
        }

        return $this->toWhereItWasSentFrom($request, $group)->with('status', self::imported(count($made)));
    }

    public function importOwn(ImportTodosRequest $request, ImportTodos $import): RedirectResponse
    {
        $made = $import($this->viewer(), null, $request->todos());

        return $this->toWhereItWasSentFrom($request)->with('status', self::imported(count($made)));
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
            'lists' => $group->todoLists()->orderBy('id')->get()->map(static fn (TodoList $list): array => ['id' => $list->getKey(), 'name' => $list->name, 'plain' => $list->is_plain]),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function storeList(TodoListRequest $request, Group $group, SaveTodoList $save): RedirectResponse
    {
        $save($this->viewer(), $group, null, $request->validated('name'), $request->boolean('plain'));

        return $this->toWhereItWasSentFrom($request, $group);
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

    /** One that is not the member's to use answers as one that is not there. */
    public static function usable(int $id, Member $member): ?Todo
    {
        $todo = Todo::query()->with('list.group')->find($id);

        return $todo !== null && GroupTodoAccess::canUseTodo($todo, $member) ? $todo : null;
    }

    private function toWhereItWasSentFrom(Request $request, ?Group $group = null): RedirectResponse
    {
        return redirect(SameOriginReferer::or($request, $group === null ? route('group.todo.mine') : route('group.todo.show', $group)), 303);
    }
}
