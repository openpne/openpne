<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Mcp\Attributes\Spends;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\AddReactionTool;
use App\Mcp\Tools\McpTool;
use App\Mcp\Tools\PostDiaryTool;
use App\Mcp\Tools\SearchTool;
use App\Mcp\Tools\SendDirectMessageTool;
use App\Models\Member;
use App\Support\Feature;
use App\Support\MemberBudget;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Server\Testing\TestResponse as ToolResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/** One count per member for the screens and the tools (docs/internals/mcp.md, "Rate limits"). */
class MemberBudgetTest extends McpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach ([Feature::DirectMessage, Feature::Reactions, Feature::Timeline] as $feature) {
            $this->setSnsSetting($feature->settingKey(), true);
        }
    }

    /** @return array<string, array{MemberBudget, class-string<McpTool>, string, string, array<string, mixed>}> */
    public static function budgets(): array
    {
        return [
            'posting' => [MemberBudget::Posting, PostDiaryTool::class, 'POST', '/diary/create', []],
            'direct message' => [MemberBudget::DirectMessage, SendDirectMessageTool::class, 'POST', '/message/sendToFriend', []],
            'reaction' => [MemberBudget::Reaction, AddReactionTool::class, 'POST', '/groups/1/talk/messages/1/reactions', []],
            'search' => [MemberBudget::Search, SearchTool::class, 'GET', '/diary/search?keyword=a', ['kind' => 'diary', 'keyword' => 'a']],
        ];
    }

    /**
     * @param  class-string<McpTool>  $tool
     * @param  array<string, mixed>  $arguments
     */
    #[DataProvider('budgets')]
    public function test_the_screens_and_the_tools_spend_the_same_count(MemberBudget $budget, string $tool, string $method, string $uri, array $arguments): void
    {
        config(["openpne.throttle.{$budget->value}" => 3, "openpne.throttle.{$budget->value}_ip" => 1000]);
        [$screenFirst, $toolFirst, $other] = Member::factory()->count(3)->create();

        $this->assertNotSame(429, $this->onScreen($screenFirst, $method, $uri)->status());
        $this->byTool($screenFirst, $tool, $arguments)->assertDontSee('Too many');
        $this->byTool($screenFirst, $tool, $arguments)->assertDontSee('Too many');
        $this->byTool($screenFirst, $tool, $arguments)->assertSee('Too many');
        $this->onScreen($screenFirst, $method, $uri)->assertStatus(429);

        foreach (range(1, 2) as $i) {
            $this->byTool($toolFirst, $tool, $arguments)->assertDontSee('Too many');
        }
        $this->assertNotSame(429, $this->onScreen($toolFirst, $method, $uri)->status());
        $this->onScreen($toolFirst, $method, $uri)->assertStatus(429);
        $this->byTool($toolFirst, $tool, $arguments)->assertSee('Too many');

        $this->byTool($other, $tool, $arguments)->assertDontSee('Too many');

        $this->travel(61)->seconds();
        $this->byTool($screenFirst, $tool, $arguments)->assertDontSee('Too many');
        $this->assertNotSame(429, $this->onScreen($toolFirst, $method, $uri)->status());
    }

    public function test_a_figure_of_zero_sets_no_limit(): void
    {
        config(['openpne.throttle.posting' => 0]);
        $member = Member::factory()->create();

        foreach (range(1, 3) as $i) {
            $this->byTool($member, PostDiaryTool::class)->assertDontSee('Too many');
        }
    }

    public function test_a_tool_made_from_one_keeps_its_budget_and_may_name_two(): void
    {
        $this->assertSame([MemberBudget::DirectMessage], (new class extends SendDirectMessageTool {})->budgets());
        $this->assertSame(
            [MemberBudget::Posting, MemberBudget::Reaction],
            (new #[Spends(MemberBudget::Posting)] #[Spends(MemberBudget::Reaction)] class extends SendDirectMessageTool {})->budgets(),
        );
    }

    public function test_every_tool_that_writes_names_its_budget_but_those_that_only_mark_as_read(): void
    {
        $free = [];

        foreach (OpenPneServer::TOOLS as $class) {
            $tool = app($class);
            if ($tool->writes() && $tool->budgets() === []) {
                $free[] = $tool->name();
            }
        }

        $this->assertEqualsCanonicalizing(['mark-talk-read', 'mark-direct-messages-read', 'mark-notifications-read'], $free);
    }

    private function onScreen(Member $member, string $method, string $uri): TestResponse
    {
        return $this->actingAs($member, 'member')->call($method, $uri);
    }

    /**
     * A new token each time.
     *
     * @param  class-string<McpTool>  $tool
     * @param  array<string, mixed>  $arguments
     */
    private function byTool(Member $member, string $tool, array $arguments = []): ToolResponse
    {
        $token = $member->createToken(McpAbilities::TOKEN_NAME, McpAbilities::granted(readOnly: false))->accessToken;
        $this->actingAs($member->withAccessToken($token), 'sanctum');

        return OpenPneServer::tool($tool, $arguments);
    }
}
