<?php

declare(strict_types=1);

namespace Tests\Feature\Reactions;

use App\Features\Diary\DiaryReactionSurface;
use App\Features\Group\BoardReactionSurface;
use App\Features\GroupTalk\TalkReactionSurface;
use App\Features\Notifications\ReactionRowActors;
use App\Features\Reactions\Actions\AddReaction;
use App\Features\Reactions\Actions\RemoveReaction;
use App\Features\Reactions\Events\ReactionAdded;
use App\Features\Reactions\Notifications\ReactionNotificationChannel;
use App\Features\Reactions\ReactionSurface;
use App\Features\Reactions\ReactionVocabulary;
use App\Features\Timeline\TimelineReactionSurface;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Models\Vendor\DatabaseNotification;
use App\Notifications\Diary\DiaryReactedNotification;
use App\Notifications\GroupEvent\EventReactedNotification;
use App\Notifications\GroupTalk\GroupTalkReactedNotification;
use App\Notifications\GroupTopic\TopicReactedNotification;
use App\Notifications\Reactions\ReactionReceivedNotification;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Notifications\Timeline\TimelineReactedNotification;
use App\Support\Feature;
use App\Support\Visibility;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesWebPushTransport;
use Tests\TestCase;

class ReactionNotificationTest extends TestCase
{
    use FakesWebPushTransport;
    use RefreshDatabase;

