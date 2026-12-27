<?php

declare(strict_types=1);

namespace Tests\Feature\AiProposals;

use App\Features\AiProposals\ProposalState;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Models\AiProposal;
use App\Models\Diary;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Resource;
use Laravel\Mcp\Server\Tool;
use ReflectionProperty;
use Tests\Feature\Mcp\McpTestCase;

/** docs/internals/mcp.md, "The settings alone". */
class SettingsOnlyTest extends McpTestCase
{
    private Member $ai;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'invite');
        $this->ai = Member::factory()->aiAccount()->create(['name' => 'Helper']);
    }

    private function let(): void
    {
        $this->ai->forceFill(['proposes_settings_since' => now()])->save();
    }

    private function rpc(string $method, array $params = [], ?array $abilities = null): TestResponse
    {
        $this->freshRequestState();

        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], ['Authorization' => 'Bearer '.$this->token($this->ai->fresh(), $abilities ?? McpAbilities::settingsOnly())]);
    }

    private function ask(string $tool, array $arguments = [], ?array $abilities = null): TestResponse
    {
        return $this->rpc('tools/call', ['name' => $tool, 'arguments' => (object) $arguments], $abilities);
    }

    public function test_it_reads_a_setting_and_proposes_a_change(): void
    {
        $this->let();

        $this->ask('list-settings', ['key' => 'registration_mode'])->assertJsonPath('result.structuredContent.settings.0.value', 'invite');
        $this->ask('propose-setting-change', ['key' => 'registration_mode', 'value' => 'open', 'explanation' => 'Asked for.'])->assertJsonPath('result.structuredContent.state', 'waiting');
        $this->ask('list-proposals')->assertJsonPath('result.structuredContent.proposals.*.setting.key', ['registration_mode']);
        $this->assertSame('invite', app(SnsSettingService::class)->get(SnsSettingKey::RegistrationMode));
    }

    public function test_it_says_what_is_missing_until_an_administrator_lets_it(): void
    {
        foreach ([['list-settings', []], ['propose-setting-change', ['key' => 'registration_mode', 'value' => 'open', 'explanation' => 'x']], ['list-proposals', []]] as [$tool, $arguments]) {
            $text = $this->ask($tool, $arguments)->assertJsonPath('result.isError', true)->json('result.content.0.text');
            $this->assertStringContainsString(url('/admin/members'), $text);
            $this->assertStringContainsString('"Helper" (member '.$this->ai->id.')', $text);
        }
        $this->assertDatabaseCount('ai_proposals', 0);
    }

    public function test_its_proposals_about_posts_are_left_out_of_the_list(): void
    {
        $this->let();
        $this->ai->forceFill(['proposes_since' => now()])->save();
        $diary = Diary::factory()->create(['visibility' => Visibility::Members, 'body' => 'Buy pills now']);
        $all = McpAbilities::granted(readOnly: false);
        $this->ask('propose-post-deletion', ['post_type' => 'diary', 'post_id' => $diary->id, 'quote' => 'Buy pills', 'category' => 'spam', 'explanation' => 'Pills.'], $all)->assertJsonPath('result.isError', false);

        $this->ask('list-proposals', [], $all)->assertSee('Buy pills');
        $this->ask('list-proposals')->assertDontSee('Buy pills')->assertDontSee('Pills.')->assertJsonPath('result.structuredContent.proposals', []);
        $this->assertSame(ProposalState::Waiting, AiProposal::sole()->state);
    }

    public function test_what_a_fuller_connection_wrote_into_a_proposal_is_left_out(): void
    {
        $this->let();
        $all = McpAbilities::granted(readOnly: false);
        $this->ask('propose-setting-change', ['key' => 'sns_title', 'value' => 'Home of Hanako', 'explanation' => 'Hanako is ill.'], $all)->assertJsonPath('result.isError', false);
        $this->ask('propose-setting-change', ['key' => 'registration_mode', 'value' => 'open', 'explanation' => 'Hanako asked.'], $all)->assertJsonPath('result.isError', false);

        $this->ask('list-proposals', [], $all)->assertSee('Home of Hanako')->assertSee('Hanako is ill.');
        $this->ask('list-proposals')->assertDontSee('Hanako')->assertJsonPath('result.structuredContent.proposals.*.setting', [['key' => 'registration_mode', 'value' => 'open'], ['key' => 'sns_title', 'value' => null]]);
    }

    public function test_it_is_told_what_it_is_for_and_hears_of_no_call(): void
    {
        $params = ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'x', 'version' => '1']];
        $this->assertStringContainsString('reaches the settings of an OpenPNE site and nothing else', $this->rpc('initialize', $params)->assertOk()->json('result.instructions'));
        $this->assertStringContainsString('read-front-page', $this->rpc('initialize', $params, McpAbilities::granted(readOnly: true))->assertOk()->json('result.instructions'));

        $this->rpc('events/list')->assertJsonPath('result.events', []);
        $this->rpc('events/poll', ['name' => 'openpne.called', 'cursor' => null])->assertJsonPath('error.message', 'No such event. See events/list.');
    }

    /** What a site adds knows nothing of what a token reaches. */
    public function test_what_a_site_added_is_not_offered(): void
    {
        $this->let();
        $tool = new class extends Tool
        {
            protected string $name = 'site-roster';

            public function handle(Request $request): Response
            {
                return Response::text('Everyone');
            }
        };
        $resource = new class extends Resource
        {
            protected string $uri = 'site://roster';

            public function handle(): Response
            {
                return Response::text('Everyone');
            }
        };
        $prompt = new class extends Prompt
        {
            protected string $name = 'greet';

            public function handle(): Response
            {
                return Response::text('Everyone');
            }
        };
        $this->app->resolving(OpenPneServer::class, static function (OpenPneServer $server) use ($tool, $resource, $prompt): void {
            (new ReflectionProperty($server, 'tools'))->setValue($server, [...OpenPneServer::TOOLS, $tool]);
            (new ReflectionProperty($server, 'resources'))->setValue($server, [$resource]);
            (new ReflectionProperty($server, 'prompts'))->setValue($server, [$prompt]);
        });

        $this->ask('site-roster', [], McpAbilities::granted(readOnly: true))->assertSee('Everyone');
        $this->ask('site-roster')->assertDontSee('Everyone')->assertJsonPath('error.message', 'Tool [site-roster] not found.');
        foreach ([['resources/read', ['uri' => 'site://roster']], ['prompts/get', ['name' => 'greet']]] as [$method, $params]) {
            $this->rpc($method, $params, McpAbilities::granted(readOnly: true))->assertSee('Everyone');
            $this->rpc($method, $params)->assertDontSee('Everyone')->assertJsonStructure(['error']);
        }
    }
}
