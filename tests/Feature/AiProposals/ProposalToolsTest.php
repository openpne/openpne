<?php

declare(strict_types=1);

namespace Tests\Feature\AiProposals;

use App\Admin\Members\MemberOperation;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\AiProposals\ProposalLeave;
use App\Mcp\McpAbilities;
use App\Models\Diary;
use App\Models\Member;
use App\Support\Visibility;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Mcp\McpTestCase;

/** docs/internals/ai-proposals.md, "Who proposes". */
class ProposalToolsTest extends McpTestCase
{
    private const array TOOLS = ['propose-post-deletion', 'propose-stopping-login', 'list-proposals'];

    private Member $admin;

    private Member $ai;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createAdmin();
        $this->ai = Member::factory()->aiAccount()->create();
    }

    private function operate(Member $member, MemberOperation $operation): TestResponse
    {
        $this->freshRequestState();

        return $this->withoutVite()->actingAsAdmin($this->admin)->post("/admin/members/{$member->id}/{$operation->value}");
    }

    /** @return list<string> the tools for proposing among those listed */
    private function offered(string $token): array
    {
        $this->freshRequestState();

        return array_values(array_intersect(self::TOOLS, array_column($this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => 'Bearer '.$token])->assertOk()->json('result.tools'), 'name')));
    }

    private function ask(string $token, string $tool, array $arguments = []): TestResponse
    {
        $this->freshRequestState();

        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]], ['Authorization' => 'Bearer '.$token]);
    }

    public function test_an_ai_account_proposes_only_while_an_administrator_lets_it(): void
    {
        $token = $this->token($this->ai);
        $this->assertSame([], $this->offered($token));

        $this->operate($this->ai, MemberOperation::LetPropose)->assertSessionHas('status');
        $this->assertSame(self::TOOLS, $this->offered($token));
        $this->assertDatabaseHas('admin_operations', ['operation' => AdminOperationType::ProposingAllowed->value, 'actor_id' => $this->admin->id]);

        $diary = Diary::factory()->create(['visibility' => Visibility::Members]);
        $this->operate($this->ai, MemberOperation::StopProposing)->assertSessionHas('status');
        $this->assertSame([], $this->offered($token));
        $this->ask($token, 'propose-post-deletion', ['post_type' => 'diary', 'post_id' => $diary->id, 'category' => 'spam', 'explanation' => 'x'])
            ->assertJsonPath('error.message', 'Tool [propose-post-deletion] not found.');
        $this->assertDatabaseCount('ai_proposals', 0);
    }

    public function test_only_an_ai_account_is_let(): void
    {
        $person = Member::factory()->create();
        $this->operate($person, MemberOperation::LetPropose)->assertSessionHas('error');
        // Not by a row written some other way either.
        $person->forceFill(['proposes_since' => now()])->save();
        $this->assertSame([], $this->offered($this->token($person)));
    }

    public function test_neither_the_owner_nor_the_ai_lets_itself(): void
    {
        $this->logInMember($this->ai->owner);
        $this->post("/admin/members/{$this->ai->id}/let-propose");
        $this->assertFalse($this->ai->fresh()->mayPropose(ProposalLeave::Posts));
    }

    /** @return array<string, array{list<string>, list<string>}> */
    public static function tokens(): array
    {
        return [
            'read only' => [McpAbilities::granted(readOnly: true), ['list-proposals']],
            'from before the everyday tools' => [[McpAbilities::READ, McpAbilities::WRITE], []],
        ];
    }

    #[DataProvider('tokens')]
    public function test_a_token_that_may_not_write_does_not_propose(array $abilities, array $offered): void
    {
        $this->ai->forceFill(['proposes_since' => now()])->save();

        $this->assertSame($offered, $this->offered($this->token($this->ai, $abilities)));
    }

    public function test_a_proposal_changes_nothing_but_the_list(): void
    {
        $this->ai->forceFill(['proposes_since' => now()])->save();
        $token = $this->token($this->ai);
        $diary = Diary::factory()->create(['visibility' => Visibility::Members, 'body' => 'Buy pills at example.com now']);

        $this->ask($token, 'propose-post-deletion', [
            'post_type' => 'diary', 'post_id' => $diary->id, 'quote' => 'Buy pills', 'category' => 'spam', 'explanation' => "Sells\n\u{202E}pills\u{200B}\u{3164}\u{2800}",
        ])->assertJsonPath('result.structuredContent.state', 'waiting')->assertJsonPath('result.structuredContent.reviewUrl', url('/admin/proposals'));
        $this->ask($token, 'propose-stopping-login', [
            'member_id' => $diary->member_id, 'posts' => [['post_type' => 'diary', 'post_id' => $diary->id]], 'category' => 'spam', 'explanation' => 'Only sells.',
        ])->assertJsonPath('result.structuredContent.state', 'waiting');

        $this->assertModelExists($diary);
        $this->assertFalse($diary->member->fresh()->is_login_rejected);
        $this->assertDatabaseHas('ai_proposals', ['explanation' => 'Sells pills', 'proposer_id' => $this->ai->id, 'member_id' => $diary->member_id]);
        $this->ask($token, 'list-proposals')->assertJsonPath('result.structuredContent.proposals.*.state', ['waiting', 'waiting']);
    }

    public function test_it_proposes_only_on_what_it_may_read(): void
    {
        $this->ai->forceFill(['proposes_since' => now()])->save();
        $diary = Diary::factory()->create(['visibility' => Visibility::Friends]);

        $this->ask($this->token($this->ai), 'propose-post-deletion', ['post_type' => 'diary', 'post_id' => $diary->id, 'category' => 'spam', 'explanation' => 'x'])
            ->assertJsonPath('result.isError', true);
        $this->assertDatabaseCount('ai_proposals', 0);
    }
}
