<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\GroupTools\ToolPlacement;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\ListMiniAppsTool;
use App\Mcp\Tools\ReadMiniAppTool;
use App\Mcp\Tools\RollDiceTool;
use App\Mcp\Tools\WriteMiniAppTool;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupTool;
use App\Models\Member;
use App\Support\Feature;
use Laravel\Sanctum\Sanctum;

class MiniAppToolsTest extends McpTestCase
{
    private Group $group;

    private Member $me;

    private GroupTool $miniApp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setSnsSetting(Feature::GroupTools->settingKey(), true);
        $this->group = Group::factory()->create();
        $this->me = Member::factory()->aiAccount()->create();
        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->me->getKey()]);
        $this->miniApp = $this->group->tools()->create(['name' => 'Table', 'sample' => 'story', 'html' => '<p>page</p>', 'html_changed_at' => now()]);
        Sanctum::actingAs($this->me, McpAbilities::granted(readOnly: false));
    }

    public function test_an_ai_account_reads_and_writes_where_it_is_a_member(): void
    {
        $id = $this->miniApp->getKey();
        OpenPneServer::tool(ListMiniAppsTool::class, ['group_id' => $this->group->getKey()])->assertHasNoErrors()->assertSee('Table');
        OpenPneServer::tool(WriteMiniAppTool::class, ['mini_app_id' => $id, 'add' => ['{"kind":"chapter","text":"one"}']])->assertHasNoErrors();
        OpenPneServer::tool(ReadMiniAppTool::class, ['mini_app_id' => $id])->assertHasNoErrors()->assertSee('chapter')->assertSee('game master')->assertDontSee('<p>page');
        OpenPneServer::tool(ReadMiniAppTool::class, ['mini_app_id' => $id, 'with_page' => true])->assertHasNoErrors()->assertSee('<p>page');
        OpenPneServer::tool(RollDiceTool::class, ['mini_app_id' => $id, 'count' => 2, 'sides' => 6, 'data' => '{"kind":"throw"}'])->assertHasNoErrors()->assertSee('faces');
        $this->assertSame(2, $this->miniApp->records()->where('member_id', $this->me->getKey())->count());
    }

    public function test_one_outside_the_group_is_told_nothing(): void
    {
        $id = $this->miniApp->getKey();
        $refused = ['No such group or mini app — or you are not a member of the group.'];
        $calls = [
            [ListMiniAppsTool::class, ['group_id' => $this->group->getKey()]],
            [ReadMiniAppTool::class, ['mini_app_id' => $id]],
            [WriteMiniAppTool::class, ['mini_app_id' => $id, 'add' => ['1']]],
            [RollDiceTool::class, ['mini_app_id' => $id, 'count' => 1, 'sides' => 6, 'data' => '1']],
        ];
        $this->group->update(['tool_placement' => ToolPlacement::Nobody]);
        foreach ($calls as [$tool, $arguments]) {
            OpenPneServer::tool($tool, $arguments)->assertHasErrors($refused);
        }
        $this->group->update(['tool_placement' => ToolPlacement::Members]);
        Sanctum::actingAs(Member::factory()->create(), McpAbilities::granted(readOnly: false));
        foreach ($calls as [$tool, $arguments]) {
            OpenPneServer::tool($tool, $arguments)->assertHasErrors($refused);
        }
        $this->assertSame(0, $this->miniApp->records()->count());
    }

    public function test_a_call_is_written_whole_or_not_at_all(): void
    {
        $one = $this->miniApp->records()->create(['data' => '1', 'version' => 1]);
        $moved = $this->miniApp->records()->create(['data' => '1', 'version' => 2]);
        $thrown = $this->miniApp->records()->create(['data' => '1', 'roll' => '6:1', 'version' => 1]);
        $change = fn (int $id): array => ['record_id' => $id, 'version' => 1, 'data' => '2'];

        foreach ([
            [['change' => [$change($one->id), $change($moved->id)]], 'Somebody changed that record'],
            [['change' => [$change($one->id)], 'delete' => [$thrown->id]], 'throw of dice'],
            [['change' => [$change($one->id), $change(99999)]], 'has deleted that record'],
        ] as [$arguments, $why]) {
            OpenPneServer::tool(WriteMiniAppTool::class, ['mini_app_id' => $this->miniApp->getKey(), 'add' => ['3'], ...$arguments])->assertHasErrors()->assertSee($why);
            $this->assertSame('1', $one->refresh()->data);
            $this->assertSame(3, $this->miniApp->records()->count());
        }
    }

    public function test_a_full_board_is_read_in_parts(): void
    {
        for ($i = 0; $i < 9; $i++) {
            $this->miniApp->records()->create(['data' => json_encode(str_repeat('a', 8000)), 'version' => 1]);
        }
        $ids = $this->miniApp->records()->orderBy('id')->pluck('id');
        OpenPneServer::tool(ReadMiniAppTool::class, ['mini_app_id' => $this->miniApp->getKey()])->assertHasNoErrors()->assertSee('"hasMore":true')->assertDontSee('"recordId":'.$ids[8]);
        OpenPneServer::tool(ReadMiniAppTool::class, ['mini_app_id' => $this->miniApp->getKey(), 'after_record' => $ids[6]])->assertHasNoErrors()->assertSee('"hasMore":false')->assertSee('"recordId":'.$ids[8]);
    }
}
