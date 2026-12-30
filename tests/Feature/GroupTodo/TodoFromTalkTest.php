<?php

declare(strict_types=1);

namespace Tests\Feature\GroupTodo;

use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Features\GroupTalk\Actions\DeleteGroupMessage;
use App\Features\GroupTodo\Actions\MarkTodoDone;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Models\Todo;
use App\Models\TodoList;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** See docs/internals/group-todo.md, "From a talk message". */
class TodoFromTalkTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    private Member $member;

    private Member $other;

    private GroupMessage $message;

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'modern_default']);
        $this->travelTo('2026-12-28 10:00:00');
        $this->group = Group::factory()->create(['topic_read_access' => TopicReadAccess::Everyone]);
        [$this->member, $this->other] = Member::factory()->count(2)->create()->all();
        foreach ([$this->member, $this->other] as $member) {
            GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $member->getKey()]);
        }
        $this->message = app(CreateGroupMessage::class)($this->other, $this->group, 'Please book the hall by 1/9');
    }

    private function add(array $data = [], ?Member $as = null, ?Group $in = null): TestResponse
    {
        return $this->actingAs($as ?? $this->member)
            ->postJson('/groups/'.($in ?? $this->group)->getKey()."/talk/messages/{$this->message->getKey()}/todo", $data + ['title' => 'Book the hall', 'due' => '2027-01-09']);
    }

    private function rows(Member $as): TestResponse
    {
        return $this->actingAs($as)->getJson("/groups/{$this->group->getKey()}/talk/messages?reactionsAfter=0");
    }

    public function test_a_message_makes_one_to_do_and_a_first_list_for_it_and_says_so_to_open_screens(): void
    {
        $this->add(['assignee' => $this->other->getKey()])->assertOk()->assertJsonPath('message.todo.title', 'Book the hall');
        $this->add(['title' => 'Again'])->assertOk()->assertJsonPath('message.todo.title', 'Book the hall');

        $todo = Todo::sole();
        $this->assertSame([(int) $this->group->getKey(), 'To-dos', false], [(int) $todo->list->group_id, $todo->list->name, $todo->list->is_plain]);
        $this->assertSame([$this->other->getKey(), '2027-01-09'], [$todo->assignee_id, $todo->due_date?->format('Y-m-d')]);
        $this->rows($this->other)->assertJsonPath('touched.0.todo', ['id' => $todo->getKey(), 'title' => 'Book the hall', 'done' => false]);

        app(MarkTodoDone::class)($this->member, $todo, true);
        $this->rows($this->other)->assertJsonPath('touched.0.todo.done', true);
    }

    public function test_it_goes_on_the_list_picked_or_the_first_that_is_not_plain(): void
    {
        [$shopping, $festival, $trip] = [
            TodoList::factory()->create(['group_id' => $this->group->getKey(), 'is_plain' => true]),
            TodoList::factory()->create(['group_id' => $this->group->getKey(), 'name' => 'Festival']),
            TodoList::factory()->create(['group_id' => $this->group->getKey()]),
        ];
        $this->actingAs($this->member)->getJson("/groups/{$this->group->getKey()}/todo/lists")
            ->assertJsonPath('lists.1', ['id' => $festival->getKey(), 'name' => 'Festival', 'plain' => false])->assertJsonCount(3, 'lists');

        $this->add()->assertOk();
        $this->assertSame($festival->getKey(), Todo::sole()->todo_list_id);
        Todo::sole()->delete();
        $this->add(['list' => $trip->getKey()])->assertOk();
        $this->assertSame($trip->getKey(), Todo::sole()->todo_list_id);
        Todo::sole()->delete();
        $this->add(['list' => $shopping->getKey()])->assertOk();
        $this->assertNull(Todo::sole()->due_date);
        Todo::sole()->delete();

        $this->add(['list' => TodoList::factory()->create()->getKey()])->assertJsonValidationErrors(['list' => 'Someone has deleted this list.']);
        $this->add(['title' => ''])->assertJsonValidationErrors('title');
        $this->assertDatabaseCount('todos', 0);
    }

    public function test_who_reads_the_talk_from_outside_learns_nothing_of_it(): void
    {
        $this->add()->assertOk();
        $outsider = Member::factory()->create();

        $this->rows($outsider)->assertOk()->assertJsonPath('touched.0.id', $this->message->getKey())->assertJsonPath('touched.0.todo', null);
        $this->get("/groups/{$this->group->getKey()}/talk")->assertInertia(fn (AssertableInertia $page) => $page->where('canAddToTodos', false)->where('page.messages.0.todo', null));
        $this->getJson("/groups/{$this->group->getKey()}/todo/lists")->assertNotFound();
        $this->add(as: $outsider)->assertNotFound();
    }

    public function test_a_message_out_of_reach_makes_none(): void
    {
        $elsewhere = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $elsewhere->getKey(), 'member_id' => $this->member->getKey()]);
        $this->add(in: $elsewhere)->assertJsonValidationErrors(['title' => 'Someone has deleted this message.']);

        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, false);
        $this->add()->assertNotFound();
        $this->assertDatabaseCount('todos', 0);
        $this->assertDatabaseCount('todo_lists', 0);
    }

    public function test_the_to_do_leads_back_to_the_message_until_that_is_deleted(): void
    {
        $this->add()->assertOk();
        $led = fn () => $this->actingAs($this->member)->get("/groups/{$this->group->getKey()}/todo")->inertiaProps('lists.0.todos.0.messageId');
        $this->assertSame($this->message->getKey(), $led());

        $this->setSnsSetting(SnsSettingKey::FeatureGroupTodoEnabled, false);
        $this->rows($this->member)->assertJsonPath('touched.0.todo', null);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTodoEnabled, true);

        app(DeleteGroupMessage::class)($this->other, $this->message);
        $this->assertNull($led());
        $this->add()->assertJsonValidationErrors('title');
    }
}
