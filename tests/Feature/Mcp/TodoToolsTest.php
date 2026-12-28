<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\GroupTopic\TopicReadAccess;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\AddTodosTool;
use App\Mcp\Tools\DeleteTodoTool;
use App\Mcp\Tools\EditTodoTool;
use App\Mcp\Tools\ListTodosTool;
use App\Mcp\Tools\ReadTalkMessagesTool;
use App\Models\Group;
use App\Models\Member;
use App\Models\Todo;
use App\Models\TodoList;
use App\Support\Feature;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/** See docs/internals/mcp.md, "The to-dos". */
class TodoToolsTest extends McpTestCase
{
    private const REFUSED = 'No such group, list, message or to-do';

    private Group $group;

    private Member $member;

    private Member $other;

    private TodoList $list;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setSnsSetting(Feature::GroupTodo->settingKey(), true);
        $this->travelTo('2026-12-28 10:00:00');
        // Open to read, which the to-dos are not.
        $this->group = $this->group(TopicReadAccess::Everyone);
        [$this->member, $this->other] = [$this->memberOf($this->group), $this->memberOf($this->group)];
        $this->list = TodoList::factory()->create(['group_id' => $this->group->getKey(), 'name' => 'Festival']);
    }

    /** @param  array<string, mixed>  $with */
    private function todo(array $with = []): Todo
    {
        return Todo::factory()->create(['todo_list_id' => $this->list->getKey(), 'member_id' => $this->other->getKey(), 'title' => 'Book the hall', ...$with]);
    }

    /** @param  array<string, mixed>  $arguments */
    private function calling(string $tool, array $arguments = [], ?Member $as = null): TestResponse
    {
        Sanctum::actingAs($as ?? $this->member, McpAbilities::granted(readOnly: false));

        return OpenPneServer::tool($tool, $arguments);
    }

    /** @return array<string, mixed> */
    private function answer(TestResponse $answer): array
    {
        $got = [];
        $answer->assertHasNoErrors()->assertStructuredContent(function ($json) use (&$got): void {
            $got = $json->toArray();
            $json->etc();
        });

        return $got;
    }

    public function test_it_lists_a_group_whole_and_without_one_what_the_member_has_to_do(): void
    {
        $plain = TodoList::factory()->create(['group_id' => $this->group->getKey(), 'name' => 'Shopping', 'is_plain' => true]);
        $this->todo(['title' => 'late', 'due_date' => '2026-12-27', 'assignee_id' => $this->member->getKey(), 'note' => str_repeat('あ', 300)]);
        $this->todo(['title' => 'theirs', 'assignee_id' => $this->other->getKey()]);
        $free = $this->todo(['title' => 'free']);
        $this->todo(['title' => 'milk', 'todo_list_id' => $plain->getKey(), 'due_date' => '2026-12-01']);
        $this->todo(['title' => 'past', 'done_at' => now()->subWeek(), 'done_by_id' => $this->other->getKey()]);
        Todo::factory()->ownOf($this->member)->create(['title' => 'mine']);
        Todo::factory()->ownOf($this->other)->create(['title' => 'not yours']);

        $whole = $this->answer($this->calling(ListTodosTool::class, ['group_id' => $this->group->getKey()]));
        $this->assertSame(['late', 'theirs', 'free', 'milk'], array_column($whole['todos'], 'title'));
        $this->assertSame([true, false, false, false], array_column($whole['todos'], 'late'));
        $this->assertSame(['Festival', 'Shopping'], array_column($whole['lists'], 'name'));
        $this->assertNull($whole['todos'][3]['due']);
        $this->assertSame(201, mb_strlen($whole['todos'][0]['note']));
        $this->assertSame(300, mb_strlen($this->answer($this->calling(ListTodosTool::class, ['todo_id' => $whole['todos'][0]['todoId']]))['todos'][0]['note']));

        $mine = $this->answer($this->calling(ListTodosTool::class));
        $this->assertSame([[$plain->getKey(), 'Shopping', $this->group->name], [$this->list->getKey(), 'Festival', $this->group->name]], array_map(fn (array $one): array => [$one['listId'], $one['name'], $one['groupName']], $mine['lists']));
        $this->assertSame([['late', $this->group->name], ['mine', null], ['free', $this->group->name]], array_map(fn (array $one): array => [$one['title'], $one['groupName']], $mine['todos']));
        $this->assertSame($free->getKey(), $mine['todos'][2]['todoId']);

        $this->assertSame(['past'], array_column($this->answer($this->calling(ListTodosTool::class, ['group_id' => $this->group->getKey(), 'done' => true]))['todos'], 'title'));
    }

    public function test_it_adds_many_at_once_to_a_list_a_new_one_and_ones_own(): void
    {
        $answer = $this->answer($this->calling(AddTodosTool::class, ['group_id' => $this->group->getKey(), 'todos' => [
            ['title' => 'Hall', 'due' => '2027-01-09', 'assignee_id' => $this->other->getKey()], ['title' => 'Food', 'note' => 'for 20'],
        ]]));
        $this->assertSame([['Hall', 'Festival', '2027-01-09', $this->other->name], ['Food', 'Festival', null, null]], array_map(fn (array $one): array => [$one['title'], $one['listName'], $one['due'], $one['assigneeName']], $answer['todos']));
        $this->assertNull($answer['note']);

        $this->calling(AddTodosTool::class, ['group_id' => $this->group->getKey(), 'new_list' => 'Trip', 'todos' => [['title' => 'Tickets']]])->assertHasNoErrors();
        $this->assertSame('Trip', Todo::query()->where('title', 'Tickets')->sole()->list->name);

        $shopping = TodoList::factory()->create(['group_id' => $this->group->getKey(), 'is_plain' => true]);
        $bought = $this->answer($this->calling(AddTodosTool::class, ['group_id' => $this->group->getKey(), 'list_id' => $shopping->getKey(), 'todos' => [['title' => 'Milk'], ['title' => 'Butter', 'due' => '2026-12-29']]]));
        $this->assertNull($bought['todos'][1]['due']);
        $this->assertStringContainsString('were not kept', $bought['note']);

        $own = $this->answer($this->calling(AddTodosTool::class, ['todos' => [['title' => 'Dentist', 'due' => '2026-01-09']]]));
        $this->assertSame([null, true], [$own['todos'][0]['groupId'], $own['todos'][0]['late']]);
        $this->assertStringContainsString('today is 2026-12-28', $own['note']);
        $this->assertSame($this->member->getKey(), Todo::query()->where('title', 'Dentist')->sole()->owner_id);
    }

    public function test_what_cannot_be_kept_leaves_nothing_behind(): void
    {
        $in = ['group_id' => $this->group->getKey()];
        $outsider = Member::factory()->create();
        $this->calling(AddTodosTool::class, $in + ['new_list' => 'Trip', 'todos' => [['title' => 'a'], ['title' => 'b', 'assignee_id' => $outsider->getKey()]]])->assertHasErrors();
        $this->calling(AddTodosTool::class, $in + ['todos' => [['title' => 'a'], ['title' => 'b', 'due' => 'tomorrow']]])->assertHasErrors();
        $this->calling(AddTodosTool::class, $in + ['todos' => [['title' => 'a', 'dueDate' => '2027-01-09']]])->assertHasErrors(['No such argument of a to-do: dueDate']);
        $this->calling(AddTodosTool::class, $in + ['listId' => 1, 'todos' => [['title' => 'a']]])->assertHasErrors(['No such argument: listId']);
        $this->calling(AddTodosTool::class, $in + ['list_id' => TodoList::factory()->create()->getKey(), 'todos' => [['title' => 'a']]])->assertHasErrors([self::REFUSED]);
        $this->calling(AddTodosTool::class, ['todos' => [['title' => 'a', 'assignee_id' => $this->other->getKey()]]])->assertHasErrors(['the group whose list it is']);
        $this->calling(AddTodosTool::class, ['todos' => [['title' => 'a']]], Member::factory()->aiAccount()->create())->assertHasErrors(['this is an AI account']);

        $this->assertDatabaseCount('todos', 0);
        $this->assertSame(0, $this->group->todoLists()->where('name', 'Trip')->count());
    }

    public function test_a_talk_message_makes_one_and_names_it_to_the_members_alone(): void
    {
        $this->setSnsSetting(Feature::GroupTalk->settingKey(), true);
        $message = $this->say($this->group, $this->other, 'Please book the hall by 1/9');
        $ask = ['group_id' => $this->group->getKey(), 'talk_message_id' => $message->getKey(), 'todos' => [['title' => 'Hall']]];

        $first = $this->answer($this->calling(AddTodosTool::class, $ask));
        $again = $this->answer($this->calling(AddTodosTool::class, ['todos' => [['title' => 'Hall again']]] + $ask));
        $this->assertSame([true, false], [$first['added'], $again['added']]);
        $this->assertSame([$first['todos'][0]['todoId'], $message->getKey()], [$again['todos'][0]['todoId'], $again['todos'][0]['talkMessageId']]);
        $this->calling(AddTodosTool::class, ['todos' => [['title' => 'a'], ['title' => 'b']]] + $ask)->assertHasErrors(['makes one to-do']);

        $read = fn (Member $as): ?array => $this->answer($this->calling(ReadTalkMessagesTool::class, ['group_id' => $this->group->getKey()], $as))['messages'][0]['todo'];
        $this->assertSame(['todoId' => $first['todos'][0]['todoId'], 'title' => 'Hall', 'done' => false], $read($this->other));
        $this->assertNull($read(Member::factory()->create()));
    }

    public function test_it_changes_what_was_sent_and_marks_it_as_done(): void
    {
        $todo = $this->todo(['due_date' => '2027-01-09', 'note' => 'near the station', 'assignee_id' => $this->other->getKey()]);
        $edit = fn (array $sent): array => $this->answer($this->calling(EditTodoTool::class, ['todo_id' => $todo->getKey(), ...$sent]));

        $now = $edit(['assignee_id' => $this->member->getKey(), 'done' => true])['todo'];
        $this->assertSame([$this->member->getKey(), true, $this->member->getKey(), '2027-01-09', 'near the station'], [$now['assigneeId'], $now['done'], $now['doneById'], $now['due'], $now['note']]);
        $now = $edit(['done' => false, 'due' => null, 'note' => ''])['todo'];
        $this->assertSame([false, null, null, $this->member->getKey()], [$now['done'], $now['due'], $now['note'], $now['assigneeId']]);

        $plain = TodoList::factory()->create(['group_id' => $this->group->getKey(), 'is_plain' => true]);
        $moved = $edit(['list_id' => $plain->getKey(), 'due' => '2027-02-01']);
        $this->assertSame([$plain->getKey(), null], [$moved['todo']['listId'], $moved['todo']['due']]);
        $this->assertStringContainsString('plain', $moved['note']);

        $this->calling(EditTodoTool::class, ['todo_id' => $todo->getKey()])->assertHasErrors(['Nothing to change']);
        $this->calling(EditTodoTool::class, ['todo_id' => $todo->getKey(), 'title' => ''])->assertHasErrors();
        $this->calling(EditTodoTool::class, ['todo_id' => $todo->getKey(), 'assigneeId' => 1])->assertHasErrors(['No such argument: assigneeId']);
        $own = Todo::factory()->ownOf($this->member)->create();
        $this->calling(EditTodoTool::class, ['todo_id' => $own->getKey(), 'list_id' => $this->list->getKey()])->assertHasErrors(['add it there with add-todos']);
        $this->assertTrue($this->answer($this->calling(EditTodoTool::class, ['todo_id' => $own->getKey(), 'done' => true]))['todo']['done']);
    }

    public function test_someone_outside_reaches_nothing_and_a_members_own_is_nobody_elses(): void
    {
        $outsider = Member::factory()->create();
        $todo = $this->todo();
        $own = Todo::factory()->ownOf($this->other)->create();
        foreach ([[$outsider, $todo], [$this->member, $own]] as [$as, $one]) {
            foreach ([[ListTodosTool::class, []], [EditTodoTool::class, ['done' => true]], [DeleteTodoTool::class, []]] as [$tool, $more]) {
                $this->calling($tool, ['todo_id' => $one->getKey(), ...$more], $as)->assertHasErrors([self::REFUSED]);
            }
        }
        $this->calling(ListTodosTool::class, ['group_id' => $this->group->getKey()], $outsider)->assertHasErrors([self::REFUSED]);
        $this->calling(AddTodosTool::class, ['group_id' => $this->group->getKey(), 'todos' => [['title' => 'a']]], $outsider)->assertHasErrors([self::REFUSED]);
        $nothing = $this->answer($this->calling(ListTodosTool::class, as: $outsider));
        $this->assertSame([[], []], [$nothing['todos'], $nothing['lists']]);

        $this->assertSame('Book the hall', $this->answer($this->calling(DeleteTodoTool::class, ['todo_id' => $todo->getKey()]))['deleted']['title']);
        $this->assertNull($todo->fresh());
    }
}
