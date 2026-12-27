<?php

declare(strict_types=1);

namespace Tests\Feature\Offline;

use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Features\GroupTalk\Queries\GroupTalkMessages;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Member\Actions\WithdrawMember;
use App\Http\Middleware\KeepPageForDevice;
use App\LinkCard\LinkUrl;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\LinkCard;
use App\Models\Member;
use App\Models\Poll;
use App\Support\LinkCardStatus;
use App\Support\ModernHome;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Whatever someone takes away from a page changes its stamp, or a device keeps showing it for a day. */
class PageStampsTest extends TestCase
{
    use RefreshDatabase;

    private Member $viewer;

    private Member $author;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'modern_default', 'app.url' => 'http://localhost']);
        $this->setSnsSetting(SnsSettingKey::LinkCardEnabled, true);
        Member::factory()->create();
        $this->viewer = Member::factory()->create(['name' => 'Viewer']);
        $this->author = Member::factory()->create(['name' => 'Authorname']);
        $this->group = Group::factory()->create();
        foreach ([$this->viewer, $this->author] as $member) {
            GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $member->getKey()]);
        }
    }

    /** Each request asks anew who may see what. */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $this->app->forgetScopedInstances();

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }

    /** @return array{0: string|null, 1: string} the stamp, and what the page shows */
    private function seen(string $address): array
    {
        // A change of just now makes any stamp another one (PageNumbers::tally).
        $this->travel(5)->seconds();
        $this->actingAs($this->viewer);
        $stamp = $this->getJson('/offline/pages?also='.urlencode($address))->assertOk()->json('pages')[$address] ?? null;
        $html = $this->get($address, [KeepPageForDevice::HEADER => '1'])->assertOk()->getContent();
        preg_match('#<script data-page="app" type="application/json">(.*?)</script>#s', $html, $m);
        $page = json_decode($m[1], true);

        return [$stamp, json_encode(array_diff_key($page['props'], array_flip($page['sharedProps'] ?? [])), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }

    private function probe(string $address, string $taken, callable $act): void
    {
        [$stamp, $page] = $this->seen($address);
        $this->assertNotNull($stamp, 'has a stamp');
        $this->assertStringContainsString($taken, $page, 'shown before');
        $this->travel(5)->minutes();
        $act();
        [$after, $pageAfter] = $this->seen($address);
        $this->assertStringNotContainsString($taken, $pageAfter, 'gone from the page the site sends');
        $this->assertNotSame($stamp, $after, "the site's page no longer shows \"$taken\", but the stamp of $address did not change");
    }

    public function test_link_card_taken_off(): void
    {
        $url = LinkUrl::normalize('https://www.example.com/article');
        $card = LinkCard::factory()->create(['url' => $url, 'url_hash' => LinkUrl::hash($url), 'title' => 'The linked article', 'status' => LinkCardStatus::Ok, 'fetched_at' => now(), 'expires_at' => now()->addDays(7), 'next_attempt_at' => null]);
        $diary = Diary::factory()->create(['member_id' => $this->author->getKey(), 'body' => 'Read '.$url, 'visibility' => Visibility::Members, 'link_card_id' => $card->getKey(), 'link_card_synced_at' => now()]);
        $this->probe("/diary/{$diary->id}", 'The linked article', fn () => $this->actingAs($this->author)->postJson("/linkCardVisibility/diary/{$diary->id}", ['hidden' => true, 'link' => $url])->assertOk());
    }

    public function test_poll_in_a_comment_deleted_before_a_vote(): void
    {
        $diary = Diary::factory()->create(['member_id' => $this->viewer->getKey(), 'visibility' => Visibility::Members]);
        $this->actingAs($this->author)->post("/diary/{$diary->id}/comment/create", ['body' => 'hi', 'poll' => ['question' => 'Embarrassing question?', 'options' => ['Sat', 'Sun']]])->assertSessionHasNoErrors();
        $poll = Poll::query()->sole();
        $this->probe("/diary/{$diary->id}", 'Embarrassing question?', fn () => $this->actingAs($this->author)->postJson("/polls/{$poll->id}/delete")->assertOk());
    }

    public function test_poll_in_a_topic_comment_deleted_before_a_vote(): void
    {
        $topic = GroupTopic::factory()->create(['group_id' => $this->group->id, 'member_id' => $this->viewer->id]);
        $this->actingAs($this->author)->post("/topics/{$topic->id}/comments", ['body' => 'hi', 'poll' => ['question' => 'Embarrassing question?', 'options' => ['Sat', 'Sun']]])->assertSessionHasNoErrors();
        $poll = Poll::query()->sole();
        $this->probe("/topics/{$topic->id}", 'Embarrassing question?', fn () => $this->actingAs($this->author)->postJson("/polls/{$poll->id}/delete")->assertOk());
    }

    public function test_author_of_a_topic_withdraws(): void
    {
        $topic = GroupTopic::factory()->create(['group_id' => $this->group->id, 'member_id' => $this->author->id]);
        $this->probe("/topics/{$topic->id}", 'Authorname', fn () => app(WithdrawMember::class)($this->author));
    }

    public function test_author_of_an_event_withdraws(): void
    {
        $event = GroupEvent::factory()->create(['group_id' => $this->group->id, 'member_id' => $this->author->id]);
        $this->probe("/events/{$event->id}", 'Authorname', fn () => app(WithdrawMember::class)($this->author));
    }

    public function test_topic_renamed_seen_on_the_group_page(): void
    {
        $topic = GroupTopic::factory()->create(['group_id' => $this->group->id, 'member_id' => $this->author->id, 'name' => 'Secret surprise', 'body' => 'b']);
        $this->probe("/groups/{$this->group->id}", 'Secret surprise', fn () => $this->actingAs($this->author)->post("/topics/{$topic->id}/edit", ['name' => 'Party', 'body' => 'b'])->assertSessionHasNoErrors()->assertRedirect());
    }

    public function test_event_renamed_seen_on_the_group_page(): void
    {
        $event = GroupEvent::factory()->create(['group_id' => $this->group->id, 'member_id' => $this->author->id, 'name' => 'Secret surprise', 'body' => 'b']);
        $this->probe("/groups/{$this->group->id}", 'Secret surprise', fn () => $event->update(['name' => 'Party']));
    }

    public function test_talk_message_reworded_seen_on_the_group_page(): void
    {
        $this->actingAs($this->author)->postJson("/groups/{$this->group->id}/talk", ['body' => 'Secret words'])->assertCreated();
        $id = DB::table('group_messages')->value('id');
        $this->probe("/groups/{$this->group->id}", 'Secret words', fn () => $this->actingAs($this->author)->postJson("/groups/{$this->group->id}/talk/messages/$id/edit", ['body' => 'Fine'])->assertSuccessful());
    }

    public function test_photo_in_an_older_talk_message_deleted_seen_on_the_group_page(): void
    {
        Storage::fake('image_cache');
        $this->actingAs($this->author)->post("/groups/{$this->group->id}/talk", ['body' => 'pic', 'images' => [UploadedFile::fake()->image('a.png', 40, 40)]], ['Accept' => 'application/json'])->assertCreated();
        $id = DB::table('group_messages')->value('id');
        $this->actingAs($this->author)->postJson("/groups/{$this->group->id}/talk", ['body' => 'later'])->assertCreated();
        $name = DB::table('files')->value('name');
        $this->probe("/groups/{$this->group->id}", pathinfo($name, PATHINFO_FILENAME), fn () => $this->actingAs($this->author)->postJson("/groups/{$this->group->id}/talk/messages/$id/delete")->assertSuccessful());
    }

    public function test_photo_in_a_topic_removed_seen_on_the_group_page(): void
    {
        Storage::fake('image_cache');
        $this->actingAs($this->author)->post("/groups/{$this->group->id}/topics", ['name' => 'T', 'body' => 'b', 'images' => [UploadedFile::fake()->image('a.png', 40, 40)]])->assertSessionHasNoErrors();
        $topic = GroupTopic::query()->sole();
        $image = $topic->images()->sole();
        $name = DB::table('files')->value('name');
        $this->probe("/groups/{$this->group->id}", pathinfo($name, PATHINFO_FILENAME), fn () => $this->actingAs($this->author)->post("/topics/{$topic->id}/edit", ['name' => 'T', 'body' => 'b', 'remove_images' => [$image->id], 'removals' => [$image->id]])->assertSessionHasNoErrors());
    }

    /** @return array{pages: array<string, string>, rooms: array<int, string>} */
    private function all(): array
    {
        $this->travel(5)->seconds();

        return $this->actingAs($this->viewer)->getJson('/offline/pages')->assertOk()->json();
    }

    public function test_nothing_new_changes_no_stamp_not_even_of_the_lists(): void
    {
        Diary::factory()->create(['member_id' => $this->author->getKey(), 'visibility' => Visibility::Members]);
        $this->actingAs($this->author)->postJson("/groups/{$this->group->id}/talk", ['body' => 'Hello'])->assertCreated();
        $this->all();

        $this->assertSame($this->all(), $this->all());
    }

    public function test_the_home_is_read_again_once_the_next_issue_is_due(): void
    {
        $this->travelTo(now()->setTime(5, 0));
        $before = $this->all()['pages'];
        $this->travelTo(now()->setTime(6, 1));

        $this->assertSame(['/'], array_keys(array_diff_assoc($this->all()['pages'], $before)));
    }

    public function test_before_the_first_issue_the_home_tells_of_what_it_lists_from_groups_of_others(): void
    {
        $elsewhere = GroupTopic::factory()->create(['group_id' => Group::factory()->create(['topic_read_access' => TopicReadAccess::Everyone])->id, 'member_id' => $this->author->id]);
        $before = $this->all()['pages'];
        $elsewhere->delete();

        $this->assertSame(['/'], array_keys(array_diff_assoc($this->all()['pages'], $before)));
    }

    public function test_the_home_of_digests_is_read_each_time(): void
    {
        $this->setSnsSetting(SnsSettingKey::ModernHome, ModernHome::WhatsNew);

        $this->assertSame(['/'], array_keys(array_diff_assoc($this->all()['pages'], $this->all()['pages'])));
    }

    public function test_a_private_diary_of_another_member_is_not_to_be_told_from_nothing(): void
    {
        $before = $this->all();
        Diary::factory()->create(['member_id' => $this->author->getKey(), 'visibility' => Visibility::Private]);

        $this->assertSame($before, $this->all());
    }

    public function test_a_handover_offered_to_one_member_is_not_told_to_the_others(): void
    {
        $before = $this->all();
        $this->group->forceFill(['pending_admin_member_id' => $this->author->id])->save();
        $this->assertSame($before, $this->all());

        $this->group->forceFill(['pending_admin_member_id' => $this->viewer->id])->save();
        $this->assertNotSame($before['pages']["/groups/{$this->group->id}"], $this->all()['pages']["/groups/{$this->group->id}"]);
    }

    public function test_a_group_deleted_after_the_viewer_left_it_seen_on_their_notices(): void
    {
        $topic = GroupTopic::factory()->create(['group_id' => $this->group->id, 'member_id' => $this->viewer->id]);
        $this->group->update(['name' => 'Hill walkers', 'topic_read_access' => TopicReadAccess::MembersOnly]);
        $this->actingAs($this->author)->post("/topics/{$topic->id}/comments", ['body' => 'Yes'])->assertSessionHasNoErrors();
        GroupMember::where('member_id', $this->viewer->id)->delete();

        $this->probe('/notifications', 'Hill walkers', fn () => $this->group->delete());
    }

    public function test_only_what_a_new_post_touches_changes(): void
    {
        $before = $this->all()['pages'];
        $topic = GroupTopic::factory()->create(['group_id' => $this->group->id, 'member_id' => $this->author->id]);
        $after = $this->all()['pages'];

        $changed = array_keys(array_diff_assoc($after, $before));
        $this->assertEqualsCanonicalizing(['/', '/topics', "/topics/{$topic->id}", "/groups/{$this->group->id}", '/groups/mine', "/member/{$this->viewer->id}"], $changed);
    }

    public function test_the_card_of_a_diary_narrowed_since_seen_on_the_pages_that_link_to_it(): void
    {
        $diary = Diary::factory()->create(['member_id' => $this->author->getKey(), 'title' => 'Surprise party', 'visibility' => Visibility::Members]);
        $url = LinkUrl::normalize("http://localhost/diary/{$diary->id}");
        $card = LinkCard::factory()->create(['url' => $url, 'url_hash' => LinkUrl::hash($url), 'status' => LinkCardStatus::Internal, 'internal_context' => 'diary', 'internal_record_id' => $diary->id]);
        $topic = GroupTopic::factory()->create(['group_id' => $this->group->id, 'member_id' => $this->author->id, 'body' => $url, 'link_card_id' => $card->id, 'link_card_synced_at' => now()]);

        $this->probe("/topics/{$topic->id}", 'Surprise party', fn () => $diary->update(['visibility' => Visibility::Private]));
    }

    /** @return array{string|null, string} the stamp of the talk, and what a device is given of it */
    private function talk(): array
    {
        $stamp = $this->all()['rooms'][$this->group->id] ?? null;

        return [$stamp, $this->actingAs($this->viewer)->getJson("/offline/talk?only={$this->group->id}")->assertOk()->getContent()];
    }

    private function probeTalk(string $taken, callable $act): void
    {
        [$stamp, $talk] = $this->talk();
        $this->assertNotNull($stamp);
        $this->assertStringContainsString($taken, $talk, 'shown before');
        $act();
        [$after, $talkAfter] = $this->talk();
        $this->assertStringNotContainsString($taken, $talkAfter);
        $this->assertNotSame($stamp, $after, "the talk no longer shows \"$taken\", but its stamp did not change");
    }

    /** A message answered by one the talk opens with, and itself too old to be among those. */
    private function answeredLongAgo(string $body): GroupMessage
    {
        $create = app(CreateGroupMessage::class);
        $first = $create($this->author, $this->group, $body);
        foreach (range(1, GroupTalkMessages::PER_PAGE + 2) as $number) {
            $create($this->viewer, $this->group, "message $number");
        }
        $this->actingAs($this->viewer)->postJson("/groups/{$this->group->id}/talk", ['body' => 'Agreed', 'reply_to_message_id' => $first->id])->assertCreated();

        return $first;
    }

    public function test_an_old_message_taken_back_seen_in_the_answer_to_it(): void
    {
        $first = $this->answeredLongAgo('Embarrassing words');
        $this->probeTalk('Embarrassing words', fn () => $this->actingAs($this->author)->postJson("/groups/{$this->group->id}/talk/messages/{$first->id}/delete")->assertSuccessful());
    }

    public function test_the_author_of_an_old_message_leaves_seen_in_the_answer_to_it(): void
    {
        $this->answeredLongAgo('Old words');
        $this->probeTalk('Authorname', fn () => app(WithdrawMember::class)($this->author));
    }

    public function test_the_card_of_a_diary_narrowed_since_seen_in_the_talk(): void
    {
        $diary = Diary::factory()->create(['member_id' => $this->author->getKey(), 'title' => 'Surprise party', 'visibility' => Visibility::Members]);
        $url = LinkUrl::normalize("http://localhost/diary/{$diary->id}");
        $card = LinkCard::factory()->create(['url' => $url, 'url_hash' => LinkUrl::hash($url), 'status' => LinkCardStatus::Internal, 'internal_context' => 'diary', 'internal_record_id' => $diary->id]);
        app(CreateGroupMessage::class)($this->author, $this->group, $url)->forceFill(['link_card_id' => $card->id, 'link_card_synced_at' => now()])->save();

        $this->probeTalk('Surprise party', fn () => $diary->update(['visibility' => Visibility::Private]));
    }

    public function test_a_talk_has_no_stamp_on_a_site_without_talk(): void
    {
        $this->assertNotSame([], $this->all()['rooms']);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, false);

        $this->assertSame([], $this->all()['rooms']);
    }
}
