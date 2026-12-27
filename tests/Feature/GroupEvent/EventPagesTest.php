<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\Member;
use App\Support\BodyFormat;
use PHPUnit\Framework\Attributes\DataProvider;

/** What Modern's pages are given, for each reader who is given something else. Classic's are in EventClassicPagesTest. */
class EventPagesTest extends GroupEventTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->modern();
    }

    public function test_the_lists_carry_what_a_row_shows(): void
    {
        $this->group->update(['file_id' => File::factory()->create()->getKey()]);
        $author = $this->joined();
        $event = $this->event([
            'member_id' => $author->getKey(), 'name' => 'Walk',
            'open_date' => '2026-10-20', 'open_time' => '09:05', 'application_deadline' => '2026-10-19',
        ]);
        $event->participants()->attach([$author->getKey(), $this->joined()->getKey()]);
        $this->comment($event, $author);
        $this->event(['group_id' => Group::factory()->create()->getKey(), 'name' => 'Of a group not joined']);

        $board = $this->props($author, route('group.events.index', $this->group), 'group/event/index');
        $this->assertSame($this->group->getKey(), $board['group']['id']);
        $this->assertTrue($board['canPost']);
        $this->assertCount(1, $board['events']['data']);
        $row = $board['events']['data'][0];
        $this->assertSame(
            [$event->getKey(), 'Walk', 1, 2, $author->getKey(), '2026-10-20', '09:05'],
            [$row['id'], $row['name'], $row['commentCount'], $row['participantCount'], $row['author']['id'], $row['openDate'], $row['openTime']],
        );

        $onGroupPage = $this->props($author, route('group.show', $this->group), 'group/show')['recentEvents'][0];
        $this->assertSame([2, $author->name, '2026-10-20'], [$onGroupPage['participantCount'], $onGroupPage['author']['name'], $onGroupPage['openDate']]);

        $recent = $this->props($author, route('group.events.recent'), 'group/event/recent')['events'];
        $this->assertSame(['currentPage' => 1, 'lastPage' => 1, 'perPage' => 50, 'total' => 1], $recent['meta']);
        $row = $recent['data'][0];
        $this->assertSame(
            ['event', $event->getKey(), 1, 2, '2026-10-20', '09:05', $this->group->fresh()->image->thumbnailUrl(120, 120, square: true)],
            [$row['kind'], $row['id'], $row['commentCount'], $row['participantCount'], $row['openDate'], $row['openTime'], $row['group']['imageUrl']],
        );
    }

    public function test_the_page_of_a_list_is_taken_from_the_address(): void
    {
        GroupEvent::factory()->count(51)->create(['group_id' => $this->group->getKey(), 'member_id' => $this->joined()->getKey()]);

        $recent = $this->props($this->joined(), '/events?page=2', 'group/event/recent')['events'];

        $this->assertCount(1, $recent['data']);
        $this->assertSame([2, 2], [$recent['meta']['currentPage'], $recent['meta']['lastPage']]);
    }

    public function test_an_event_as_its_author_and_a_member_who_joined_it_see_it(): void
    {
        $author = $this->joined();
        $event = $this->event(['member_id' => $author->getKey(), 'open_date' => '2026-10-20', 'open_time' => '09:05', 'application_deadline' => '2026-10-19']);
        $event->participants()->attach($member = $this->joined());
        $comment = $this->comment($event, $author);
        $page = route('group.events.show', $event);

        $props = $this->props($author, $page, 'group/event/show');
        $this->assertSame(
            [$event->getKey(), '2026-10-20', '09:05', '2026-10-19', 1],
            [$props['event']['id'], $props['event']['openDate'], $props['event']['openTime'], $props['event']['applicationDeadline'], $props['event']['participantCount']],
        );
        $this->assertSame([1, $comment->getKey(), true], [$props['thread']['total'], $props['thread']['comments'][0]['id'], $props['thread']['comments'][0]['deletable']]);
        $this->assertSame(
            ['canComment' => true, 'canEdit' => true, 'canCopy' => true, 'canDelete' => true, 'joinPending' => false, 'isParticipant' => false, 'roster' => 'open', 'isFull' => false],
            $this->standing($props),
        );

        $props = $this->props($member, $page, 'group/event/show');
        $this->assertFalse($props['thread']['comments'][0]['deletable']);
        $this->assertSame(
            ['canComment' => true, 'canEdit' => false, 'canCopy' => true, 'canDelete' => false, 'joinPending' => false, 'isParticipant' => true, 'roster' => 'open', 'isFull' => false],
            $this->standing($props),
        );
    }

    public function test_an_event_as_a_sub_admin_and_a_reader_who_asked_to_join_the_group_see_it(): void
    {
        $this->group->update(['register_policy' => JoinPolicy::Approval]);
        $event = $this->event(['member_id' => $this->joined()->getKey()]);
        $this->comment($event, $event->member);
        $page = route('group.events.show', $event);

        $props = $this->props($this->joined(GroupRole::SubAdmin), $page, 'group/event/show');
        $this->assertSame([false, true, true], [$props['canEdit'], $props['canDelete'], $props['thread']['comments'][0]['deletable']]);

        $stranger = Member::factory()->create();
        $props = $this->props($stranger, $page, 'group/event/show');
        $this->assertSame([false, false, false], [$props['canComment'], $props['canCopy'], $props['joinPending']]);
        $this->post(route('group.join', $this->group));
        $props = $this->props($stranger, $page, 'group/event/show');
        $this->assertSame([false, true], [$props['canComment'], $props['joinPending']]);
    }

    /** @param  array<string, string>  $dates */
    #[DataProvider('shutRosters')]
    public function test_the_page_says_why_the_roster_is_shut(array $dates, string $roster): void
    {
        $this->assertSame($roster, $this->props($this->joined(), route('group.events.show', $this->event($dates)), 'group/event/show')['roster']);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function shutRosters(): iterable
    {
        yield 'over' => [['open_date' => '2026-10-08'], 'closed'];
        yield 'past the deadline' => [['open_date' => '2026-10-20', 'application_deadline' => '2026-10-08'], 'expired'];
    }

    public function test_the_form_is_empty_for_a_new_event_and_filled_for_an_old_one(): void
    {
        $author = $this->joined();
        $event = $this->event(['member_id' => $author->getKey(), 'open_date' => '2026-10-20', 'open_time' => '09:05', 'format' => BodyFormat::Markdown]);

        $new = $this->props($author, route('group.events.new', $this->group), 'group/event/edit');
        $this->assertSame([$this->group->getKey(), null, null, 'rich'], [$new['group']['id'], $new['event'], $new['copyOf'], $new['composeEditor']]);

        $edit = $this->props($author, route('group.events.edit', $event), 'group/event/edit');
        $this->assertSame(
            [$event->getKey(), $event->name, $event->body, 'markdown', '2026-10-20', '09:05', $event->open_date_comment, $event->area, null, null],
            array_map(fn (string $key) => $edit['event'][$key], ['id', 'name', 'body', 'format', 'openDate', 'openTime', 'openDateComment', 'area', 'applicationDeadline', 'capacity']),
        );
        $this->assertSame('rich', $edit['composeEditor']);
    }

    public function test_the_roster_page_lists_who_joined(): void
    {
        $event = $this->event();
        $event->participants()->attach($member = $this->joined());

        $props = $this->props($this->joined(), route('group.events.member_list', $event), 'group/event/members');

        $this->assertSame([$this->group->getKey(), $event->getKey()], [$props['group']['id'], $props['event']['id']]);
        $this->assertSame([$member->getKey()], array_column($props['participants']['data'], 'id'));
    }

    public function test_the_site_decides_which_look_answers(): void
    {
        $this->group->update(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $member = $this->joined();

        config(['openpne.surface_mode' => 'modern_only']);
        $this->props($member, route('group.events.index', $this->group), 'group/event/index');

        config(['openpne.surface_mode' => 'classic_only']);
        $this->actingAs($member)->get('/events')->assertOk()->assertSee('class="dparts recentList"', false);
    }

    /**
     * @param  array<string, mixed>  $props
     * @return array<string, mixed> what the reader may do and how they stand to the event
     */
    private function standing(array $props): array
    {
        $keys = ['canComment', 'canEdit', 'canCopy', 'canDelete', 'joinPending', 'isParticipant', 'roster', 'isFull'];

        return array_combine($keys, array_map(fn (string $key) => $props[$key], $keys));
    }
}
