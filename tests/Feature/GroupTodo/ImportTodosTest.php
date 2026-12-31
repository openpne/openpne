<?php

declare(strict_types=1);

namespace Tests\Feature\GroupTodo;

use App\Features\GroupTodo\TodoRules;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Models\Todo;
use App\Models\TodoList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ImportTodosTest extends TestCase
{
    use RefreshDatabase;

    private const TWO = [['title' => 'Book the hall', 'note' => 'Ask Ben', 'due' => '2027-01-09', 'done' => false], ['title' => 'Greet', 'done' => true]];

    private Group $group;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'modern_default']);
        $this->group = Group::factory()->create();
        $this->member = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->member->getKey()]);
    }

    private function import(array $data, ?Member $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->member)->postJson("/groups/{$this->group->getKey()}/todo/import", $data);
    }

    public function test_it_makes_a_list_with_all_of_them_in_their_order(): void
    {
        $this->import(['name' => 'Festival', 'todos' => self::TWO])->assertRedirect()->assertSessionHas('status', __(':count to-dos added', ['count' => 2]));

        $list = $this->group->todoLists()->sole();
        $this->assertSame(['Festival', false], [$list->name, $list->is_plain]);
        [$hall, $greet] = Todo::query()->where('todo_list_id', $list->getKey())->orderByDesc('id')->get()->all();
        $this->assertSame(['Book the hall', 'Ask Ben', '2027-01-09', null, null, $this->member->getKey()], [$hall->title, $hall->note, $hall->due_date->format('Y-m-d'), $hall->done_at, $hall->assignee_id, $hall->member_id]);
        $this->assertNotNull($greet->done_at);
        $this->assertNull($greet->done_by_id);
    }

    public function test_it_adds_to_a_list_that_is_there_and_a_plain_one_takes_no_day(): void
    {
        $plain = TodoList::factory()->create(['group_id' => $this->group->getKey(), 'is_plain' => true]);
        $this->import(['list' => $plain->getKey(), 'todos' => self::TWO])->assertRedirect();

        $this->assertSame([null, null], Todo::query()->where('todo_list_id', $plain->getKey())->pluck('due_date')->all());
        $this->assertSame(1, TodoList::query()->count());
    }

    public function test_a_members_own_go_to_nobody_else(): void
    {
        $this->actingAs($this->member)->postJson('/todo/import', ['todos' => self::TWO])->assertRedirect('/todo');
        $this->assertSame([$this->member->getKey()], Todo::query()->whereNull('todo_list_id')->distinct()->pluck('owner_id')->all());
    }

    public function test_an_outsider_and_the_list_of_another_group_are_refused(): void
    {
        $this->import([], Member::factory()->create())->assertNotFound();
        $foreign = TodoList::factory()->create();
        $this->import(['list' => $foreign->getKey(), 'todos' => self::TWO])->assertJsonValidationErrors('list');
        $this->assertSame(0, Todo::query()->count());
    }

    public function test_one_that_cannot_be_kept_or_too_many_leave_nothing_behind(): void
    {
        $this->import(['name' => 'Festival', 'todos' => [...self::TWO, ['title' => ' ']]])->assertJsonValidationErrors('todos.2.title');
        $this->import(['name' => 'Festival', 'todos' => [['title' => 'a', 'due' => '2027-02-30']]])->assertJsonValidationErrors('todos.0.due');
        $this->import(['name' => 'Festival', 'todos' => ['a']])->assertJsonValidationErrors('todos.0');
        $this->import(['todos' => self::TWO])->assertJsonValidationErrors('name');
        $this->import(['name' => 'Festival', 'todos' => []])->assertJsonValidationErrors('todos');

        Todo::factory()->count(TodoRules::MOST_OPEN - 1)->create(['todo_list_id' => TodoList::factory()->create(['group_id' => $this->group->getKey()])->getKey(), 'member_id' => $this->member->getKey()]);
        // One open, which there is room for, and one more.
        $this->import(['name' => 'Fits', 'todos' => self::TWO])->assertRedirect();
        $this->import(['name' => 'Festival', 'todos' => self::TWO])->assertJsonValidationErrors('title');
        $this->assertSame(0, TodoList::query()->where('name', 'Festival')->count(), 'nor a list with nothing on it');
    }
}
