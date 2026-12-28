<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Mcp\McpAbilities;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MigratesUpgradeTargetsOnce;
use Tests\Concerns\OpensSecondConnection;
use Tests\TestCase;

/** The same call by two requests at once: the second is through before the first writes. */
class CallMadeAgainRaceTest extends TestCase
{
    use MigratesUpgradeTargetsOnce, OpensSecondConnection;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Two connections need a server; sqlite :memory: has one.');
        }
        $this->openSecondConnection();
        $this->setSnsSetting(SnsSettingKey::FeatureMcpEnabled, true);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
    }

    protected function tearDown(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->closeSecondConnection();
        }

        parent::tearDown();
    }

    public function test_the_loser_writes_nothing_and_is_told_what_the_winner_wrote(): void
    {
        $group = Group::factory()->create();
        $member = Member::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
        $token = $member->createToken(McpAbilities::TOKEN_NAME, McpAbilities::granted(readOnly: false))->plainTextToken;
        $say = fn (): TestResponse => $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'post-talk-message', 'arguments' => ['group_id' => $group->getKey(), 'body' => 'once'],
        ]], ['Authorization' => 'Bearer '.$token]);

        $inner = null;
        $between = false;
        DB::listen(function (QueryExecuted $query) use (&$inner, &$between, $say): void {
            if (! $between && str_contains($query->sql, 'from `group_members`')) {
                $between = true;
                $inner = $this->onSecondConnection($say)->json('result.structuredContent.message.id');
            }
        });

        $told = $say()->assertJsonPath('result.isError', true)->json('result.content.0.text');

        $this->assertNotNull($inner);
        $this->assertStringContainsString("it made group message {$inner}.", $told);
        $this->assertSame([$inner], GroupMessage::query()->where('group_id', $group->getKey())->pluck('id')->all());
    }
}
