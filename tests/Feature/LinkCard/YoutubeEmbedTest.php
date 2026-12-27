<?php

declare(strict_types=1);

namespace Tests\Feature\LinkCard;

use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DirectMessage;
use App\Models\DirectMessageRecipient;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\LinkCard;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\LinkCardStatus;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class YoutubeEmbedTest extends TestCase
{
    use RefreshDatabase;

    private const BODY = "Watch https://youtu.be/aaaaaaaaaaa?t=90&si=tracker and https://www.youtube.com/watch?v=bbbbbbbbbbb\nagain https://m.youtube.com/watch?v=aaaaaaaaaaa";

    private Member $author;

    protected function setUp(): void
    {
        parent::setUp();

        $this->author = Member::factory()->create();
    }

    public function test_it_is_on_by_default(): void
    {
        $this->assertTrue(SnsSettingKey::YoutubeEmbedEnabled->default());
    }

    public function test_the_modern_payload_names_each_video_once_with_an_address_rebuilt_from_its_id(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $diary = $this->diary(self::BODY);

        $this->actingAs($this->author)->get("/diary/{$diary->id}")
            ->assertInertia(fn ($page) => $page
                ->where('diary.videos', [
                    ['id' => 'aaaaaaaaaaa', 'start' => 90, 'url' => 'https://www.youtube.com/watch?v=aaaaaaaaaaa&t=90', 'source' => 'https://youtu.be/aaaaaaaaaaa?t=90&si=tracker', 'title' => null],
                    ['id' => 'bbbbbbbbbbb', 'start' => null, 'url' => 'https://www.youtube.com/watch?v=bbbbbbbbbbb', 'source' => 'https://www.youtube.com/watch?v=bbbbbbbbbbb', 'title' => null],
                ])
                ->etc());
    }

    public function test_switched_off_there_are_no_videos_and_the_card_stays_a_card(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $this->setSnsSetting(SnsSettingKey::LinkCardEnabled, true);
        $this->setSnsSetting(SnsSettingKey::YoutubeEmbedEnabled, false);
        $diary = $this->diary(self::BODY, $this->youtubeCard());

        $this->actingAs($this->author)->get("/diary/{$diary->id}")
            ->assertInertia(fn ($page) => $page
                ->where('diary.videos', [])
                ->where('diary.linkCard.title', 'A video title')
                ->etc());
    }

    public function test_a_card_for_one_of_the_videos_is_drawn_inside_its_frame_instead(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $this->setSnsSetting(SnsSettingKey::LinkCardEnabled, true);
        // Another address for the same video: the match is by ID, not by URL.
        $diary = $this->diary(self::BODY, $this->youtubeCard('https://www.youtube.com/watch?v=aaaaaaaaaaa'));

        $this->actingAs($this->author)->get("/diary/{$diary->id}")
            ->assertInertia(fn ($page) => $page
                ->where('diary.linkCard', null)
                ->where('diary.videos.0.title', 'A video title')
                ->where('diary.videos.1.title', null)
                ->missing('diary.videos.0.card')
                ->etc());
    }

    /**
     * A query past PHP's max_input_vars, still well inside the body's 65,535 bytes.
     */
    public function test_a_link_with_more_query_fields_than_php_parses_still_renders_the_page(): void
    {
        $query = implode('&', array_map(fn (int $i): string => "f{$i}=1", range(1, 3000)));
        $diary = $this->diary("https://example.com/?{$query}\nhttps://www.youtube.com/watch?{$query}&v=aaaaaaaaaaa&t=90");
        $this->assertLessThan(65535, strlen($diary->body));

        $html = $this->actingAs($this->author)->get("/diary/{$diary->id}")->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'data-youtube-id="aaaaaaaaaaa"'));
        $this->assertStringContainsString('data-youtube-start="90"', $html);

        config(['openpne.surface_mode' => 'modern_default']);
        $this->actingAs($this->author)->get("/diary/{$diary->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('diary.videos.0.id', 'aaaaaaaaaaa')->where('diary.videos.0.start', 90)
                ->where('diary.videos.0.source', fn (string $source): bool => str_starts_with($source, 'https://www.youtube.com/watch?f1=1&') && mb_strlen($source) <= 103)
                ->etc());
    }

    public function test_classic_draws_a_link_per_video_and_no_player(): void
    {
        $diary = $this->diary(self::BODY);

        $html = $this->actingAs($this->author)->get("/diary/{$diary->id}")->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'data-youtube-id="aaaaaaaaaaa"'));
        $this->assertSame(1, substr_count($html, 'data-youtube-id="bbbbbbbbbbb"'));
        $this->assertStringContainsString('href="https://www.youtube.com/watch?v=aaaaaaaaaaa&amp;t=90"', $html);
        $this->assertStringContainsString('data-youtube-start="90"', $html);
        $this->assertStringContainsString('aria-label="Open the YouTube video: https://youtu.be/aaaaaaaaaaa?t=90&amp;si=tracker"', $html);
        $this->assertStringContainsString('<img class="youtubeVideoPicture" src="https://i.ytimg.com/vi/aaaaaaaaaaa/hqdefault.jpg" alt="" loading="lazy" referrerpolicy="no-referrer">', $html);
        $this->assertStringContainsString('<img class="youtubeVideoPicture" src="https://i.ytimg.com/vi/bbbbbbbbbbb/hqdefault.jpg" alt="" loading="lazy" referrerpolicy="no-referrer">', $html);
        $this->assertStringNotContainsString('class="youtubeVideoTitle"', $html);
        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertStringNotContainsString('youtube-nocookie', $html);
    }

    public function test_classic_draws_an_absorbed_card_once_inside_the_frame(): void
    {
        $this->setSnsSetting(SnsSettingKey::LinkCardEnabled, true);
        $card = $this->youtubeCard();
        $card->update(['image_file_id' => File::factory()->create(['type' => 'image/jpeg', 'width' => 480, 'height' => 360])->id]);
        $diary = $this->diary(self::BODY, $card);

        $html = $this->actingAs($this->author)->get("/diary/{$diary->id}")->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'A video title</span>'));
        $this->assertStringNotContainsString('class="linkCard', $html);
        $this->assertStringContainsString('<span class="youtubeVideoTitle" aria-hidden="true">A video title</span>', $html);
        $this->assertStringContainsString('src="https://i.ytimg.com/vi/aaaaaaaaaaa/hqdefault.jpg"', $html);
        $this->assertStringNotContainsString('/linkCard/', $html);

        // The same card drawn on its own shows its stored picture, so the fixture reaches that branch.
        $this->setSnsSetting(SnsSettingKey::YoutubeEmbedEnabled, false);
        $this->assertStringContainsString('/linkCard/', (string) $this->actingAs($this->author)->get("/diary/{$diary->id}")->getContent());
    }

    public function test_every_body_kind_gets_its_videos(): void
    {
        $group = Group::factory()->create(['description' => 'Our channel https://youtu.be/ccccccccccc']);
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $this->author->id]);
        $event = GroupEvent::factory()->for($group)->for($this->author, 'member')->create([
            'body' => 'https://youtu.be/aaaaaaaaaaa', 'area' => 'Streamed at https://www.youtube.com/live/ddddddddddd',
        ]);
        $post = TimelinePost::factory()->for($this->author)->create(['visibility' => Visibility::Open, 'body' => 'https://youtu.be/aaaaaaaaaaa']);
        GroupMessage::factory()->for($group)->for($this->author, 'author')->create(['body' => 'https://youtu.be/eeeeeeeeeee']);

        foreach ([
            // The venue row is above the body on the Classic page.
            "/events/{$event->id}" => ['ddddddddddd', 'aaaaaaaaaaa'],
            "/timeline/{$post->id}" => ['aaaaaaaaaaa'],
            "/groups/{$group->id}/talk" => ['eeeeeeeeeee'],
            "/groups/{$group->id}" => ['ccccccccccc'],
        ] as $url => $ids) {
            $this->assertFrames($this->actingAs($this->author)->get($url), $ids, $url);
        }

        config(['openpne.surface_mode' => 'modern_default']);
        $this->actingAs($this->author)->get("/events/{$event->id}")
            ->assertInertia(fn ($page) => $page->where('event.bodyParts.1.videos.0.id', 'aaaaaaaaaaa')->where('event.areaVideos.0.id', 'ddddddddddd')->etc());
        $this->actingAs($this->author)->get("/groups/{$group->id}")
            ->assertInertia(fn ($page) => $page->where('group.bioVideos.0.id', 'ccccccccccc')->etc());
    }

    public function test_classic_topics_comments_and_replies_get_their_videos(): void
    {
        $group = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $this->author->id]);
        $topic = GroupTopic::factory()->for($group)->for($this->author, 'member')->create(['body' => 'https://youtu.be/aaaaaaaaaaa']);
        GroupTopicComment::factory()->create(['group_topic_id' => $topic->id, 'member_id' => $this->author->id, 'body' => 'https://youtu.be/bbbbbbbbbbb']);
        $event = GroupEvent::factory()->for($group)->for($this->author, 'member')->create(['body' => 'no video', 'area' => 'here']);
        GroupEventComment::factory()->create(['group_event_id' => $event->id, 'member_id' => $this->author->id, 'body' => 'https://youtu.be/ccccccccccc']);
        $diary = $this->diary('no video');
        DiaryComment::factory()->create(['diary_id' => $diary->id, 'member_id' => $this->author->id, 'body' => 'https://youtu.be/ddddddddddd']);
        $post = TimelinePost::factory()->for($this->author)->create(['visibility' => Visibility::Open, 'body' => 'no video']);
        TimelinePost::factory()->for($this->author)->replyTo($post)->create(['body' => 'https://youtu.be/eeeeeeeeeee']);

        foreach ([
            "/topics/{$topic->id}" => ['aaaaaaaaaaa', 'bbbbbbbbbbb'],
            "/events/{$event->id}" => ['ccccccccccc'],
            "/diary/{$diary->id}" => ['ddddddddddd'],
            "/timeline/{$post->id}" => ['eeeeeeeeeee'],
        ] as $url => $ids) {
            $this->assertFrames($this->actingAs($this->author)->get($url), $ids, $url);
        }
    }

    public function test_a_direct_message_gets_its_videos_on_both_surfaces(): void
    {
        $recipient = Member::factory()->create();
        $message = DirectMessage::factory()->create(['sender_id' => $this->author->getKey(), 'body' => 'https://youtu.be/aaaaaaaaaaa']);
        DirectMessageRecipient::factory()->create(['direct_message_id' => $message->getKey(), 'recipient_id' => $recipient->getKey()]);

        $this->assertFrames($this->actingAs($recipient)->get(route('message.receive.show', ['message' => $message->getKey()])), ['aaaaaaaaaaa'], 'classic');

        config(['openpne.surface_mode' => 'modern_default']);
        $this->actingAs($recipient)->get("/messages/{$this->author->getKey()}")
            ->assertInertia(fn ($page) => $page->where('page.messages.0.videos.0.id', 'aaaaaaaaaaa')->etc());
    }

    public function test_switched_off_no_placement_draws_a_frame_or_loads_its_picture(): void
    {
        $this->setSnsSetting(SnsSettingKey::YoutubeEmbedEnabled, false);
        $diary = $this->diary(self::BODY);
        $group = Group::factory()->create(['description' => 'https://youtu.be/ccccccccccc']);
        GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $this->author->id]);
        $event = GroupEvent::factory()->for($group)->for($this->author, 'member')->create(['area' => 'https://youtu.be/ddddddddddd']);
        $recipient = Member::factory()->create();
        $message = DirectMessage::factory()->create(['sender_id' => $this->author->getKey(), 'body' => 'https://youtu.be/aaaaaaaaaaa']);
        DirectMessageRecipient::factory()->create(['direct_message_id' => $message->getKey(), 'recipient_id' => $recipient->getKey()]);

        foreach ([
            $this->actingAs($this->author)->get("/diary/{$diary->id}"),
            $this->actingAs($this->author)->get("/groups/{$group->id}"),
            $this->actingAs($this->author)->get("/events/{$event->id}"),
            $this->actingAs($recipient)->get(route('message.receive.show', ['message' => $message->getKey()])),
        ] as $response) {
            $response->assertOk()->assertDontSee('data-youtube-id', false)->assertDontSee('ytimg', false);
        }
    }

    public function test_a_guest_reading_a_web_public_diary_gets_the_frame(): void
    {
        $diary = $this->diary('https://youtu.be/aaaaaaaaaaa');

        $this->assertFrames($this->get("/diary/{$diary->id}"), ['aaaaaaaaaaa'], 'guest');
    }

    /** @param  list<string>  $ids */
    private function assertFrames(TestResponse $response, array $ids, string $where): void
    {
        $response->assertOk();
        preg_match_all('/data-youtube-id="([^"]*)"/', (string) $response->getContent(), $m);
        $this->assertSame($ids, $m[1], $where);
    }

    /** @param  array<string, mixed>  $attributes */
    private function diary(string $body, ?LinkCard $card = null, array $attributes = []): Diary
    {
        return Diary::factory()->for($this->author)->create($attributes + [
            'visibility' => Visibility::Open,
            'body' => $body,
            'link_card_id' => $card?->id,
            // Examined already, so the read path does not run the sync job inline against the body.
            'link_card_synced_at' => now(),
        ]);
    }

    private function youtubeCard(string $url = 'https://youtu.be/aaaaaaaaaaa?t=90&si=tracker'): LinkCard
    {
        return LinkCard::factory()->create([
            'url' => $url,
            'title' => 'A video title',
            'status' => LinkCardStatus::Ok,
            'fetched_at' => now(),
            'expires_at' => now()->addDays(7),
            'next_attempt_at' => null,
        ]);
    }
}
