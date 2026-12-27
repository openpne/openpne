<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Mcp\ConnectionNote;
use App\Mcp\McpAbilities;
use App\Models\Member;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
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

        $this->assertStringContainsString('What is new on the whole site: read-front-page', $said);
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

    /** Neither the owner nor anyone else signs in as an AI account, so its own page is where the owner acts for it. */
    public function test_the_owner_of_an_ai_account_is_sent_to_the_page_of_the_account(): void
    {
        $said = $this->byLogin($ai = Member::factory()->aiAccount()->create(), McpAbilities::granted(readOnly: false));

        $this->assertStringContainsString("On http://localhost/member/config/ai/{$ai->getKey()} its owner has it join", $said);
        $this->assertStringContainsString('What it wrote its owner deletes on its page', $said);
        $this->assertStringNotContainsString('They delete what they wrote', $said);
    }

    public function test_a_person_who_chose_no_language_is_given_the_words_of_each(): void
    {
        $said = $this->byLogin(Member::factory()->create(['locale' => null]), McpAbilities::granted(readOnly: false));

        $this->assertStringContainsString('“Disconnect”', $said);
        $this->assertStringContainsString('“接続を切る”', $said);
    }

    /** Only the command line makes a token for a person, so no page has a box to tick or a button to end it. */
    public function test_a_persons_token_leads_to_the_server(): void
    {
        $person = Member::factory()->create();
        $token = $person->createToken('x', McpAbilities::granted(readOnly: true, messages: false))->accessToken;
        $said = ConnectionNote::for($person->withAccessToken($token));

        $this->assertStringContainsString('may only read. To change that, an administrator', $said);
        $this->assertStringNotContainsString('unticked', $said);
        $this->assertStringContainsString('An administrator of the site does, on the server.', $said);
    }

    public function test_the_addresses_given_open_on_either_look(): void
    {
        [$person, $other] = Member::factory()->count(2)->create();
        $connections = route('member.config', ['category' => 'ai']);
        $this->assertStringContainsString($connections, $this->byLogin($person, McpAbilities::granted(readOnly: false)));

        foreach (SurfaceMode::cases() as $mode) {
            $this->setSnsSetting(SnsSettingKey::SurfaceMode, $mode->value);
            $this->actingAs($person, 'member')->get($connections)->assertOk();
            $this->actingAs($person, 'member')->followingRedirects()->get("/message/chain/{$other->getKey()}")->assertOk();
        }
    }
}
