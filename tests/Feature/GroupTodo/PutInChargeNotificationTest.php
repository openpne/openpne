<?php

declare(strict_types=1);

namespace Tests\Feature\GroupTodo;

use App\Features\GroupTodo\Actions\ImportTodos;
use App\Features\GroupTodo\Data\ImportedTodo;
use App\Features\Notifications\NotificationPreview;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Models\Todo;
use App\Models\TodoList;
use App\Notifications\GroupTodo\PutInChargeNotification;
use App\Notifications\Push\WebPushNudge;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use Illuminate\Foundation\Testing\RefreshDatabase;
use NotificationChannels\WebPush\WebPushChannel;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\FakesWebPushTransport;
use Tests\TestCase;

/** See docs/internals/group-todo.md, "In charge". */
class PutInChargeNotificationTest extends TestCase
{
    use FakesWebPushTransport;
    use RefreshDatabase;

    private Group $group;

    private Member $hana;

    private Member $ken;

    private TodoList $list;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('openpne.surface_mode', 'modern_default');

        $this->group = Group::factory()->create(['name' => 'Choir']);
        [$this->hana, $this->ken] = [$this->join('Hana'), $this->join('Ken')];
        $this->list = TodoList::factory()->create(['group_id' => $this->group->getKey()]);
    }

    private function join(string $name): Member
    {
        $member = Member::factory()->create(['name' => $name]);
        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $member->getKey()]);

        return $member;
    }

    /** @param  array<string, mixed>  $with */
    private function save(Member $by, ?Todo $todo, array $with): void
    {
        $this->actingAs($by)
            ->post($todo === null ? "/groups/{$this->group->getKey()}/todo" : "/todo/{$todo->getKey()}/edit", ['title' => 'Book the hall', 'list' => $this->list->getKey(), ...$with])
            ->assertSessionHasNoErrors();
    }

    public function test_who_is_put_in_charge_by_another_is_told_once_and_led_there(): void
    {
        $this->save($this->hana, null, ['assignee' => $this->ken->getKey(), 'due' => '2027-01-09']);
        $todo = Todo::query()->sole();
        $row = $this->ken->notifications()->sole();
        $this->assertSame(['kind' => 'group_todo_put_in_charge', 'todo_id' => $todo->getKey(), 'group_id' => $this->group->getKey(), 'by_id' => $this->hana->getKey(), 'reason' => null], $row->data);

        $this->save($this->hana, $todo, ['title' => 'Book the big hall', 'assignee' => $this->ken->getKey()]);
        $this->assertSame(1, $this->ken->notifications()->count());
        $this->assertSame(0, $this->hana->notifications()->count());

        $shown = $this->actingAs($this->ken)->get('/notifications')->inertiaProps('feed.data.0');
        $this->assertSame('Hana put you in charge of a to-do in Choir.', $shown['label']);
        $this->assertStringStartsWith('Book the big hall', $shown['excerpt']);
        $this->post("/notifications/{$row->getKey()}/open")->assertRedirect("/groups/{$this->group->getKey()}/todo?todo={$todo->getKey()}#todo-{$todo->getKey()}");
    }

    public function test_nobody_is_told_of_what_they_took_on_or_of_being_taken_off(): void
    {
        $this->save($this->ken, null, ['assignee' => $this->ken->getKey()]);
        $todo = Todo::query()->sole();
        $this->save($this->hana, $todo, ['assignee' => null]);
        $this->actingAs($this->ken)->post("/todo/{$todo->getKey()}/take");
        $this->assertSame($this->ken->getKey(), $todo->refresh()->assignee_id);

        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_many_given_at_once_make_one_row_for_each_member(): void
    {
        $mio = $this->join('Mio');
        app(ImportTodos::class)($this->hana, $this->list->setRelation('group', $this->group), [
            new ImportedTodo('a', assigneeId: $this->ken->getKey()), new ImportedTodo('b', assigneeId: $this->ken->getKey()),
            new ImportedTodo('c', assigneeId: $mio->getKey()), new ImportedTodo('d', assigneeId: $this->hana->getKey()), new ImportedTodo('e'),
        ]);

        $this->assertSame('several', $this->ken->notifications()->sole()->data['reason']);
        $this->assertNull($mio->notifications()->sole()->data['reason']);
        $this->assertSame(0, $this->hana->notifications()->count());
    }

    public function test_it_is_not_sent_once_it_is_done_given_on_or_turned_off(): void
    {
        $todo = Todo::factory()->create(['todo_list_id' => $this->list->getKey(), 'assignee_id' => $this->ken->getKey()]);
        $notice = new PutInChargeNotification([$todo->getKey()], (int) $this->group->getKey(), (int) $this->hana->getKey());
        $this->assertTrue($notice->shouldSend($this->ken, 'database'));

        $todo->update(['done_at' => now()]);
        $this->assertFalse($notice->shouldSend($this->ken, 'database'));
        $todo->update(['done_at' => null, 'assignee_id' => $this->hana->getKey()]);
        $this->assertFalse($notice->shouldSend($this->ken, 'database'));
        $todo->update(['assignee_id' => $this->ken->getKey()]);
        GroupMember::query()->where('member_id', $this->ken->getKey())->delete();
        $this->assertFalse($notice->shouldSend($this->ken, 'database'));

        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->ken->getKey()]);
        $this->assertTrue($notice->shouldSend($this->ken, 'database'));
        $this->list->update(['is_plain' => true]);
        $this->assertFalse($notice->shouldSend($this->ken, 'database'));

        $this->ken->setNotificationSetting(NotificationKind::GroupTodoPutInCharge, NotificationChannel::Web, false);
        $this->assertSame([], $notice->via($this->ken));
    }

    public function test_the_push_is_not_sent_once_the_row_is_no_longer_true(): void
    {
        $this->configureVapid();
        $this->ken->updatePushSubscription('https://push.example.com/a', str_repeat('k', 87), str_repeat('a', 22), 'aes128gcm');
        $data = ['kind' => PutInChargeNotification::KIND, 'todo_id' => Todo::factory()->create(['todo_list_id' => $this->list->getKey(), 'assignee_id' => $this->ken->getKey()])->getKey(), 'group_id' => $this->group->getKey(), 'by_id' => $this->hana->getKey(), 'reason' => null];
        $push = fn (array $data): bool => (new WebPushNudge($data, (int) $this->hana->getKey()))->shouldSend($this->ken, WebPushChannel::class);
        $this->assertTrue($push($data));

        Todo::query()->sole()->update(['done_at' => now()]);
        $this->assertFalse($push($data));
        $this->assertTrue($push(['reason' => PutInChargeNotification::SEVERAL] + $data));
    }

    #[TestWith(['modern_default'])]
    #[TestWith(['classic_default'])]
    public function test_one_without_a_deadline_is_shown_and_opened(string $surface): void
    {
        $this->save($this->hana, null, ['title' => str_repeat('あ', 40), 'assignee' => $this->ken->getKey()]);
        config()->set('openpne.surface_mode', $surface);

        $this->actingAs($this->ken)->get('/notifications')->assertOk();
        $this->assertSame(str_repeat('あ', 27).'…', NotificationPreview::for($this->ken->notifications()->sole()->data, $this->ken)->excerpt());
        $this->post("/notifications/{$this->ken->notifications()->sole()->getKey()}/open")
            ->assertRedirect(($surface === 'classic_default' ? '/todo' : "/groups/{$this->group->getKey()}/todo").'?todo='.($id = Todo::query()->sole()->getKey()).'#todo-'.$id);
    }

    public function test_the_page_of_ones_own_marks_it_read(): void
    {
        $this->save($this->hana, null, ['assignee' => $this->ken->getKey()]);
        $this->actingAs($this->ken)->get('/todo')->assertOk();

        $this->assertSame(0, $this->ken->unreadNotifications()->count());
    }
}