    private const QUERIES_PER_ROW = 4;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([Feature::Reactions, Feature::Diary, Feature::Timeline, Feature::Group, Feature::GroupTopic, Feature::GroupEvent, Feature::GroupTalk] as $feature) {
            $this->setSnsSetting($feature->settingKey(), true);
        }
    }

    /** @return array<string, array{0: string, 1: class-string<ReactionReceivedNotification>, 2: list<string>}> */
    public static function reactables(): array
    {
        return [
            'timeline post' => ['timelinePost', TimelineReactedNotification::class, ['post_id']],
            'timeline reply' => ['timelineReply', TimelineReactedNotification::class, ['post_id']],
            'diary' => ['diary', DiaryReactedNotification::class, ['diary_id']],
            'diary comment' => ['diaryComment', DiaryReactedNotification::class, ['diary_id', 'comment_id']],
            'topic' => ['groupTopic', TopicReactedNotification::class, ['topic_id']],
            'topic comment' => ['groupTopicComment', TopicReactedNotification::class, ['topic_id', 'comment_id']],
            'event' => ['groupEvent', EventReactedNotification::class, ['event_id']],
            'event comment' => ['groupEventComment', EventReactedNotification::class, ['event_id', 'comment_id']],
            'talk message' => ['groupMessage', GroupTalkReactedNotification::class, ['group_id', 'message_id']],
        ];
    }

    /** @param  list<string>  $targetKeys */
    #[DataProvider('reactables')]
    public function test_a_reaction_writes_one_row_for_the_author_that_opens_the_content(string $kind, string $class, array $targetKeys): void
    {
        $author = Member::factory()->create();
        [$content, $group] = $this->content($kind, $author);
        $reactor = $this->reactorFor($group);

        $this->react($reactor, $content);

        $row = $this->onlyRow($author);
        $this->assertSame($class, $row->type);
        $this->assertSame('reaction:'.$content->getMorphClass().':'.$content->getKey(), $row->aggregate_key);
        $this->assertSame(ReactionReceivedNotification::KIND, $row->data['kind']);
        $this->assertSame($reactor->getKey(), $row->data['reactor_id']);
        $this->assertSame(DB::table('reactions')->value('id'), $row->data['reaction_id']);
        foreach ($targetKeys as $key) {
            $this->assertArrayHasKey($key, $row->data);
        }
        if ($kind === 'timelineReply') {
            $this->assertSame($content->getKey(), $row->data['post_id'], 'the row names the reply that was reacted to, not its root');
        }

        $this->actingAs($author)->post("/notifications/{$row->getKey()}/open")->assertRedirect();
        $this->assertNotNull($row->refresh()->read_at);
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_a_second_reactor_replaces_the_row_with_a_fresh_unread_one(): void
    {
        $author = Member::factory()->create();
        $diary = $this->diary($author);
        [$first, $second] = Member::factory()->count(2)->create()->all();

        $this->react($first, $diary);
        $before = $this->onlyRow($author);
        $this->react($second, $diary);
        $after = $this->onlyRow($author);

        $this->assertNotSame($before->getKey(), $after->getKey(), 'an open of the old row must not spend the new one');
        $this->assertNull($after->read_at);
        $this->assertSame($second->getKey(), $after->data['reactor_id']);
    }

    public function test_a_second_emoji_from_the_same_member_brings_the_row_back_unread(): void
    {
        $author = Member::factory()->create();
        $diary = $this->diary($author);
        $reactor = Member::factory()->create();

        // The second emoji sorts after the first on the unique index, so a lookup without the emoji reads the older id.
        $this->react($reactor, $diary, ReactionVocabulary::all()[1]);
        $this->actingAs($author)->post('/notifications/read-all');
        $this->react($reactor, $diary, ReactionVocabulary::LIKE);

        $this->assertNull($this->onlyRow($author)->read_at);
        $this->assertSame(DB::table('reactions')->max('id'), $this->onlyRow($author)->data['reaction_id']);
    }

    public function test_a_queued_delivery_for_a_withdrawn_recipient_is_dropped_not_failed(): void
    {
        $author = Member::factory()->create();
        $job = new SendQueuedNotifications($author, new DiaryReactedNotification(1, 'diary', 1, 2), [ReactionNotificationChannel::class]);

        $this->assertTrue($job->deleteWhenMissingModels);
    }

    /** InnoDB picks read-all as the deadlock victim against a delivery replacing a row on the same unique index. */
    public function test_read_all_retries_a_deadlock(): void
    {
        $author = Member::factory()->create();
        $this->react(Member::factory()->create(), $this->diary($author));
        $thrown = false;
        $update = 'update '.DB::connection()->getQueryGrammar()->wrapTable('notifications');
        DB::beforeExecuting(function (string $sql) use (&$thrown, $update): void {
            if (! $thrown && str_starts_with($sql, $update)) {
                $thrown = true;
                throw new QueryException(DB::getDefaultConnection(), $sql, [], new \PDOException('Deadlock found when trying to get lock; try restarting transaction'));
            }
        });

        $this->actingAs($author)->post('/notifications/read-all')->assertRedirect();

        $this->assertTrue($thrown);
        $this->assertNotNull($this->onlyRow($author)->read_at);
    }

    public function test_a_reaction_after_the_row_was_read_brings_it_back_unread(): void
    {
        $author = Member::factory()->create();
        $diary = $this->diary($author);

        $this->react(Member::factory()->create(), $diary);
        $this->actingAs($author)->post('/notifications/read-all');
        $this->assertNotNull($this->onlyRow($author)->read_at);

        $this->react(Member::factory()->create(), $diary);

        $this->assertNull($this->onlyRow($author)->read_at);
    }

    public function test_re_reacting_after_a_withdrawal_brings_the_row_back_unread(): void
    {
        $author = Member::factory()->create();
        $diary = $this->diary($author);
        $reactor = Member::factory()->create();

        $this->react($reactor, $diary);
        $this->actingAs($author)->post('/notifications/read-all');
        $this->unreact($reactor, $diary);
        $this->react($reactor, $diary);

        $this->assertNull($this->onlyRow($author)->read_at);
    }

    public function test_separate_contents_keep_separate_rows(): void
    {
        $author = Member::factory()->create();
        $reactor = Member::factory()->create();

        $this->react($reactor, $this->diary($author));
        $this->react($reactor, $this->diary($author));

        $this->assertSame(2, $author->notifications()->count());
    }

    public function test_an_older_or_repeated_delivery_changes_nothing(): void
    {
        $author = Member::factory()->create();
        $diary = $this->diary($author);
        $this->react(Member::factory()->create(), $diary);
        $this->react(Member::factory()->create(), $diary);
        [$older, $newer] = DB::table('reactions')->orderBy('id')->pluck('id')->all();
        $row = $this->onlyRow($author);

        foreach ([$older, $newer] as $reactionId) {
            $late = new DiaryReactedNotification((int) $reactionId, 'diary', (int) $diary->getKey(), (int) DB::table('reactions')->where('id', $reactionId)->value('member_id'));
            $late->id = (string) Str::uuid();
            app(ReactionNotificationChannel::class)->send($author, $late);
        }

        $this->assertSame($row->getKey(), $this->onlyRow($author)->getKey());
    }

    public function test_a_reaction_withdrawn_before_delivery_sends_nothing(): void
    {
        $author = Member::factory()->create();
        $diary = $this->diary($author);
        $reactor = Member::factory()->create();
        $this->withoutReactionListener(fn () => $this->react($reactor, $diary));
        $reactionId = (int) DB::table('reactions')->value('id');
        $this->unreact($reactor, $diary);

        $author->notify(new DiaryReactedNotification($reactionId, 'diary', (int) $diary->getKey(), (int) $reactor->getKey()));

        $this->assertSame(0, $author->notifications()->count());
    }

    public function test_withdrawing_a_reaction_touches_no_row_and_the_row_still_names_the_last_reactor(): void
    {
        $author = Member::factory()->create();
        $diary = $this->diary($author);
        $reactor = Member::factory()->create(['name' => 'Aoi']);
        $this->react($reactor, $diary);
        $row = $this->onlyRow($author);

        $this->unreact($reactor, $diary);

        $this->assertSame($row->getKey(), $this->onlyRow($author)->getKey());
        $this->assertNull($this->onlyRow($author)->read_at);
        $this->assertFeedRow($author, fn () => __(':name reacted to :object.', ['name' => 'Aoi', 'object' => __('your %diary%')]), 'Aoi');
    }

    /** @return array<string, array{0: Closure(Member, Member, Model): void}> */
    public static function refusals(): array
    {
        return [
            'own content' => [static function (Member $author, Member $reactor, Model $content): void {}],
            'author blocks reactor' => [static fn (Member $author, Member $reactor) => self::block($author, $reactor)],
            'reactor blocks author' => [static fn (Member $author, Member $reactor) => self::block($reactor, $author)],
            'author cannot log in' => [static fn (Member $author) => $author->forceFill(['is_login_rejected' => true])->save()],
            'author opted out' => [static fn (Member $author) => $author->setNotificationSetting(NotificationKind::ReactionReceived, NotificationChannel::Web, false)],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refused_delivery_writes_no_row(Closure $arrange): void
    {
        $author = Member::factory()->create();
        $diary = $this->diary($author);
        $reactor = str_contains((string) $this->dataName(), 'own') ? $author : Member::factory()->create();
        $arrange($author, $reactor, $diary);

        $this->react($reactor, $diary);

        $this->assertSame(0, $author->notifications()->count());
    }

    public function test_an_author_who_can_no_longer_see_the_content_gets_nothing(): void
    {
        $author = Member::factory()->create();
        [$message, $group] = $this->content('groupMessage', $author);
        $reactor = $this->reactorFor($group);
        GroupMember::query()->where('member_id', $author->getKey())->delete();

        $this->react($reactor, $message);

        $this->assertSame(0, $author->notifications()->count());
    }

    public function test_a_commenter_who_can_no_longer_see_the_diary_gets_nothing(): void
    {
        $commenter = Member::factory()->create();
        [$comment] = $this->content('diaryComment', $commenter);
        $comment->diary->update(['visibility' => Visibility::Private]);

        $this->react($comment->diary->member, $comment);

        $this->assertDatabaseCount('reactions', 1);
        $this->assertSame(0, $commenter->notifications()->count());
    }

    public function test_a_muted_room_stops_a_talk_reaction(): void
    {
        $author = Member::factory()->create();
        [$message, $group] = $this->content('groupMessage', $author);
        GroupMember::query()->where('member_id', $author->getKey())->update(['talk_notify_level' => 'mentions']);

        $this->react($this->reactorFor($group), $message);

        $this->assertSame(0, $author->notifications()->count());
    }

    public function test_a_reaction_while_muted_stays_unsent_after_unmuting(): void
    {
        $author = Member::factory()->create();
        [$message, $group] = $this->content('groupMessage', $author);
        GroupMember::query()->where('member_id', $author->getKey())->update(['talk_notify_level' => 'mentions']);
        $reactor = $this->reactorFor($group);

        Queue::fake();
        $this->react($reactor, $message);
        GroupMember::query()->where('member_id', $author->getKey())->update(['talk_notify_level' => null]);

        Queue::assertNothingPushed();
    }

    public function test_a_switched_off_unit_sends_nothing_and_hides_the_row(): void
    {
        $author = Member::factory()->create();
        $diary = $this->diary($author);
        $this->react(Member::factory()->create(), $diary);

        foreach ([Feature::Reactions, Feature::Diary] as $feature) {
            $this->setSnsSetting($feature->settingKey(), false);
            $this->actingOnModern($author)->get('/notifications')
                ->assertInertia(fn (AssertableInertia $page) => $page->where('feed.data', []));
            $this->setSnsSetting($feature->settingKey(), true);
        }

        $this->setSnsSetting(Feature::Reactions->settingKey(), false);
        $other = $this->diary($author);
        DB::table('reactions')->insert(['reactable_type' => 'diary', 'reactable_id' => $other->getKey(), 'member_id' => Member::factory()->create()->getKey(), 'emoji' => ReactionVocabulary::LIKE, 'created_at' => now()]);
        $author->notify(new DiaryReactedNotification((int) DB::table('reactions')->max('id'), 'diary', (int) $other->getKey(), (int) DB::table('reactions')->latest('id')->value('member_id')));

        $this->assertSame(1, $author->notifications()->count());
    }

    public function test_the_row_names_the_newest_counted_reactor_and_counts_the_others(): void
    {
        $author = Member::factory()->create();
        $diary = $this->diary($author);
        $first = Member::factory()->create(['name' => 'First']);
        $blocked = Member::factory()->create(['name' => 'Blocked']);
        $newest = Member::factory()->create(['name' => 'Newest']);

        $this->react($first, $diary);
        $this->react($first, $diary, ReactionVocabulary::all()[1]);
        $this->react($newest, $diary);
        $this->react($blocked, $diary);
        self::block($author, $blocked);

        $this->assertFeedRow($author, fn () => __(':name and 1 other reacted to :object.', ['name' => 'Newest', 'object' => __('your %diary%')]), 'Newest');

        $this->react(Member::factory()->create(['name' => 'Third']), $diary);
        $this->assertFeedRow($author, fn () => __(':name and :count others reacted to :object.', ['name' => 'Third', 'count' => 2, 'object' => __('your %diary%')]), 'Third');
    }

    /** Past SQLite's 999 bound parameters before 3.32, if any query binds per reactor. */
    public function test_five_hundred_reactors_render_with_blocks_either_way(): void
    {
        $author = Member::factory()->create();
        $diary = $this->diary($author);
        $reactors = Member::factory()->count(500)->create();
        // In chunks: the fixture itself must stay under SQLite 3.26's 999 bound parameters.
        foreach ($reactors->chunk(100) as $chunk) {
            DB::table('reactions')->insert($chunk->map(fn (Member $m): array => [
                'reactable_type' => 'diary', 'reactable_id' => $diary->getKey(), 'member_id' => $m->getKey(),
                'emoji' => ReactionVocabulary::LIKE, 'created_at' => now(),
            ])->values()->all());
        }
        $newest = Member::factory()->create(['name' => 'Newest']);
        $this->react($newest, $diary);
        self::block($author, $reactors[0]);
        self::block($reactors[1], $author);

        $this->assertFeedRow($author, fn () => __(':name and :count others reacted to :object.', ['name' => 'Newest', 'count' => 498, 'object' => __('your %diary%')]), 'Newest');
    }

    public function test_the_authors_own_reaction_is_neither_named_nor_counted(): void
    {
        $author = Member::factory()->create();
        $diary = $this->diary($author);
        $this->react(Member::factory()->create(['name' => 'Other']), $diary);
        $this->react($author, $diary);

        $this->assertFeedRow($author, fn () => __(':name reacted to :object.', ['name' => 'Other', 'object' => __('your %diary%')]), 'Other');
    }

    public function test_a_withdrawn_last_reactor_is_shown_as_withdrawn(): void
    {
        $author = Member::factory()->create();
        $diary = $this->diary($author);
        $reactor = Member::factory()->create();
        $this->react($reactor, $diary);
        $reactor->delete();

        $this->assertFeedRow($author, fn () => __(':name reacted to :object.', ['name' => __('%Withdrawn_member%'), 'object' => __('your %diary%')]), null);
    }

    public function test_a_blocked_reactor_with_nobody_else_leaves_a_nameless_row(): void
    {
        $author = Member::factory()->create();
        $diary = $this->diary($author);
        $reactor = Member::factory()->create();
        $this->react($reactor, $diary);
        self::block($reactor, $author);

        $this->assertFeedRow($author, fn () => __('Someone reacted to :object.', ['object' => __('your %diary%')]), null);
    }

    public function test_an_ai_account_of_a_blocked_member_is_neither_named_nor_counted(): void
    {
        $author = Member::factory()->create();
        $diary = $this->diary($author);
        $blocked = Member::factory()->create();
        $this->react(Member::factory()->create(['name' => 'Other']), $diary);
        $this->react(Member::factory()->aiAccount($blocked)->create(), $diary);
        self::block($author, $blocked);

        $this->assertFeedRow($author, fn () => __(':name reacted to :object.', ['name' => 'Other', 'object' => __('your %diary%')]), 'Other');
    }

    public function test_an_ai_account_does_not_see_a_reactor_who_blocks_its_owner(): void
    {
        $owner = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($owner)->create();
        $diary = $this->diary($aiAccount);
        $reactor = Member::factory()->create();
        $this->react($reactor, $diary);
        self::block($reactor, $owner);

        $row = $this->onlyRow($aiAccount);
        $this->assertTrue(ReactionRowActors::resolve(collect([$row]))[$row->getKey()]['hidden']);
    }

    public function test_an_author_who_lost_access_sees_only_the_stored_reactor(): void
    {
        $author = Member::factory()->create();
        [$message, $group] = $this->content('groupMessage', $author);
        $reactor = $this->reactorFor($group);
        $this->react($reactor, $message);
        $this->react($this->reactorFor($group), $message);
        $stored = Member::query()->findOrFail($this->onlyRow($author)->data['reactor_id']);
        GroupMember::query()->where('member_id', $author->getKey())->delete();

        $this->assertFeedRow($author, fn () => __(':name reacted to :object.', ['name' => $stored->name, 'object' => __('your message in the talk of :group', ['group' => $group->name])]), $stored->name);
    }

    public function test_a_commenter_who_can_no_longer_see_the_diary_learns_of_no_later_reactor(): void
    {
        $commenter = Member::factory()->create();
        [$comment] = $this->content('diaryComment', $commenter);
        $stored = Member::factory()->create();
        $this->react($stored, $comment);
        $comment->diary->update(['visibility' => Visibility::Private]);
        $this->react($comment->diary->member, $comment);

        $row = $this->onlyRow($commenter);
        $this->assertSame(['actorId' => $stored->getKey(), 'others' => 0, 'hidden' => false], ReactionRowActors::resolve(collect([$row]))[$row->getKey()]);
    }

    public function test_reading_the_talk_room_leaves_a_reaction_row_unread(): void
    {
        $author = Member::factory()->create();
        [$message, $group] = $this->content('groupMessage', $author);
        $this->react($this->reactorFor($group), $message);

        $this->actingAs($author)->postJson("/groups/{$group->getKey()}/talk/read", ['messageId' => $message->getKey()])->assertNoContent();

        $this->assertNull($this->onlyRow($author)->read_at);
        $this->actingOnModern($author)->post("/notifications/{$this->onlyRow($author)->getKey()}/open")
            ->assertRedirect("/groups/{$group->getKey()}/talk?m={$message->getKey()}");
    }

    public function test_opening_a_replaced_row_returns_to_the_feed_and_leaves_the_new_one_unread(): void
    {
        $author = Member::factory()->create();
        $diary = $this->diary($author);
        $this->react(Member::factory()->create(), $diary);
        $stale = $this->onlyRow($author)->getKey();
        $this->react(Member::factory()->create(), $diary);

        $this->actingAs($author)->post("/notifications/{$stale}/open")->assertRedirect('/notifications');

        $this->assertNull($this->onlyRow($author)->read_at);
    }

    /** The access check reads each row's content, its parent and the reader's membership; actors, counts and blocks stay one query each. */
    public function test_each_further_reaction_row_costs_a_bounded_number_of_queries(): void
    {
        $author = Member::factory()->create();
        $count = function () use ($author): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($author)->getJson('/notifications/center')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $kinds = ['timelinePost', 'timelineReply', 'diaryComment', 'groupTopicComment', 'groupEventComment', 'groupMessage', 'groupTopic', 'groupEvent'];
        $reactToEach = function () use ($author, $kinds): void {
            foreach ($kinds as $kind) {
                [$content, $group] = $this->content($kind, $author);
                $this->react($this->reactorFor($group), $content);
            }
        };

        // One row of each kind first: a kind's own reads are asked once a page however many rows it has.
        $reactToEach();
        $count();
        $oneOfEach = $count();
        $reactToEach();

        $this->assertLessThanOrEqual($oneOfEach + self::QUERIES_PER_ROW * count($kinds), $count());
    }

    public function test_a_reaction_is_never_pushed(): void
    {
        $this->configureVapid();
        $this->fakeWebPushTransport();
        $author = Member::factory()->create();
        $author->updatePushSubscription('https://push.example.com/a', str_repeat('k', 87), str_repeat('a', 22), 'aes128gcm');

        $this->react(Member::factory()->create(), $this->diary($author));

        $this->assertSame(1, $author->notifications()->count());
        $this->assertSame([], $this->pushesTo('https://push.example.com/a'));
    }

    public function test_the_settings_offer_the_kind_on_the_web_only(): void
    {
        $member = Member::factory()->create();

        $this->actingOnModern($member)->get('/member/config/notifications')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('form.groups', fn ($groups) => collect($groups)->firstWhere('key', 'reactions')['kinds'][0]['channels'] === ['web']));

        $this->actingAs($member)->post('/member/config/notifications', ['settings' => ['reaction_received' => ['mail' => '1']]])
            ->assertSessionHasErrors('settings.reaction_received');
        $this->assertFalse($member->fresh()->hasNotificationSetting(NotificationKind::ReactionReceived, NotificationChannel::Mail));

        $this->setSnsSetting(Feature::Reactions->settingKey(), false);
        $this->actingOnModern($member)->get('/member/config/notifications')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('form.groups', fn ($groups) => collect($groups)->firstWhere('key', 'reactions') === null));
    }

    public function test_the_classic_settings_form_offers_no_mail_box_for_the_kind(): void
    {
        $member = Member::factory()->create();
        $html = $this->actingAs($member)->get('/member/config?category=notification')->assertOk()->getContent();

        $this->assertStringContainsString('name="settings[reaction_received][web]"', $html);
        $this->assertStringNotContainsString('name="settings[reaction_received][mail]"', $html);
        $this->assertStringContainsString('name="settings[diary_new_post][mail]"', $html);
    }

    /** @param  Closure(): string  $label  evaluated after the request, in the locale it rendered */
    private function assertFeedRow(Member $recipient, Closure $label, ?string $actorName): void
    {
        $this->actingOnModern($recipient)->get('/notifications')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('feed.data.0.label', $label())
                ->where($actorName === null ? 'feed.data.0.actor' : 'feed.data.0.actor.name', $actorName)
                ->etc());

        config()->set('openpne.surface_mode', 'classic_default');
        $center = $this->actingAs($recipient)->get('/notifications/center')->assertOk()->getContent();
        $this->assertStringContainsString(e($label()), $center);
        $this->assertStringContainsString('alt="'.e($actorName ?? '').'"', $center);
        $this->assertStringContainsString(e($label()), $this->actingAs($recipient)->get('/notifications')->assertOk()->getContent());
    }

    private function actingOnModern(Member $viewer): static
    {
        config()->set('openpne.surface_mode', 'modern_default');

        return $this->actingAs($viewer);
    }

    private static function block(Member $blocker, Member $blocked): void
    {
        DB::table('member_blocks')->insert(['blocker_id' => $blocker->getKey(), 'blocked_id' => $blocked->getKey(), 'created_at' => now()]);
    }

    private function onlyRow(Member $member): DatabaseNotification
    {
        $rows = $member->notifications()->get();
        $this->assertCount(1, $rows);

        return $rows->first();
    }

    private function diary(Member $author): Diary
    {
        return Diary::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Members]);
    }

    /** @return array{0: Model, 1: ?Group} */
    private function content(string $kind, Member $author): array
    {
        $group = in_array($kind, ['groupTopic', 'groupTopicComment', 'groupEvent', 'groupEventComment', 'groupMessage'], true)
            ? Group::factory()->create()
            : null;
        if ($group !== null) {
            GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
        }
        $by = ['member_id' => $author->getKey()];

        $content = match ($kind) {
            'timelinePost' => TimelinePost::factory()->create($by),
            'timelineReply' => TimelinePost::factory()->replyTo(TimelinePost::factory()->create())->create($by),
            'diary' => $this->diary($author),
            'diaryComment' => DiaryComment::factory()->for(Diary::factory()->create(['visibility' => Visibility::Members]))->create($by + ['number' => 1]),
            'groupTopic' => GroupTopic::factory()->create($by + ['group_id' => $group->getKey()]),
            'groupTopicComment' => GroupTopicComment::factory()->create($by + ['group_topic_id' => GroupTopic::factory()->create(['group_id' => $group->getKey()])->getKey(), 'number' => 1]),
            'groupEvent' => GroupEvent::factory()->create($by + ['group_id' => $group->getKey()]),
            'groupEventComment' => GroupEventComment::factory()->create($by + ['group_event_id' => GroupEvent::factory()->create(['group_id' => $group->getKey()])->getKey(), 'number' => 1]),
            'groupMessage' => GroupMessage::factory()->create($by + ['group_id' => $group->getKey()]),
        };

        return [$content, $group];
    }

    private function reactorFor(?Group $group): Member
    {
        $reactor = Member::factory()->create();
        if ($group !== null) {
            GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $reactor->getKey()]);
        }

        return $reactor;
    }

    private function react(Member $member, Model $content, string $emoji = ReactionVocabulary::LIKE): void
    {
        app(AddReaction::class)($member, $content, $emoji, $this->surface($content));
    }

    private function unreact(Member $member, Model $content, string $emoji = ReactionVocabulary::LIKE): void
    {
        app(RemoveReaction::class)($member, $content, $emoji, $this->surface($content));
    }

    private function surface(Model $content): ReactionSurface
    {
        return match (true) {
            $content instanceof TimelinePost => new TimelineReactionSurface,
            $content instanceof Diary, $content instanceof DiaryComment => new DiaryReactionSurface,
            $content instanceof GroupMessage => new TalkReactionSurface,
            default => new BoardReactionSurface,
        };
    }

    private function withoutReactionListener(Closure $run): void
    {
        $dispatcher = app('events');
        $listeners = $dispatcher->getRawListeners()[ReactionAdded::class] ?? [];
        $dispatcher->forget(ReactionAdded::class);
        try {
            $run();
        } finally {
            foreach ($listeners as $listener) {
                $dispatcher->listen(ReactionAdded::class, $listener);
            }
        }
    }
}
