<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Mcp\ConnectionNote;
use App\Mcp\McpAbilities;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Laravel\Passport\AccessToken;

/** docs/internals/mcp.md, "What a connection is told of itself". */
final class ConnectionNoteTest extends McpTestCase
{
    private function byLogin(Member $member, array $abilities): string
    {
        return ConnectionNote::for($member->withAccessToken(new AccessToken(['oauth_client_id' => 'c', 'oauth_scopes' => $abilities])));
    }

    public function test_the_instructions_end_with_what_the_connection_may_do(): void
    {
        $ai = Member::factory()->aiAccount()->create();
        $params = ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'x', 'version' => '1']];
        $said = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => $params], ['Authorization' => 'Bearer '.$this->token($ai)])->assertOk()->json('result.instructions');

        $this->assertStringContainsString('begin with read-front-page', $said);
        $this->assertStringContainsString('You act here as an AI account', $said);
        $this->assertStringContainsString("/member/config/ai/{$ai->getKey()}", $said);
    }

    public function test_what_the_person_left_out_is_named_in_the_words_of_their_screen(): void
    {
        $person = Member::factory()->create(['locale' => 'ja']);

        $limited = $this->byLogin($person, McpAbilities::granted(readOnly: true, messages: false));
        $this->assertStringContainsString('may only read', $limited);
        $this->assertStringContainsString('Direct messages are left out', $limited);
        $this->assertStringContainsString('“メッセージのやりとりも任せる（相手が書いた文もAIが読みます）”', $limited);
        $this->assertStringContainsString('under “接続済みのアプリ”, with “接続を切る”', $limited);

        $whole = $this->byLogin($person, McpAbilities::granted(readOnly: false));
        $this->assertStringNotContainsString('may only read', $whole);
        $this->assertStringNotContainsString('left out', $whole);
    }

    public function test_messages_are_not_spoken_of_on_a_site_without_them(): void
    {
        $this->setSnsSetting(SnsSettingKey::FeatureDirectMessageEnabled, false);

        $this->assertStringNotContainsString('Direct messages', $this->byLogin(Member::factory()->create(), McpAbilities::granted(readOnly: false, messages: false)));
    }
}
