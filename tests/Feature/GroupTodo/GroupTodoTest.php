<?php

declare(strict_types=1);

namespace Tests\Feature\GroupTodo;

use App\Features\Diary\Actions\DeleteDiary;
use App\Features\Group\Actions\QuitGroup;
use App\Features\GroupTodo\Queries\ReadTodos;
use App\Features\GroupTodo\TodoRules;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Member\Actions\WithdrawMember;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Models\Todo;
use App\Models\TodoList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class GroupTodoTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    private Member $member;

    private Member $other;

    private Member $outsider;

    private TodoList $list;

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'modern_default']);
        $this->travelTo('2026-12-28 10:00:00');
        // Open to read, which the to-dos are not.
        $this->group = Group::factory()->create(['topic_read_access' => TopicReadAccess::Everyone]);
        // The first member of a site cannot withdraw.
        Member::factory()->create();
        [$this->member, $this->other, $this->outsider] = Member::factory()->count(3)->create()->all();
        foreach ([$this->member, $this->other] as $member) {
            GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $member->getKey()]);
        }
        $this->list = TodoList::factory()->create(['group_id' => $this->group->getKey(), 'name' => 'Festival']);
    }

    private function todo(array $with = [], ?TodoList $list = null): Todo
    {
        return Todo::factory()->create($with + ['todo_list_id' => ($list ?? $this->list)->getKey(), 'member_id' => $this->other->getKey(), 'title' => 'Book the hall']);
    }

    private function path(string $rest = ''): string
    {
        return "/groups/{$this->group->getKey()}/todo{$rest}";
    }

    /** @return array<string, mixed> */
    private function props(Member $as, string $url): array
    {
        $props = [];
        $this->actingAs($as)->get($url)->assertOk()->assertInertia(function (AssertableInertia $page) use (&$props): void {
            $props = $page->toArray()['props'];
        });

        return $props;
    }

    private function send(Member $as, string $url, array $data = []): TestResponse
    {
        return $this->actingAs($as)->post($url, $data);
    }

    public function test_the_page_has_each_list_with_the_urgent_first_and_the_latest_done(): void
    {
        $this->todo(['title' => 'No day']);
        $this->todo(['title' => 'Later', 'due_date' => '2027-01-20']);
        $this->todo(['title' => 'Late', 'due_date' => '2026-12-20', 'assignee_id' => $this->member->getKey()]);
        foreach (range(0, ReadTodos::DONE) as $i) {
            $this->todo(['title' => "Done {$i}", 'done_at' => now()->subDays(80 - $i), 'done_by_id' => $this->other->getKey()]);
        }
        $shopping = TodoList::factory()->create(['group_id' => $this->group->getKey(), 'name' => 'Shopping', 'is_plain' => true]);
        $this->todo(['title' => 'Milk'], $shopping);

        $props = $this->props($this->member, $this->path());
        $list = $props['list'];

        $this->assertSame([['Festival', false, 3], ['Shopping', true, 1]], array_map(static fn (array $one): array => [$one['name'], $one['plain'], $one['left']], $props['lists']));
        $this->assertSame('Festival', $list['name']);
        $this->assertSame(['Late', 'Later', 'No day', 'Done '.ReadTodos::DONE], array_slice(array_column($list['todos'], 'title'), 0, 4));
        $this->assertCount(3 + ReadTodos::DONE, $list['todos']);
        $this->assertSame(ReadTodos::DONE + 1, $list['doneCount']);
        $this->assertSame(['2026-12-20', $this->member->getKey(), false], [$list['todos'][0]['due'], $list['todos'][0]['assignee']['id'], $list['todos'][0]['done']]);
        $this->assertSame(['Milk'], array_column($this->props($this->member, $this->path("/lists/{$shopping->getKey()}"))['list']['todos'], 'title'));
    }

    public function test_someone_outside_the_group_reaches_nothing_though_the_group_is_open_to_read(): void
    {
        $todo = $this->todo();
        $before = $todo->fresh()->getAttributes();

        $this->actingAs($this->outsider)->get($this->path())->assertNotFound();
        $this->actingAs($this->outsider)->get($this->path('/people'))->assertNotFound();
        // Blank ones too: a refusal of a field would say that there is a form.
        foreach (['', '/lists', '/lists/order', "/lists/{$this->list->getKey()}/order", "/lists/{$this->list->getKey()}/edit", "/lists/{$this->list->getKey()}/delete"] as $rest) {
            $this->send($this->outsider, $this->path($rest))->assertNotFound();
        }
        $this->assertNull($this->props($this->outsider, "/groups/{$this->group->getKey()}")['todos']);
        $this->assertSame([], $this->props($this->outsider, "/todo/lists/{$this->list->getKey()}?todo={$todo->getKey()}")['lists']);
        $this->assertSame([], $this->props($this->outsider, '/todo')['mine']['todos']);

        $missing = $todo->getKey() + 1000;
        foreach (['edit', 'done', 'take', 'star', 'delete'] as $press) {
            $real = $this->from('/todo')->send($this->outsider, "/todo/{$todo->getKey()}/{$press}", ['title' => 'Mine now', 'done' => true, 'starred' => true]);
            $realSays = [session('error'), json_encode(session('errors'))];
            session()->flush();
            $none = $this->from('/todo')->send($this->outsider, "/todo/{$missing}/{$press}", ['title' => 'Mine now', 'done' => true, 'starred' => true]);
            $this->assertSame([$none->getStatusCode(), $none->headers->get('Location')], [$real->getStatusCode(), $real->headers->get('Location')], $press);
            $this->assertSame([session('error'), json_encode(session('errors'))], $realSays, $press);
            session()->flush();
        }
        $this->assertSame($before, $todo->fresh()->getAttributes());
        $this->assertSame(1, TodoList::query()->count());
    }

    public function test_any_member_adds_changes_ticks_and_deletes_whoever_wrote_it(): void
    {
        $this->send($this->other, $this->path(), ['list' => $this->list->getKey(), 'title' => 'Book the hall', 'due' => '2027-01-09', 'assignee' => $this->member->getKey()])->assertRedirect($this->path())->assertSessionHasNoErrors();
        $todo = Todo::sole();
        $this->assertSame(['Book the hall', '2027-01-09', $this->member->getKey(), $this->other->getKey()], [$todo->title, $todo->due_date->format('Y-m-d'), $todo->assignee_id, $todo->member_id]);

        $this->send($this->member, "/todo/{$todo->getKey()}/edit", ['title' => 'Book the big hall', 'note' => 'Ask for the key', 'due' => ''])->assertSessionHasNoErrors();
        $todo->refresh();
        $this->assertSame(['Book the big hall', 'Ask for the key', null, $this->member->getKey()], [$todo->title, $todo->note, $todo->due_date, $todo->assignee_id]);

        $this->send($this->member, "/todo/{$todo->getKey()}/done", ['done' => true])->assertSessionMissing('error');
        $this->send($this->other, "/todo/{$todo->getKey()}/done", ['done' => true])->assertSessionMissing('error');
        $this->assertSame($this->member->getKey(), $todo->refresh()->done_by_id, 'the first to tick stays the one who did it');
        $this->send($this->other, "/todo/{$todo->getKey()}/done", ['done' => false]);
        $this->assertNull($todo->refresh()->done_at);
        $this->assertNull($todo->done_by_id);

        $this->send($this->member, "/todo/{$todo->getKey()}/delete");
        $this->send($this->other, "/todo/{$todo->getKey()}/delete")->assertSessionMissing('error');
        $this->assertSame(0, Todo::query()->count());
        $this->send($this->other, "/todo/{$todo->getKey()}/done", ['done' => true])->assertSessionHas('error');
        $this->send($this->other, "/todo/{$todo->getKey()}/edit", ['title' => 'x'])->assertSessionHasErrors('title');
    }

    public function test_a_change_of_one_field_leaves_what_another_member_has_changed_meanwhile(): void
    {
        $todo = $this->todo();
        $this->send($this->other, "/todo/{$todo->getKey()}/take");
        $this->send($this->member, "/todo/{$todo->getKey()}/edit", ['due' => '2027-01-09'])->assertSessionHasNoErrors();

        $todo->refresh();
        $this->assertSame(['Book the hall', $this->other->getKey(), '2027-01-09'], [$todo->title, $todo->assignee_id, $todo->due_date->format('Y-m-d')]);
    }

    public function test_what_nobody_has_is_the_first_members_to_take(): void
    {
        $todo = $this->todo();
        $this->send($this->member, "/todo/{$todo->getKey()}/take")->assertSessionMissing('error');
        $this->send($this->member, "/todo/{$todo->getKey()}/take")->assertSessionMissing('error');
        $this->send($this->other, "/todo/{$todo->getKey()}/take")->assertSessionHas('error', __('Someone else has just taken this on.'));
        $this->assertSame($this->member->getKey(), $todo->refresh()->assignee_id);
    }

    public function test_a_star_is_everyones_and_puts_it_above_the_rest_wherever_to_dos_are_listed(): void
    {
        $this->todo(['title' => 'Late', 'due_date' => '2026-12-20']);
        $this->todo(['title' => 'Near', 'due_date' => '2026-12-29']);
        $this->todo(['title' => 'Soon', 'due_date' => '2027-01-02']);
        $far = $this->todo(['title' => 'Far', 'due_date' => '2027-03-01', 'note' => 'Ask first']);
        $none = $this->todo(['title' => 'No day']);
        $own = Todo::factory()->ownOf($this->member)->create(['title' => 'Own, later']);
        Todo::factory()->ownOf($this->member)->create(['title' => 'Own, late', 'due_date' => '2026-12-20']);
        foreach ([$none, $far, $own] as $one) {
            // Said twice, it stays.
            foreach ([1, 2] as $ignored) {
                $this->send($this->member, "/todo/{$one->getKey()}/star", ['starred' => true])->assertRedirect()->assertSessionMissing('error');
            }
        }
        $this->assertSame(['Far', '2027-03-01', 'Ask first', null], [$far->refresh()->title, $far->due_date->format('Y-m-d'), $far->note, $far->assignee_id]);

        $all = ['Far', 'No day', 'Late', 'Near', 'Soon'];
        $listed = $this->props($this->other, $this->path())['list']['todos'];
        $this->assertSame($all, array_column($listed, 'title'));
        $this->assertSame([true, true, false, false, false], array_column($listed, 'starred'));
        // Of which the group's page has the first three alone.
        $this->assertSame(array_slice($all, 0, 3), array_column($this->props($this->other, "/groups/{$this->group->getKey()}")['todos']['todos'], 'title'));
        $this->assertSame(['Own, later', 'Own, late'], array_column($this->props($this->member, '/todo')['mine']['todos'], 'title'));

        // A form opened before says nothing of it.
        $this->send($this->other, "/todo/{$far->getKey()}/edit", ['title' => 'Farther'])->assertSessionHasNoErrors();
        $this->assertTrue($far->refresh()->is_starred);
        $this->send($this->other, "/todo/{$far->getKey()}/star", ['starred' => false]);
        $this->assertFalse($far->refresh()->is_starred);
        $far->delete();
        $this->send($this->member, "/todo/{$far->getKey()}/star", ['starred' => true])->assertSessionHas('error', __('This to-do has been deleted.'));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function refused(): array
    {
        return [
            'no title' => [['title' => '  '], 'title'],
            'a long title' => [['title' => str_repeat('a', 201)], 'title'],
            'a title of several' => [['title' => ['a']], 'title'],
            'a day that is none' => [['due' => '2027-02-30'], 'due'],
            'a day too far' => [['due' => '9999-01-01'], 'due'],
            'nobody of this id' => [['assignee' => 999999], 'assignee'],
            'a list of this id is none' => [['list' => 999999], 'title'],
        ];
    }

    #[DataProvider('refused')]
    public function test_what_cannot_be_kept_is_refused(array $with, string $field): void
    {
        $this->send($this->member, $this->path(), $with + ['list' => $this->list->getKey(), 'title' => 'Fine'])->assertSessionHasErrors($field);
        $this->assertSame(0, Todo::query()->count());
    }

    public function test_nothing_goes_to_someone_outside_or_to_the_list_of_another_group(): void
    {
        $foreign = TodoList::factory()->create();
        $todo = $this->todo();
        $this->send($this->member, $this->path(), ['list' => $foreign->getKey(), 'title' => 'x'])->assertSessionHasErrors('title');
        $this->send($this->member, $this->path(), ['list' => $this->list->getKey(), 'title' => 'x', 'assignee' => $this->outsider->getKey()])->assertSessionHasErrors('assignee');
        $this->send($this->member, "/todo/{$todo->getKey()}/edit", ['list' => $foreign->getKey()])->assertSessionHasErrors('list');
        $this->send($this->member, "/todo/{$todo->getKey()}/edit", ['assignee' => $this->outsider->getKey()])->assertSessionHasErrors('assignee');
        $this->send($this->member, $this->path("/lists/{$foreign->getKey()}/edit"), ['name' => 'Taken'])->assertSessionHasErrors('name');
        $this->send($this->member, $this->path("/lists/{$foreign->getKey()}/delete"));

        $this->assertNotNull($foreign->fresh());
        $this->assertSame([$this->list->getKey(), null], [$todo->refresh()->todo_list_id, $todo->assignee_id]);
        $this->assertSame(1, Todo::query()->count());
    }

    public function test_a_plain_list_takes_no_person_and_no_day_and_keeps_those_that_were_there(): void
    {
        $plain = TodoList::factory()->create(['group_id' => $this->group->getKey(), 'is_plain' => true]);
        $this->send($this->member, $this->path(), ['list' => $plain->getKey(), 'title' => 'Milk', 'due' => '2027-01-09', 'assignee' => $this->member->getKey()])->assertSessionHasNoErrors();
        $this->assertSame([null, null], [Todo::sole()->due_date, Todo::sole()->assignee_id]);

        $todo = $this->todo(['due_date' => '2027-01-09', 'assignee_id' => $this->member->getKey()]);
        $this->send($this->member, "/todo/{$todo->getKey()}/edit", ['list' => $plain->getKey(), 'due' => ''])->assertSessionHasNoErrors();
        $this->assertSame([], $this->props($this->member, '/todo')['mine']['todos']);
        $this->send($this->member, "/todo/{$todo->getKey()}/edit", ['list' => $this->list->getKey()])->assertSessionHasNoErrors();
        $this->assertSame(['2027-01-09', $this->member->getKey()], [$todo->refresh()->due_date->format('Y-m-d'), $todo->assignee_id]);
    }

    public function test_lists_are_made_changed_and_deleted_with_what_is_on_them(): void
    {
        $this->send($this->member, $this->path('/lists'), ['name' => 'Shopping', 'plain' => true])->assertSessionHasNoErrors();
        $made = $this->group->todoLists()->where('name', 'Shopping')->sole();
        $this->assertTrue($made->is_plain);
        $this->todo(list: $made);
        $kept = $this->todo();

        $this->send($this->other, $this->path("/lists/{$made->getKey()}/edit"), ['name' => 'Food'])->assertSessionHasNoErrors();
        $this->assertTrue($made->refresh()->is_plain);
        $this->send($this->member, $this->path("/lists/{$made->getKey()}/edit"), ['plain' => false])->assertSessionHasNoErrors();
        $this->assertSame(['Food', false], [$made->refresh()->name, $made->is_plain]);
        $this->send($this->other, $this->path("/lists/{$made->getKey()}/delete"));
        $this->send($this->member, $this->path("/lists/{$made->getKey()}/delete"))->assertRedirect();
        $this->assertSame([$kept->getKey()], Todo::query()->pluck('id')->all());
        $this->send($this->member, $this->path("/lists/{$made->getKey()}/edit"), ['name' => 'Food'])->assertSessionHasErrors('name');
        $this->send($this->member, $this->path('/lists'), ['name' => ' '])->assertSessionHasErrors('name');
    }

    public function test_there_is_an_end_to_open_ones_and_to_lists(): void
    {
        $done = $this->todo(['done_at' => now()]);
        Todo::factory()->count(TodoRules::MOST_OPEN)->create(['todo_list_id' => $this->list->getKey(), 'member_id' => $this->other->getKey()]);
        $this->send($this->member, $this->path(), ['list' => $this->list->getKey(), 'title' => 'One more'])->assertSessionHasErrors('title');
        $this->send($this->member, "/todo/{$done->getKey()}/done", ['done' => false])->assertSessionHas('error');
        $this->assertNotNull($done->refresh()->done_at);

        TodoList::factory()->count(TodoRules::MOST_LISTS - 1)->create(['group_id' => $this->group->getKey()]);
        $this->send($this->member, $this->path('/lists'), ['name' => 'One more'])->assertSessionHasErrors('name');
    }

    public function test_the_group_page_names_the_most_urgent_and_nothing_once_all_is_done(): void
    {
        $url = "/groups/{$this->group->getKey()}";
        $this->assertSame(['todos' => [], 'plain' => []], $this->props($this->member, $url)['todos']);
        foreach (['2027-01-04', '2027-01-03', '2027-01-02', '2027-01-01'] as $day) {
            $this->todo(['title' => $day, 'due_date' => $day]);
        }
        $this->todo(['title' => 'Just now', 'done_at' => now()->subHour()]);
        $this->todo(['title' => 'Yesterday', 'done_at' => now()->subDay()]);
        $plain = TodoList::factory()->create(['group_id' => $this->group->getKey(), 'name' => 'Shopping', 'is_plain' => true]);
        $this->todo(list: $plain);
        $this->todo(['done_at' => now()], $plain);

        $ahead = $this->props($this->member, $url)['todos'];
        $this->assertSame(['2027-01-01', '2027-01-02', '2027-01-03', 'Just now'], array_column($ahead['todos'], 'title'));
        $this->assertSame([['id' => $plain->getKey(), 'name' => 'Shopping', 'left' => 1]], $ahead['plain']);
    }

    public function test_a_members_page_has_theirs_over_all_groups_and_the_lists_of_them_all(): void
    {
        $second = Group::factory()->create(['name' => 'Second']);
        GroupMember::factory()->create(['group_id' => $second->getKey(), 'member_id' => $this->member->getKey()]);
        $foreign = TodoList::factory()->create();
        $this->todo(['title' => 'A', 'assignee_id' => $this->member->getKey()]);
        $this->todo(['title' => 'B', 'assignee_id' => $this->member->getKey(), 'due_date' => '2027-01-01'], TodoList::factory()->create(['group_id' => $second->getKey()]));
        $this->todo(['title' => 'Free']);
        $this->todo(['title' => 'Theirs', 'assignee_id' => $this->other->getKey()]);
        $this->todo(['title' => 'Elsewhere', 'assignee_id' => $this->member->getKey()], $foreign);
        $this->todo(['title' => 'Elsewhere, free'], $foreign);

        $props = $this->props($this->member, '/todo');
        $this->assertSame(['B', 'A'], array_column($props['mine']['todos'], 'title'));
        $this->assertSame(['Second', 2], [$props['mine']['todos'][0]['group']['name'], $props['mineLeft']]);
        $this->assertSame([$this->group->getKey(), $second->getKey()], array_column(array_column($props['lists'], 'group'), 'id'));
        $this->assertSame([$this->group->getKey(), $second->getKey()], array_column($props['groups'], 'id'));
        $this->assertSame(['A', 'Free', 'Theirs'], collect($this->props($this->member, "/todo/lists/{$this->list->getKey()}")['list']['todos'])->pluck('title')->sort()->values()->all());
    }

    public function test_a_members_own_is_seen_and_changed_by_nobody_else(): void
    {
        $this->send($this->member, '/todo', ['title' => 'Dentist', 'due' => '2027-01-07'])->assertRedirect('/todo')->assertSessionHasNoErrors();
        $own = Todo::sole();
        $this->assertSame([$this->member->getKey(), null, null], [$own->owner_id, $own->todo_list_id, $own->assignee_id]);
        $this->assertSame(['Dentist'], array_column($this->props($this->member, '/todo')['mine']['todos'], 'title'));

        foreach (['edit', 'done', 'take', 'star', 'delete'] as $press) {
            $this->send($this->other, "/todo/{$own->getKey()}/{$press}", ['title' => 'Seen', 'done' => true, 'starred' => true]);
        }
        $this->assertSame(['Dentist', null, null, false], [$own->refresh()->title, $own->done_at, $own->assignee_id, $own->is_starred]);
        $this->assertSame([], $this->props($this->other, "/todo?todo={$own->getKey()}")['mine']['todos']);
        $this->assertStringNotContainsString('Dentist', $this->actingAs($this->member)->get($this->path())->getContent());

        // Neither to a group nor to anybody.
        $this->send($this->member, "/todo/{$own->getKey()}/edit", ['title' => 'Dentist', 'list' => $this->list->getKey(), 'assignee' => $this->other->getKey(), 'due' => '2027-01-08']);
        $this->assertSame([null, null, '2027-01-08'], [$own->refresh()->todo_list_id, $own->assignee_id, $own->due_date->format('Y-m-d')]);
        $this->send($this->member, "/todo/{$own->getKey()}/done", ['done' => true]);
        $this->assertSame(1, $this->props($this->member, '/todo')['mine']['doneCount']);

        app(WithdrawMember::class)($this->member);
        $this->assertSame(0, Todo::query()->count());
    }

    public function test_who_leaves_the_group_is_in_charge_of_nothing_there(): void
    {
        $open = $this->todo(['assignee_id' => $this->member->getKey()]);
        $done = $this->todo(['assignee_id' => $this->member->getKey(), 'done_at' => now(), 'done_by_id' => $this->member->getKey()]);
        $own = Todo::factory()->ownOf($this->member)->create();

        app(QuitGroup::class)($this->member, $this->group);
        $this->assertNull($open->refresh()->assignee_id);
        $this->assertSame($this->member->getKey(), $done->refresh()->assignee_id);
        $this->assertNotNull($own->fresh());

        $this->send($this->other, "/todo/{$done->getKey()}/done", ['done' => false]);
        $this->assertNull($done->refresh()->assignee_id, 'nor of what is taken back to be done again');
    }

    public function test_a_withdrawal_that_stops_after_the_seat_leaves_nobody_outside_in_charge(): void
    {
        $open = $this->todo(['assignee_id' => $this->other->getKey()]);
        Diary::factory()->create(['member_id' => $this->other->getKey()]);
        $this->mock(DeleteDiary::class)->shouldReceive('purge')->andThrow(new RuntimeException('stopped'));
        try {
            app(WithdrawMember::class)($this->other);
            $this->fail('It went through, so nothing was tried.');
        } catch (RuntimeException) {
        }
        $this->assertNotNull($this->other->fresh());
        $this->assertNull($open->refresh()->assignee_id);
    }

    public function test_what_a_withdrawn_member_wrote_and_did_stays_with_the_group(): void
    {
        $todo = $this->todo(['assignee_id' => $this->other->getKey(), 'done_at' => now(), 'done_by_id' => $this->other->getKey()]);
        app(WithdrawMember::class)($this->other);

        $shown = $this->props($this->member, $this->path())['list']['todos'][0];
        $this->assertSame([$todo->getKey(), null, null, null, true], [$shown['id'], $shown['author'], $shown['assignee'], $shown['doneBy'], $shown['done']]);
    }

    public function test_the_people_to_choose_from_are_the_members_but_the_reader(): void
    {
        $this->other->update(['name' => 'Sakura']);
        $found = $this->actingAs($this->member)->getJson($this->path('/people'))->assertOk()->json();
        $this->assertSame(['people' => [['id' => $this->other->getKey(), 'name' => 'Sakura', 'isAi' => false]], 'more' => false], $found);
        $this->assertSame([], $this->actingAs($this->member)->getJson($this->path('/people?q=zzz'))->json('people'));
        $this->actingAs($this->member)->getJson($this->path('/people?q[]=x'))->assertOk();
    }

    public function test_classic_is_sent_to_the_groups_page(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        $this->actingAs($this->member)->get($this->path())->assertRedirect("/groups/{$this->group->getKey()}");
    }
}
