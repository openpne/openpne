<?php

declare(strict_types=1);

namespace Tests\Feature\LinkCard;

use App\LinkCard\LinkUrl;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\TestCase;

/**
 * Run on the sync queue, where a card job that throws fails the request that queued it.
 */
class LongQueryLinkTest extends TestCase
{
    use RefreshDatabase;

    private Member $author;

    private Member $reader;

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'sync']);
        Exceptions::fake();
        $this->author = Member::factory()->create();
        $this->reader = Member::factory()->create();
    }

    protected function assertPostConditions(): void
    {
        Exceptions::assertNothingReported();
    }

    /** A link to this site with one more query field than max_input_vars allows. */
    private function link(): string
    {
        $linked = Diary::factory()->for($this->reader)->create(['visibility' => Visibility::Members]);
        $url = url("/diary/{$linked->id}").'?'.implode('&', array_fill(0, (int) ini_get('max_input_vars') + 1, 'a'));
        if (LinkUrl::normalize($url) === null) {
            $this->markTestSkipped('max_input_vars is too high for such a link to fit the link length limit.');
        }

        return $url;
    }

    public function test_a_diary_carrying_it_posts_and_opens(): void
    {
        $this->actingAs($this->author)
            ->post('/diary/create', ['title' => 't', 'body' => 'see '.$this->link(), 'visibility' => '1'])
            ->assertRedirect();

        $diary = Diary::query()->where('member_id', $this->author->id)->sole();
        $this->assertNotNull($diary->link_card_id);
        $this->actingAs($this->reader)->get("/diary/{$diary->id}")->assertOk();
    }

    public function test_a_comment_carrying_it_leaves_someone_elses_diary_open(): void
    {
        $diary = Diary::factory()->for($this->author)->create(['visibility' => Visibility::Members, 'link_card_synced_at' => now()]);

        $this->actingAs($this->reader)
            ->post("/diary/{$diary->id}/comment/create", ['body' => 'see '.$this->link()])
            ->assertRedirect();

        $this->assertNotNull(DiaryComment::query()->where('diary_id', $diary->id)->sole()->link_card_id);
        $this->actingAs($this->author)->get("/diary/{$diary->id}")->assertOk();
    }

    public function test_a_talk_message_carrying_it_leaves_the_talk_open(): void
    {
        $group = Group::factory()->create();
        foreach ([$this->author, $this->reader] as $member) {
            GroupMember::factory()->create(['group_id' => $group->id, 'member_id' => $member->id]);
        }

        $this->actingAs($this->author)
            ->postJson("/groups/{$group->id}/talk", ['body' => 'see '.$this->link()])
            ->assertCreated();

        $this->assertNotNull(GroupMessage::query()->where('group_id', $group->id)->sole()->link_card_id);
        $this->actingAs($this->reader)->get("/groups/{$group->id}/talk")->assertOk();
    }

    public function test_a_worker_reads_it_without_failing_the_job(): void
    {
        config(['queue.default' => 'database']);

        $this->actingAs($this->author)
            ->post('/diary/create', ['title' => 't', 'body' => 'see '.$this->link(), 'visibility' => '1'])
            ->assertRedirect();
        Artisan::call('queue:work', ['--stop-when-empty' => true, '--tries' => 1, '--sleep' => 0, '--memory' => 1024]);

        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->assertNotNull(Diary::query()->where('member_id', $this->author->id)->sole()->link_card_synced_at);
    }
}
