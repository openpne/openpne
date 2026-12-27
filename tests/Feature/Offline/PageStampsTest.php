<?php

declare(strict_types=1);

namespace Tests\Feature\Offline;

use App\Features\Member\Actions\WithdrawMember;
use App\Http\Middleware\KeepPageForDevice;
use App\LinkCard\LinkUrl;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\LinkCard;
use App\Models\Member;
use App\Models\Poll;
use App\Support\LinkCardStatus;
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
        $this->actingAs($this->viewer);
        $stamp = $this->getJson('/offline/pages?also='.urlencode($address))->assertOk()->json('stamps')[$address] ?? null;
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
}
