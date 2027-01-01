<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\PostDiaryCommentTool;
use App\Mcp\Tools\PostPollTool;
use App\Mcp\Tools\SendStickerTool;
use App\Models\Diary;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Support\Feature;
use App\Support\Visibility;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\TestWith;

/** A member who loses access after the tool's own gate is answered as one who never had it. */
class AccessLostMidwayTest extends McpTestCase
{
    /** @param  class-string  $tool */
    #[TestWith([PostPollTool::class, 'topic'])]
    #[TestWith([PostPollTool::class, 'event'])]
    #[TestWith([PostPollTool::class, 'diary'])]
    #[TestWith([SendStickerTool::class, 'topic'])]
    #[TestWith([SendStickerTool::class, 'event'])]
    #[TestWith([SendStickerTool::class, 'diary'])]
    #[TestWith([PostDiaryCommentTool::class, 'diary'])]
    public function test_it_is_refused_and_nothing_is_written(string $tool, string $to): void
    {
        foreach ([Feature::Polls, Feature::Stickers, Feature::GroupEvent] as $feature) {
            $this->setSnsSetting($feature->settingKey(), true);
        }
        $member = Member::factory()->create();
        Sanctum::actingAs($member, McpAbilities::granted(readOnly: false));
        $post = match ($to) {
            'topic' => GroupTopic::factory()->create(),
            'event' => GroupEvent::factory()->create(),
            'diary' => Diary::factory()->create(['visibility' => Visibility::Members]),
        };
        if ($to !== 'diary') {
            GroupMember::factory()->create(['group_id' => $post->group_id, 'member_id' => $member->getKey()]);
        }

        $table = $to === 'diary' ? 'member_blocks' : 'group_members';
        $lost = false;
        DB::listen(function (QueryExecuted $query) use (&$lost, $table, $post, $member): void {
            if ($lost || ! str_starts_with($query->sql, 'select') || ! str_contains($query->sql, $table)) {
                return;
            }
            $lost = true;
            $table === 'group_members'
                ? DB::table($table)->where('member_id', $member->getKey())->delete()
                : DB::table($table)->insert(['blocker_id' => $post->member_id, 'blocked_id' => $member->getKey(), 'created_at' => now()]);
        });

        OpenPneServer::tool($tool, match ($tool) {
            PostPollTool::class => ['to' => $to, 'to_id' => $post->getKey(), 'question' => 'Go on?', 'options' => ['Yes', 'No']],
            SendStickerTool::class => ['to' => $to, 'to_id' => $post->getKey(), 'words' => 'Hi', 'look' => 'pop'],
            PostDiaryCommentTool::class => ['diary_id' => $post->getKey(), 'body' => 'Hi'],
        })->assertHasErrors([$tool === PostDiaryCommentTool::class ? 'No such diary' : 'No such place']);

        $this->assertTrue($lost);
        $this->assertSame(0, $post->comments()->count());
    }
}
