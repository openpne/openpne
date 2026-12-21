<?php

namespace Tests\Feature\Timeline\Classic;

use App\Models\Member;
use App\Models\TimelinePost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The expected rendering is OpenPNE 3's op_url_cmd(nl2br(...)) on the timeline templates. */
class TimelineBodyFormatTest extends TestCase
{
    use RefreshDatabase;

    public function test_show_body_links_urls_and_escapes_html(): void
    {
        $member = Member::factory()->create();
        $post = TimelinePost::factory()->create([
            'member_id' => $member->getKey(),
            'body' => "see https://example.com/page\n<script>alert(1)</script>",
        ]);

        $this->actingAs($member)->get("/timeline/{$post->getKey()}")
            ->assertOk()
            ->assertSee('<a href="https://example.com/page" target="_blank" rel="noopener noreferrer nofollow">https://example.com/page<span class="sr-only" data-new-tab-notice="Opens in a new tab"></span></a>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_member_feed_body_links_urls(): void
    {
        $member = Member::factory()->create();
        TimelinePost::factory()->create(['member_id' => $member->getKey(), 'body' => 'go https://www.example.org now']);

        $this->actingAs($member)->get("/member/{$member->getKey()}/timeline")
            ->assertOk()
            ->assertSee('href="https://www.example.org"', false)
            ->assertSee('>https://www.example.org<span class="sr-only" ', false);
    }
}
