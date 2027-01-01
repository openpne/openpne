<?php

declare(strict_types=1);

namespace Tests\Feature\SentOnce;

use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DirectMessage;
use App\Models\Group;
use App\Models\GroupCalendarEntry;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\McpWrite;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Models\Todo;
use App\Models\TodoList;
use App\Support\Feature;
use App\Support\SentOnce;
use App\Support\SnsSettingKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\TestCase;

/** An answer lost on the way leaves the member with nothing but to send the form again (docs/internals/feature-modules.md, "Sent once"). */
class FormSentAgainTest extends TestCase
{
    use RefreshDatabase;

    /** Limited like what makes a post, and without SentOnce: sent again, it does no more. */
    private const NEED_NO_KEY = [
        // An edit, or one value set over what was there.
        'diary.update', 'timeline.update', 'group.topics.update', 'group.events.update', 'group.talk.update', 'group.calendar.update',
        'group.calendar.own.update', 'group.todo.update', 'group.todo.lists.update', 'member.avatar.update', 'member.cover.update',
        'member.profile.update', 'group.cover.update', 'message.draft.update',
        // One day of a repeating entry, which has one exception at most.
        'group.calendar.change_day', 'group.calendar.own.change_day', 'group.calendar.skip', 'group.calendar.own.skip',
        // A message has one of each, and an event one of each person or name.
        'group.calendar.store_from_message', 'group.todo.store_from_message',
        'group.events.participation.store', 'group.events.participation.delete', 'group.events.waiting.store', 'group.events.waiting.delete',
        'group.events.non_members.store', 'group.events.non_members.delete',
        // The name of a group is its own.
        'group.save',
        // A second one is seen by who made it alone, in the list the form stands on, and taken away there.
        'upload_file.store', 'group.stickers.store',
    ];

    private Member $me;

