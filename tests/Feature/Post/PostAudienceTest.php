<?php

declare(strict_types=1);

namespace Tests\Feature\Post;

use App\Features\AiProposals\ProposedPost;
use App\Features\GroupEvent\Queries\EventArrangementRecipients;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Reactions\Notifications\ReactedContent;
use App\Mcp\PostKind;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\File;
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
use App\Notifications\GroupEvent\EventPostedNotification;
use App\Notifications\GroupTopic\TopicPostedNotification;
use App\Support\Feature;
use App\Support\Visibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** That the places which ask who may read a post, away from its own page, do ask. */
class PostAudienceTest extends TestCase
{
    use RefreshDatabase;

    private Member $insider;

    private Member $stranger;

    private Group $closed;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([Feature::Diary, Feature::Timeline, Feature::GroupTopic, Feature::GroupEvent, Feature::GroupTalk] as $feature) {
            $this->setSnsSetting($feature->settingKey(), true);
        }
        [$this->insider, $this->stranger] = Member::factory()->count(2)->create()->all();
        $this->closed = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        GroupMember::factory()->create(['group_id' => $this->closed->getKey(), 'member_id' => $this->insider->getKey()]);
    }

    /** @return array<string, array{PostKind}> */
    public static function kinds(): array
    {
        return array_column(array_map(static fn (PostKind $kind): array => [$kind->value, [$kind]], PostKind::cases()), 1, 0);
    }

    /**
     * A post for the author's friends or a group's members, of whom the insider is one. A comment and a reply are by a friend of
     * the stranger's, who opens nothing by that: the post they are under does.
     */
    private function closedPost(PostKind $kind): Model
    {
        $author = $this->friendOf($this->insider);
        $answerer = $this->friendOf($this->stranger);
        $diary = fn (): Diary => Diary::factory()->for($author)->create(['visibility' => Visibility::Friends]);
        $post = fn (): TimelinePost => TimelinePost::factory()->for($author)->create(['visibility' => Visibility::Friends]);
        $inGroup = ['group_id' => $this->closed->getKey()];
        $by = ['member_id' => $answerer->getKey()];

        return match ($kind) {
            PostKind::Diary => $diary(),
            PostKind::DiaryComment => DiaryComment::factory()->create(['diary_id' => $diary()->getKey(), ...$by]),
            PostKind::TimelinePost => TimelinePost::factory()->create(['in_reply_to_id' => $post()->getKey(), 'visibility' => Visibility::Friends, ...$by]),
            PostKind::TalkMessage => GroupMessage::factory()->create([...$inGroup, ...$by]),
            PostKind::Topic => GroupTopic::factory()->create([...$inGroup, ...$by]),
            PostKind::TopicComment => GroupTopicComment::factory()->create(['group_topic_id' => GroupTopic::factory()->create($inGroup)->getKey(), ...$by]),
            PostKind::Event => GroupEvent::factory()->create([...$inGroup, ...$by]),
            PostKind::EventComment => GroupEventComment::factory()->create(['group_event_id' => GroupEvent::factory()->create($inGroup)->getKey(), ...$by]),
        };
    }

    private function friendOf(Member $member): Member
    {
        $friend = Member::factory()->create();
        DB::table('friendships')->insert([
            ['member_id' => $member->getKey(), 'friend_id' => $friend->getKey(), 'created_at' => now()],
            ['member_id' => $friend->getKey(), 'friend_id' => $member->getKey(), 'created_at' => now()],
        ]);

        return $friend;
    }

    #[DataProvider('kinds')]
    public function test_a_picture_is_served_to_whoever_reads_the_post(PostKind $kind): void
    {
        $post = $this->closedPost($kind);
        $picture = File::factory()->create(['related_entity_type' => $post->getMorphClass(), 'related_entity_id' => $post->getKey()]);

        $this->assertTrue(Gate::forUser($this->insider)->allows('view', $picture));
        $this->assertFalse(Gate::forUser($this->stranger)->allows('view', $picture));
        $this->assertFalse(Gate::forUser(null)->allows('view', $picture));
    }

    #[DataProvider('kinds')]
    public function test_a_reaction_is_told_only_to_an_author_who_still_reads_the_post(PostKind $kind): void
    {
        $post = $this->closedPost($kind);
        $content = ReactedContent::find($post->getMorphClass(), (int) $post->getKey());

        $this->assertTrue($content->canView($this->insider));
        $this->assertFalse($content->canView($this->stranger));
    }

    #[DataProvider('kinds')]
    public function test_an_ai_proposes_only_on_a_post_it_reads(PostKind $kind): void
    {
        $id = (int) $this->closedPost($kind)->getKey();

        $this->assertNotNull(ProposedPost::readableBy($this->insider, $kind, $id));
        $this->assertNull(ProposedPost::readableBy($this->stranger, $kind, $id));
    }

    /** @param  class-string<TopicPostedNotification|EventPostedNotification>  $notification */
    #[TestWith([PostKind::Topic, TopicPostedNotification::class, 'topic_id'])]
    #[TestWith([PostKind::Event, EventPostedNotification::class, 'event_id'])]
    public function test_a_notice_leads_to_the_post_only_while_its_reader_may_open_it(PostKind $kind, string $notification, string $key): void
    {
        $post = $this->closedPost($kind);

        foreach ([[$this->insider, "/{$kind->value}s/{$post->getKey()}"], [$this->stranger, route('notifications.index')]] as [$reader, $address]) {
            $row = DatabaseNotification::query()->create([
                'id' => (string) Str::uuid(),
                'type' => $notification,
                'notifiable_type' => $reader->getMorphClass(),
                'notifiable_id' => $reader->getKey(),
                'data' => ['kind' => "group_{$kind->value}_posted", 'author_id' => $post->member_id, $key => $post->getKey()],
            ]);

            $this->actingAs($reader)->post("/notifications/{$row->getKey()}/open")->assertRedirect($address);
        }
    }

    #[TestWith(['topics'])]
    #[TestWith(['events'])]
    public function test_a_closed_board_is_searched_by_its_members_alone(string $board): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $url = "/groups/{$this->closed->getKey()}/{$board}/search?keyword=spring";

        $this->actingAs($this->insider)->get($url)->assertOk();
        $this->actingAs($this->stranger)->get($url)->assertNotFound();
    }

    public function test_a_change_of_an_event_is_not_told_to_one_on_its_roster_who_left_the_closed_group(): void
    {
        $event = $this->closedPost(PostKind::Event);
        $event->participants()->attach([$this->insider->getKey(), $this->stranger->getKey()]);

        $this->assertTrue(EventArrangementRecipients::includes($event, $this->insider));
        $this->assertFalse(EventArrangementRecipients::includes($event, $this->stranger));
    }
}
