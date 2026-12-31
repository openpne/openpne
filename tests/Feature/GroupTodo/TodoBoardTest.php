<?php

declare(strict_types=1);

namespace Tests\Feature\GroupTodo;

use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Models\Todo;
use App\Models\TodoList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Which list a page opens on, the order put by hand, and what an open page hears of the others' changes. */
class TodoBoardTest extends TestCase
{
    use RefreshDatabase;

    private const COOKIE = 'openpne-todo-list';

    private Group $group;

    private Member $member;

    private TodoList $first;

    private TodoList $second;

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'modern_default']);
        $this->member = Member::factory()->create();
        $this->group = $this->groupOf($this->member);
        [$this->first, $this->second] = TodoList::factory()->count(2)->create(['group_id' => $this->group->getKey()])->all();
        $this->actingAs($this->member);
    }

    private function groupOf(Member $member): Group
    {
        $group = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);

        return $group;
    }

    /** @return list<Todo> */
    private function todos(?TodoList $list, string ...$titles): array
    {
        return array_map(fn (string $title): Todo => $list === null
            ? Todo::factory()->ownOf($this->member)->create(['title' => $title])
            : Todo::factory()->create(['todo_list_id' => $list->getKey(), 'title' => $title]), $titles);
    }

    /** @param  list<Todo|TodoList>  $of */
    private function ids(array $of): array
    {
        return ['ids' => array_map(static fn (Todo|TodoList $one): int => (int) $one->getKey(), $of)];
    }

    /** @return list<string> */
    private function titles(?TodoList $list): array
    {
        $props = $this->page($list === null ? '/todo/own' : "/todo/lists/{$list->getKey()}");

        return array_column($props[$list === null ? 'mine' : 'list']['todos'], 'title');
    }

    /** @return array<string, mixed> */
    private function page(string $url): array
    {
        return $this->props($this->get($url)->assertOk());
    }

    /** @return array<string, mixed> */
    private function props(TestResponse $response): array
    {
        return $response->original->getData()['page']['props'];
    }

    private function path(string $rest = ''): string
    {
        return "/groups/{$this->group->getKey()}/todo{$rest}";
    }

    public function test_what_was_put_in_order_stands_in_it_and_what_comes_new_above(): void
    {
        [$milk, $eggs, $bread] = $this->todos($this->first, 'Milk', 'Eggs', 'Bread');
        $this->assertSame(['Bread', 'Eggs', 'Milk'], $this->titles($this->first));

        $this->post($this->path("/lists/{$this->first->getKey()}/order"), $this->ids([$eggs, $milk, $bread]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['Eggs', 'Milk', 'Bread'], $this->titles($this->first));

        $this->todos($this->first, 'Tea', 'Salt');
        $this->assertSame(['Salt', 'Tea', 'Eggs', 'Milk', 'Bread'], $this->titles($this->first));

        // Bought and wanted again, it is back where it was: the order may be that of the shop.
        $this->post("/todo/{$milk->getKey()}/done", ['done' => true]);
        $this->post("/todo/{$milk->getKey()}/done", ['done' => false]);
        $this->assertSame(['Salt', 'Tea', 'Eggs', 'Milk', 'Bread'], $this->titles($this->first));

        // Of those that are left the others are put round, and it still comes back to its own place.
        $this->post("/todo/{$eggs->getKey()}/done", ['done' => true]);
        $this->post($this->path("/lists/{$this->first->getKey()}/order"), $this->ids([$bread, $milk]));
        $this->post("/todo/{$eggs->getKey()}/done", ['done' => false]);
        $this->assertSame(['Salt', 'Tea', 'Eggs', 'Bread', 'Milk'], $this->titles($this->first));
        $this->post($this->path("/lists/{$this->first->getKey()}/order"), $this->ids([$milk, $bread]));

        // A star and a day come first whatever the order.
        $bread->update(['due_date' => '2027-01-09']);
        $milk->update(['is_starred' => true]);
        $this->assertSame(['Milk', 'Bread', 'Salt', 'Tea', 'Eggs'], $this->titles($this->first));
        $this->first->update(['is_plain' => true]);
        $this->assertSame(['Milk', 'Salt', 'Tea', 'Eggs', 'Bread'], $this->titles($this->first), 'but a day that a plain list does not show');

        // On another list it is new.
        $this->todos($this->second, 'Dig');
        $this->post($this->path("/lists/{$this->second->getKey()}/order"), $this->ids([$this->second->todos()->sole()]));
        $this->post("/todo/{$eggs->getKey()}/edit", ['list' => $this->second->getKey()])->assertSessionHasNoErrors();
        $this->assertSame(['Eggs', 'Dig'], $this->titles($this->second));
    }

    public function test_what_was_there_before_the_update_keeps_its_order(): void
    {
        $this->todos($this->first, 'Milk', 'Eggs', 'Bread');
        (require database_path('migrations/2027_01_21_000001_let_todos_be_put_in_order.php'))->up();
        $this->todos($this->first, 'Tea');
        $this->assertSame(['Tea', 'Milk', 'Eggs', 'Bread'], $this->titles($this->first));
    }

    public function test_an_order_reaches_no_further_than_its_list(): void
    {
        [$milk, $eggs] = $this->todos($this->first, 'Milk', 'Eggs');
        [$dig] = $this->todos($this->second, 'Dig');
        [$own] = $this->todos(null, 'Dentist');
        $foreign = TodoList::factory()->create();
        [$theirs] = $this->todos($foreign, 'Theirs');

        $this->post($this->path("/lists/{$this->first->getKey()}/order"), $this->ids([$theirs, $dig, $own, $milk, $eggs]))->assertSessionHasNoErrors();
        $this->assertSame([1, 2], [$milk->refresh()->position, $eggs->refresh()->position]);
        $this->post($this->path("/lists/{$foreign->getKey()}/order"), $this->ids([$theirs]))->assertSessionHas('error');
        $this->post('/todo/order', $this->ids([$theirs, $dig]))->assertSessionHasNoErrors();
        $this->post($this->path('/lists/order'), $this->ids([$foreign]))->assertSessionHasNoErrors();
        $this->assertSame([0, 0, 0, 0], [$theirs->refresh()->position, $dig->refresh()->position, $own->refresh()->position, $foreign->refresh()->position]);

        foreach ([[], ['ids' => 'x'], ['ids' => [1, 1]], ['ids' => [['a']]], ['ids' => ['a' => 1]]] as $sent) {
            $this->post('/todo/order', $sent)->assertSessionHasErrors();
        }
    }

    public function test_lists_and_a_members_own_are_put_in_order_too(): void
    {
        $this->post($this->path('/lists/order'), $this->ids([$this->second, $this->first]))->assertSessionHasNoErrors();
        $this->post($this->path('/lists'), ['name' => 'New'])->assertSessionHasNoErrors();
        $new = TodoList::query()->where('name', 'New')->sole();
        $expected = [$this->second->getKey(), $this->first->getKey(), $new->getKey()];
        $this->assertSame($expected, array_column($this->page($this->path())['lists'], 'id'));
        $this->assertSame($expected, array_column($this->page('/todo')['lists'], 'id'));
        $this->assertSame($expected, array_column($this->getJson($this->path('/lists'))->json('lists'), 'id'));

        [$a, $b] = $this->todos(null, 'A', 'B');
        $this->post('/todo/order', $this->ids([$a, $b]))->assertSessionHasNoErrors();
        $this->assertSame(['A', 'B'], $this->titles(null));
    }

    public function test_several_added_at_once_stand_as_they_were_sent(): void
    {
        $this->todos($this->first, 'Before');
        $this->from(url('/todo'))->post($this->path('/import'), ['list' => $this->first->getKey(), 'todos' => [['title' => 'Milk'], ['title' => 'Eggs'], ['title' => 'Bread']]])
            ->assertRedirect("/todo/lists/{$this->first->getKey()}");
        $this->assertSame(['Milk', 'Eggs', 'Bread', 'Before'], $this->titles($this->first));
    }

    public function test_the_page_opens_on_the_list_asked_for_or_the_last_one_open(): void
    {
        [$dig] = $this->todos($this->second, 'Dig');
        [$own] = $this->todos(null, 'Dentist');
        $elsewhere = TodoList::factory()->create(['group_id' => $this->groupOf($this->member)->getKey()]);
        $foreign = TodoList::factory()->create();
        $second = $this->second->getKey();
        $opened = fn (string $url): ?int => $this->page($url)['list']['id'] ?? null;

        $this->assertNull($opened('/todo'));
        $this->assertSame($this->first->getKey(), $opened($this->path()));
        $this->get("/todo/lists/{$second}")->assertCookie(self::COOKIE, (string) $second);
        $this->assertSame($second, $opened("/todo?todo={$dig->getKey()}"));
        $this->assertSame($second, $opened($this->path("?todo={$dig->getKey()}")));
        // None of these is on the group's page.
        foreach (["?todo={$own->getKey()}", '?todo[]=1', '?todo=9999999999999999999999', "/lists/{$elsewhere->getKey()}", "/lists/{$foreign->getKey()}", '/lists/0'] as $rest) {
            $this->assertSame($this->first->getKey(), $opened($this->path($rest)), $rest);
        }
        $this->assertNull($opened("/todo/lists/{$foreign->getKey()}"));

        $this->withCookie(self::COOKIE, (string) $second);
        $this->assertSame([$second, $second], [$opened('/todo'), $opened($this->path())]);
        $this->assertNull($opened("/todo?todo={$own->getKey()}"));
        $this->get('/todo/own')->assertCookie(self::COOKIE, 'own');
        $this->get($this->path())->assertCookie(self::COOKIE, (string) $second);
        $this->second->delete();
        $this->assertSame([null, $this->first->getKey()], [$opened('/todo'), $opened($this->path())]);
        $this->withCookie(self::COOKIE, (string) $foreign->getKey());
        $this->assertNull($opened('/todo'));
    }

    public function test_a_page_has_the_address_of_the_list_on_it_whatever_led_there(): void
    {
        [$dig] = $this->todos($this->second, 'Dig');
        $address = fn (string $url): string => $this->get($url)->assertOk()->original->getData()['page']['url'];
        [$first, $second, $todo] = [$this->first->getKey(), $this->second->getKey(), $dig->getKey()];

        $this->assertSame('/todo/own', $address('/todo'));
        $this->assertSame($this->path("/lists/{$first}"), $address($this->path()));
        $this->assertSame("/todo/lists/{$second}#todo-{$todo}", $address("/todo?todo={$todo}"));
        $this->assertSame($this->path("/lists/{$second}#todo-{$todo}"), $address($this->path("?todo={$todo}")));
        // Deleted by another member, it is not the one the page now shows.
        $this->second->delete();
        $this->assertSame($this->path("/lists/{$first}"), $address($this->path("/lists/{$second}")));
        $this->first->delete();
        $this->assertSame($this->path(), $address($this->path()));
        $this->assertSame('/groups', $address('/groups'), 'and the next page has its own');
    }

    public function test_a_list_just_made_is_opened_where_it_was_made(): void
    {
        $this->from(url('/todo/own'))->post($this->path('/lists'), ['name' => 'Food']);
        $made = TodoList::query()->where('name', 'Food')->sole();
        $this->from(url('/todo/own'))->post($this->path('/lists'), ['name' => 'Toys'])->assertRedirect('/todo/lists/'.($made->getKey() + 1));
        $this->from(url($this->path()))->post($this->path('/lists'), ['name' => 'Books'])->assertRedirect($this->path('/lists/'.($made->getKey() + 2)));
    }

    public function test_an_open_page_hears_of_what_anybody_changes_there(): void
    {
        [$milk] = $this->todos($this->first, 'Milk', 'Eggs');
        [$dig] = $this->todos($this->second, 'Dig');
        [$own] = $this->todos(null, 'Dentist');
        $list = $this->first->getKey();
        $asked = [
            'group' => "group={$this->group->getKey()}&list={$list}",
            'all' => "list={$list}",
            'mine' => '',
        ];
        $marks = fn (): array => array_map(fn (string $query): ?string => $this->getJson("/todo/mark?{$query}")->assertOk()->json('mark'), $asked);
        $before = $marks();
        $this->assertSame($before, ['group' => $this->page($this->path("/lists/{$list}"))['mark'], 'all' => $this->page("/todo/lists/{$list}")['mark'], 'mine' => $this->page('/todo/own')['mark']]);
        $this->assertSame($before, $marks());

        $changed = function (array $where, callable $change) use (&$before, $marks): void {
            $change();
            $after = $marks();
            $this->assertSame($where, array_keys(array_diff_assoc($after, $before)));
            $before = $after;
        };
        $changed(['group', 'all', 'mine'], fn () => $milk->update(['done_at' => now(), 'done_by_id' => $this->member->getKey()]));
        $changed(['group', 'all'], fn () => $milk->update(['title' => 'Oat milk', 'done_at' => now()->addMinute()]));
        $changed(['group', 'all'], fn () => $milk->update(['note' => 'The big one']));
        $changed(['group', 'all'], fn () => $this->first->todos()->whereNull('done_at')->sole()->update(['is_starred' => true]));
        $changed([], fn () => $dig->update(['title' => 'Dig deeper']));
        $changed(['all', 'mine'], fn () => $dig->update(['assignee_id' => $this->member->getKey()]));
        $changed(['mine'], fn () => $own->update(['title' => 'Dentist, 3 pm']));
        $changed(['group', 'all', 'mine'], fn () => $this->second->update(['name' => 'Beds']));

        $this->first->delete();
        $this->assertNull($this->getJson("/todo/mark?list={$list}")->assertOk()->json('mark'));
        $this->actingAs(Member::factory()->create())->getJson("/todo/mark?group={$this->group->getKey()}")->assertNotFound();
        $this->getJson("/todo/mark?list={$this->second->getKey()}")->assertOk()->assertJson(['mark' => null]);
    }
}