    private Member $other;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake((string) config('filesystems.default'));
        config(['openpne.throttle.posting' => 0, 'openpne.throttle.direct_message' => 0]);
        foreach ([Feature::Diary, Feature::DirectMessage, Feature::GroupTopic, Feature::GroupEvent, Feature::GroupTalk, Feature::Timeline, Feature::GroupCalendar, Feature::GroupTodo] as $feature) {
            $this->setSnsSetting($feature->settingKey(), true);
        }
        $this->travelTo('2027-01-04 03:00:00');
        [$this->me, $this->other] = Member::factory()->count(2)->create()->all();
        $this->group = Group::factory()->create();
        foreach ([$this->me, $this->other] as $member) {
            GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $member->getKey()]);
        }
        $this->actingAs($this->me);
    }

    /** @return array{string, array<string, mixed>, class-string<Model>} the address, what is sent, and what it makes */
    private function form(string $route): array
    {
        $group = $this->group->getKey();
        $by = ['group_id' => $group, 'member_id' => $this->other->getKey()];
        $day = ['title' => 'Camp', 'start' => '2027-01-05', 'end' => '2027-01-05'];

        return match ($route) {
            'diary.store' => ['/diary/create', ['title' => 'T', 'body' => 'B', 'visibility' => 1, 'images' => [UploadedFile::fake()->image('a.png', 20, 20)]], Diary::class],
            'diary.comment.store' => ['/diary/'.Diary::factory()->create(['member_id' => $this->other->getKey(), 'visibility' => 1])->getKey().'/comment/create', ['body' => 'c'], DiaryComment::class],
            'timeline.store' => ['/timeline/create', ['body' => 'hello', 'visibility' => 1], TimelinePost::class],
            'timeline.reply.store' => ['/timeline/'.TimelinePost::factory()->create(['member_id' => $this->other->getKey(), 'visibility' => 1])->getKey().'/reply', ['body' => 'r'], TimelinePost::class],
            'group.topics.store' => ["/groups/{$group}/topics", ['name' => 'T', 'body' => 'B'], GroupTopic::class],
            'group.topics.comment.store' => ['/topics/'.GroupTopic::factory()->create($by)->getKey().'/comments', ['body' => 'c'], GroupTopicComment::class],
            'group.events.store' => ["/groups/{$group}/events", ['name' => 'T', 'body' => 'B', 'open_date' => '2027-02-01', 'open_date_comment' => '', 'area' => 'Park'], GroupEvent::class],
            'group.events.comment.store' => ['/events/'.GroupEvent::factory()->create([...$by, 'open_date' => '2027-02-01', 'application_deadline' => null, 'capacity' => null])->getKey().'/comments', ['body' => 'I come'], GroupEventComment::class],
            'group.talk.store' => ["/groups/{$group}/talk", ['body' => 'ok'], GroupMessage::class],
            'message.compose.store' => ['/message/sendToFriend', ['to' => $this->other->getKey(), 'subject' => 's', 'body' => 'b'], DirectMessage::class],
            'message.chat.store' => ["/messages/{$this->other->getKey()}", ['body' => 'hi'], DirectMessage::class],
            'group.calendar.store' => ["/groups/{$group}/calendar", $day, GroupCalendarEntry::class],
            'group.calendar.own.store' => ['/calendar', $day, GroupCalendarEntry::class],
            'group.todo.store' => ["/groups/{$group}/todo", ['title' => 'Hall', 'list' => TodoList::factory()->create(['group_id' => $group])->getKey()], Todo::class],
            'group.todo.own.store' => ['/todo', ['title' => 'Dentist'], Todo::class],
            'group.todo.import' => ["/groups/{$group}/todo/import", ['name' => 'Trip', 'todos' => [['title' => 'Tent'], ['title' => 'Food']]], Todo::class],
            'group.todo.own.import' => ['/todo/import', ['todos' => [['title' => 'Tent'], ['title' => 'Food']]], Todo::class],
            'group.todo.lists.store' => ["/groups/{$group}/todo/lists", ['name' => 'Trip'], TodoList::class],
        };
    }

    /** @return array<string, array{string}> */
    public static function forms(): array
    {
        $routes = [
            'diary.store', 'diary.comment.store', 'timeline.store', 'timeline.reply.store', 'group.topics.store', 'group.topics.comment.store',
            'group.events.store', 'group.events.comment.store', 'group.talk.store', 'message.compose.store', 'message.chat.store', 'group.calendar.store',
            'group.calendar.own.store', 'group.todo.store', 'group.todo.own.store', 'group.todo.import', 'group.todo.own.import', 'group.todo.lists.store',
        ];

        return array_combine($routes, array_map(static fn (string $route): array => [$route], $routes));
    }

    /** A new form that makes something goes through SentOnce and is tried here, or is said above to need none. */
    public function test_every_form_that_makes_a_post_is_tried_here(): void
    {
        $limited = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RoutingRoute $route): bool => in_array('POST', $route->methods(), true) && array_intersect($route->gatherMiddleware(), ['throttle:posting', 'throttle:direct-message-send']) !== []);
        $keyed = $limited->filter(static function (RoutingRoute $route): bool {
            [$class, $method] = explode('@', $route->getActionName().'@__invoke');

            return collect(new ReflectionMethod($class, $method)->getParameters())->contains(fn ($one): bool => $one->getType() instanceof ReflectionNamedType && $one->getType()->getName() === SentOnce::class);
        });

        $this->assertEqualsCanonicalizing(array_keys(self::forms()), $keyed->map->getName()->values()->all());
        $this->assertEqualsCanonicalizing(self::NEED_NO_KEY, $limited->map->getName()->diff($keyed->map->getName())->values()->all());
    }

    #[DataProvider('forms')]
    public function test_a_form_sent_again_is_written_once_and_answered_as_the_first_time(string $route): void
    {
        [$address, $sent, $makes] = $this->form($route);
        $before = $makes::query()->count();
        $key = bin2hex(random_bytes(16));

        $first = $this->send($address, $sent, $key);
        $this->assertTrue($first->isRedirection() || $first->isSuccessful(), (string) $first->getStatusCode());
        $first->assertSessionHasNoErrors();
        $once = $makes::query()->count();
        $this->assertGreaterThan($before, $once);

        $this->travel(40)->seconds();
        $again = $this->send($address, $sent, $key);
        $this->assertSame($once, $makes::query()->count());
        $again->assertSessionHasNoErrors();
        $this->assertSame($first->getStatusCode(), $again->getStatusCode());
        $this->assertSame($first->headers->get('Location'), $again->headers->get('Location'));

        // The next one of the same words has a key of its own.
        $this->send($address, $sent, bin2hex(random_bytes(16)));
        $this->assertGreaterThan($once, $makes::query()->count());
    }

    /** A worker that stays keeps the dispatcher and makes the service anew for each request. */
    public function test_a_process_that_serves_many_requests_listens_once(): void
    {
        $listeners = static fn (): int => count(Event::getRawListeners()['eloquent.created: '.TimelinePost::class] ?? []);
        $this->send('/timeline/create', ['body' => 'one', 'visibility' => 1], bin2hex(random_bytes(16)));
        $once = $listeners();
        $this->assertGreaterThan(0, $once);

        $this->app->forgetInstance(SentOnce::class);
        $key = bin2hex(random_bytes(16));
        $this->send('/timeline/create', ['body' => 'two', 'visibility' => 1], $key);

        $this->assertSame($once, $listeners());
        $this->assertSame(1, McpWrite::query()->where('made_id', TimelinePost::query()->max('id'))->count(), 'the new one was told');
    }

    #[DataProvider('forms')]
    public function test_of_two_at_once_the_one_written_first_stands(string $route): void
    {
        [$address, $sent, $makes] = $this->form($route);
        $key = bin2hex(random_bytes(16));
        $this->send($address, $sent, $key);
        $rows = fn (): array => array_map(static fn (string $class): int => $class::query()->count(), [Diary::class, DiaryComment::class, TimelinePost::class, GroupTopic::class, GroupTopicComment::class, GroupEvent::class, GroupEventComment::class, GroupMessage::class, DirectMessage::class, GroupCalendarEntry::class, Todo::class, TodoList::class]);
        $once = $rows();

        // The look before the write saw nothing yet: only the record made with the post is left to tell.
        $looks = 0;
        McpWrite::retrieved(function (McpWrite $row) use (&$looks): void {
            if ($looks++ === 0) {
                $row->created_at = now()->subDay();
            }
        });
        $this->send($address, $sent, $key)->assertSessionHasNoErrors();

        $this->assertGreaterThan(1, $looks);
        $this->assertSame($once, $rows());
    }

    public function test_the_key_of_a_classic_form_that_back_brought_back_does_not_swallow_other_words(): void
    {
        $key = bin2hex(random_bytes(16));
        foreach (['one', 'two', 'two'] as $body) {
            $this->post('/timeline/create', ['body' => $body, 'visibility' => 1, SentOnce::FIELD => $key])->assertRedirect();
        }

        $this->assertSame(['one', 'two'], TimelinePost::query()->orderBy('id')->pluck('body')->all());
    }

    public function test_another_picture_is_another_post(): void
    {
        $key = bin2hex(random_bytes(16));
        foreach ([20, 21] as $width) {
            $this->send('/diary/create', ['title' => 'T', 'body' => 'B', 'visibility' => 1, 'images' => [UploadedFile::fake()->image('a.png', $width, 20)]], $key);
        }

        $this->assertSame(2, Diary::query()->count());
    }

    public function test_another_members_key_is_another_post(): void
    {
        $key = bin2hex(random_bytes(16));
        $this->send('/todo', ['title' => 'x'], $key);
        $this->actingAs($this->other);
        $this->send('/todo', ['title' => 'x'], $key);

        $this->assertSame(2, Todo::query()->count());
    }

    public function test_one_deleted_since_or_long_ago_is_written_anew(): void
    {
        $key = bin2hex(random_bytes(16));
        $this->send('/todo', ['title' => 'x'], $key);
        Todo::query()->sole()->delete();
        $this->send('/todo', ['title' => 'x'], $key);
        $this->assertSame(1, Todo::query()->count());

        $this->travel(SentOnce::MINUTES)->minutes();
        $this->send('/todo', ['title' => 'x'], $key);
        $this->assertSame(2, Todo::query()->count());
    }

    public function test_a_sign_up_sent_again_is_not_taken_back(): void
    {
        [$address, $sent] = $this->form('group.events.comment.store');
        $key = bin2hex(random_bytes(16));

        $this->send($address, $sent, $key);
        $this->send($address, $sent, $key);

        $this->assertTrue(GroupEvent::query()->sole()->isParticipant($this->me));
    }

    /** What the member did with it since leaves the row there. */
    public function test_a_draft_deleted_changed_or_sent_since_is_saved_again(): void
    {
        $form = ['to' => $this->other->getKey(), 'subject' => 's', 'body' => 'first', 'action' => 'draft'];
        foreach ([
            fn (DirectMessage $draft) => $this->post('/message/bulk', ['box' => 'draft', 'action' => 'delete', 'ids' => [$draft->getKey()]]),
            fn (DirectMessage $draft) => $this->post("/message/edit/{$draft->getKey()}", ['subject' => 's', 'body' => 'other', 'action' => 'draft']),
            fn (DirectMessage $draft) => $this->post("/message/edit/{$draft->getKey()}", ['subject' => 's', 'body' => 'first']),
        ] as $since) {
            $key = bin2hex(random_bytes(16));
            $this->send('/message/sendToFriend', $form, $key);
            $since(DirectMessage::query()->latest('id')->firstOrFail())->assertRedirect()->assertSessionHasNoErrors();
            $before = DirectMessage::query()->count();
            $this->send('/message/sendToFriend', $form, $key);

            $this->assertSame($before + 1, DirectMessage::query()->count());
            $this->assertTrue(DirectMessage::query()->latest('id')->firstOrFail()->is_draft);
        }
    }

    public function test_joining_by_the_form_of_before_after_leaving_joins(): void
    {
        [$address] = $this->form('group.events.comment.store');
        $key = bin2hex(random_bytes(16));
        $event = GroupEvent::query()->sole();

        $this->send($address, ['body' => 'in', 'participate' => 1], $key);
        $this->send($address, ['body' => 'out', 'cancel' => 1], bin2hex(random_bytes(16)));
        $this->assertFalse($event->isParticipant($this->me));
        $this->send($address, ['body' => 'in', 'participate' => 1], $key);

        $this->assertTrue($event->isParticipant($this->me));
    }

    public function test_a_to_do_done_since_is_written_anew(): void
    {
        $key = bin2hex(random_bytes(16));
        $this->send('/todo', ['title' => 'Milk'], $key);
        $this->post('/todo/'.Todo::query()->sole()->getKey().'/done', ['done' => true]);
        $this->assertNotNull(Todo::query()->sole()->done_at);
        $this->send('/todo', ['title' => 'Milk'], $key);

        $this->assertSame(2, Todo::query()->count());
    }

    public function test_a_form_without_a_key_or_with_an_odd_one_is_written_as_ever(): void
    {
        foreach ([null, '', 'x', ['x']] as $key) {
            $this->post('/todo', ['title' => 'x'] + ($key === null ? [] : [SentOnce::FIELD => $key]))->assertRedirect();
        }

        $this->assertSame(4, Todo::query()->count());
        $this->assertSame(0, McpWrite::query()->count());
    }

    public function test_every_form_of_a_classic_page_has_a_key_and_a_guests_has_none(): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, 'classic_only');
        $page = (string) $this->get('/diary/new')->assertOk()->getContent();
        preg_match_all('/name="_send_key" value="([0-9a-f]{32})"/', $page, $keys);
        $this->assertSame(substr_count($page, 'name="_token"'), count(array_unique($keys[1])));
        $this->assertNotEmpty($keys[1]);

        auth()->guard('member')->logout();
        $this->assertStringNotContainsString(SentOnce::FIELD, (string) $this->get('/login')->getContent());
    }

    /** @param  array<string, mixed>  $sent */
    private function send(string $address, array $sent, string $key): TestResponse
    {
        return $this->post($address, $sent, [SentOnce::HEADER => $key, ...(str_starts_with($address, '/messages/') ? ['Accept' => 'application/json'] : [])]);
    }
}
