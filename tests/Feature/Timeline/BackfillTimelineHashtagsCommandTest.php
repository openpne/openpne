<?php

namespace Tests\Feature\Timeline;

use App\Features\Timeline\Actions\UpdateTimelinePost;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Models\TimelinePostMention;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The backfill's job is the bodies the parser never saw, so every post here is made by the factory,
 * which writes a row without going through the write path.
 */
class BackfillTimelineHashtagsCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_indexes_a_post_that_was_never_parsed(): void
    {
        $post = TimelinePost::factory()->create(['body' => 'shipped #op4 today']);

        $this->backfill();

        $this->assertTags([['tag' => 'op4', 'offset' => 8, 'length' => 4]], $post);
    }

    public function test_running_it_twice_leaves_one_row_per_tag(): void
    {
        $post = TimelinePost::factory()->create(['body' => 'shipped #op4 today']);

        $this->backfill();
        $this->backfill();

        $this->assertTags([['tag' => 'op4', 'offset' => 8, 'length' => 4]], $post);
    }

    public function test_it_replaces_rows_that_no_longer_match_the_body(): void
    {
        $post = TimelinePost::factory()->create(['body' => 'shipped #op4 today']);
        $post->tags()->create(['tag' => 'stale', 'offset' => 0, 'length' => 6]);

        $this->backfill();

        $this->assertTags([['tag' => 'op4', 'offset' => 8, 'length' => 4]], $post);
    }

    public function test_it_drops_the_rows_of_a_body_with_no_marker(): void
    {
        $post = TimelinePost::factory()->create(['body' => 'nothing here']);
        $post->tags()->create(['tag' => 'stale', 'offset' => 0, 'length' => 6]);

        $this->backfill();

        $this->assertTags([], $post);
    }

    public function test_it_leaves_a_marker_that_a_mention_covers_alone(): void
    {
        $member = Member::factory()->create(['name' => 'dev #ops']);
        $post = TimelinePost::factory()->create(['body' => 'hi @dev #ops #ok']);
        TimelinePostMention::create([
            'timeline_post_id' => $post->getKey(),
            'member_id' => $member->getKey(),
            'offset' => 3,
            'length' => 9,
        ]);

        $this->backfill();

        $this->assertTags([['tag' => 'ok', 'offset' => 13, 'length' => 3]], $post);
    }

    public function test_it_reports_what_it_indexed(): void
    {
        TimelinePost::factory()->create(['body' => 'shipped #op4 and #ok']);
        TimelinePost::factory()->create(['body' => '全角の ＃タグ']);
        TimelinePost::factory()->create(['body' => 'nothing here']);

        $this->artisan('openpne:timeline-backfill-hashtags')
            ->expectsOutputToContain('Indexed 3 hashtag(s) across the 2 post(s) with a # in them.')
            ->assertSuccessful();
    }

    private function backfill(): void
    {
        $this->artisan('openpne:timeline-backfill-hashtags')->assertSuccessful();
    }

    /** @param  list<array{tag: string, offset: int, length: int}>  $expected */
    private function assertTags(array $expected, TimelinePost $post): void
    {
        $stored = $post->fresh()->tags
            ->map(fn ($tag): array => [
                'tag' => $tag->tag,
                'offset' => $tag->offset,
                'length' => $tag->length,
            ])
            ->all();

        $this->assertSame($expected, $stored);
    }

    public function test_a_post_edited_after_its_chunk_was_read_is_indexed_by_its_new_words(): void
    {
        $post = TimelinePost::factory()->create(['body' => 'shipped #old today']);
        $edited = false;
        TimelinePost::retrieved(function () use (&$edited, $post): void {
            if (! $edited) {
                $edited = true;
                app(UpdateTimelinePost::class)($post->member, $post, 'now #new');
            }
        });

        $this->artisan('openpne:timeline-backfill-hashtags')->assertSuccessful();

        $this->assertTrue($edited);
        $this->assertSame(['new'], $post->tags()->pluck('tag')->all());
    }
}
