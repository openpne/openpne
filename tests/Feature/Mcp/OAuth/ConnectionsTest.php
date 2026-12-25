<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp\OAuth;

use App\Models\Member;
use App\Support\PruneOAuth;
use App\Support\SnsSettingKey;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use Tests\Concerns\CapturesSecurityLog;

class ConnectionsTest extends OAuthTestCase
{
    use CapturesSecurityLog;

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'modern_default']);
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
    }

    /** A live grant row pair, without the flow. */
    private function grant(Member $subject, array $scopes = ['mcp:use', 'mcp:read', 'mcp:write'], ?Client $client = null, bool $accessExpired = false, bool $refreshLive = true): Token
    {
        $client ??= Client::factory()->asPublic()->create(['name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']]);
        $access = Passport::token()->forceFill([
            'id' => Str::random(80), 'user_id' => $subject->getKey(), 'client_id' => $client->getKey(),
            'scopes' => $scopes, 'revoked' => false, 'expires_at' => $accessExpired ? now()->subHour() : now()->addHour(),
        ]);
        $access->save();
        Passport::refreshToken()->forceFill([
            'id' => Str::random(80), 'access_token_id' => $access->getKey(), 'revoked' => ! $refreshLive, 'expires_at' => now()->addDay(),
        ])->save();

        return $access;
    }

    public function test_the_settings_hub_lists_the_members_own_and_their_accounts_connections(): void
    {
        $viewer = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($viewer)->create(['name' => 'Scout']);
        $mine = $this->grant($viewer, ['mcp:use', 'mcp:read']);
        $mine->forceFill(['created_at' => now()->subMinute()])->save();
        $theirs = $this->grant($aiAccount);
        $this->grant(Member::factory()->aiAccount()->create());
        $this->grant($viewer, accessExpired: true, refreshLive: false);

        $this->actingAs($viewer, 'member')->get('/member/config')
            ->assertInertia(fn ($page) => $page
                ->has('form.connections.items', 2)
                ->missing('form.connections.requiresPassword')
                ->where('form.connections.items.0.client', $theirs->client_id)
                ->where('form.connections.items.0.subject', $aiAccount->getKey())
                ->where('form.connections.items.0.actor.name', 'Scout')
                ->where('form.connections.items.0.host', 'claude.ai')
                ->where('form.connections.items.0.readOnly', false)
                ->where('form.connections.items.1.client', $mine->client_id)
                ->where('form.connections.items.1.subject', $viewer->getKey())
                ->where('form.connections.items.1.actor', null)
                ->where('form.connections.items.1.readOnly', true));
    }

    public function test_the_list_says_what_no_live_token_of_the_connection_can_do(): void
    {
        $viewer = Member::factory()->create();
        $without = ['mcp:use', 'mcp:read', 'mcp:member'];
        $first = $this->grant($viewer, [...$without, 'mcp:write', 'mcp:messages']);
        $first->forceFill(['created_at' => now()->subMinute()])->save();
        $this->grant($viewer, $without, $first->client);
        $said = function (bool $readOnly, bool $withoutMessages) use ($viewer): void {
            $this->actingAs($viewer, 'member')->get('/member/config')->assertInertia(fn ($page) => $page->has('form.connections.items', 1)
                ->where('form.connections.items.0.readOnly', $readOnly)->where('form.connections.items.0.withoutMessages', $withoutMessages));
        };

        $said(false, false);
        $first->forceFill(['revoked' => true])->save();
        $said(true, true);

        config(['openpne.surface_mode' => 'classic_only']);
        $this->actingAs($viewer, 'member')->get('/member/config?category=ai')->assertSee('Without direct messages');
    }

    public function test_a_connection_from_before_the_newer_tools_says_to_connect_again_on_both_looks(): void
    {
        $viewer = Member::factory()->create();
        $this->grant($viewer);
        $client = Client::factory()->asPublic()->create(['name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']]);
        $hint = 'Connect again to use the newer tools';

        $this->actingAs($viewer, 'member')->get('/member/config')->assertInertia(fn ($page) => $page->where('form.connections.items.0.older', true));
        config(['openpne.surface_mode' => 'classic_only']);
        $this->get('/member/config?category=ai')->assertSee($hint);

        Passport::token()->newQuery()->delete();
        $this->grant($viewer, ['mcp:use', 'mcp:read', 'mcp:member'], $client);
        $this->get('/member/config?category=ai')->assertSee('claude.ai')->assertDontSee($hint);
    }

    public function test_the_hub_offers_no_section_while_nothing_is_connected(): void
    {
        $this->actingAs(Member::factory()->create(), 'member')->get('/member/config')
            ->assertInertia(fn ($page) => $page->missing('form.connections'));
    }

    public function test_an_expired_access_token_with_a_live_refresh_token_is_still_a_connection(): void
    {
        $viewer = Member::factory()->create();
        $this->grant($viewer, accessExpired: true);

        $this->actingAs($viewer, 'member')->get('/member/config')
            ->assertInertia(fn ($page) => $page->has('form.connections.items', 1));
    }

    public function test_ending_a_connection_asks_no_identity_check_and_takes_every_row_of_the_pair(): void
    {
        $this->captureSecurityLog();
        $viewer = Member::factory()->create();
        $access = $this->grant($viewer);
        // A rotation that happened after the page was rendered: the pair, not the row, is what ends.
        $rotated = $this->grant($viewer, client: $access->client);
        $access->forceFill(['revoked' => true])->save();
        $url = "/member/config/connections/{$access->client_id}/{$viewer->getKey()}/delete";

        $this->actingAs($viewer, 'member')->post($url)
            ->assertRedirect(route('member.config'))
            ->assertSessionHas('status');

        $this->assertDatabaseMissing('oauth_access_tokens', ['client_id' => $access->client_id]);
        $this->assertDatabaseMissing('oauth_refresh_tokens', ['access_token_id' => $rotated->getKey()]);
        $this->assertSame('connections', $this->assertOneSecurityEvent('token.revoked')['via']);
        $this->assertContains('throttle:ai-manage', Route::getRoutes()->getByName('member.config.connections.destroy')->gatherMiddleware());
    }

    public function test_one_connection_per_client_however_many_rows_rotation_left(): void
    {
        $viewer = Member::factory()->create();
        $first = $this->grant($viewer);
        $first->forceFill(['created_at' => now()->subDays(3)])->save();
        $latest = $this->grant($viewer, client: $first->client);

        $this->actingAs($viewer, 'member')->get('/member/config')
            ->assertInertia(fn ($page) => $page
                ->has('form.connections.items', 1)
                ->where('form.connections.items.0.lastRenewedAt', $latest->created_at->toIso8601String()));
    }

    public function test_someone_elses_connection_is_not_there_at_all(): void
    {
        $viewer = Member::factory()->create();
        $stranger = Member::factory()->create();
        $access = $this->grant($stranger);

        $this->actingAs($viewer, 'member')->post("/member/config/connections/{$access->client_id}/{$stranger->getKey()}/delete")
            ->assertNotFound();
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $access->getKey()]);
    }

    public function test_a_connection_can_be_ended_while_the_endpoint_is_switched_off(): void
    {
        $this->setSnsSetting(SnsSettingKey::FeatureMcpEnabled, false);
        $viewer = Member::factory()->create();
        $access = $this->grant($viewer);

        $this->actingAs($viewer, 'member')->post("/member/config/connections/{$access->client_id}/{$viewer->getKey()}/delete")
            ->assertRedirect(route('member.config'));
        $this->assertDatabaseMissing('oauth_access_tokens', ['id' => $access->getKey()]);
    }

    public function test_the_ai_account_page_counts_its_connections(): void
    {
        $viewer = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($viewer)->create();
        $live = $this->grant($aiAccount);
        $this->grant($aiAccount, client: $live->client);
        $this->grant($aiAccount, accessExpired: true, refreshLive: false);

        $this->actingAs($viewer, 'member')->get("/member/config/ai/{$aiAccount->getKey()}")
            ->assertInertia(fn ($page) => $page->where('tokens.connections', 1));
    }

    public function test_the_classic_ai_category_lists_and_ends_connections_too(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        $viewer = Member::factory()->create();
        $access = $this->grant($viewer);

        $this->actingAs($viewer, 'member')->get('/member/config?category=ai')
            ->assertOk()
            ->assertSee('member_config_connections')
            ->assertSee('claude.ai');

        $this->post("/member/config/connections/{$access->client_id}/{$viewer->getKey()}/delete")->assertRedirect();
        $this->assertDatabaseMissing('oauth_access_tokens', ['id' => $access->getKey()]);
    }

    public function test_the_classic_end_button_asks_for_nothing_but_the_press(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        $viewer = Member::factory()->create();
        $viewer->passkeys()->create(['name' => 'phone', 'credential_id' => Str::random(20), 'credential' => []]);
        $this->grant($viewer);

        $this->actingAs($viewer, 'member')->get('/member/config?category=ai')
            ->assertSee('member_config_connections')
            ->assertDontSee('name="current_password"', false)
            ->assertDontSee('name="recovery_code"', false);
    }

    public function test_classic_reaches_the_list_with_ai_accounts_switched_off(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, false);
        $viewer = Member::factory()->create();
        $this->grant($viewer);

        $this->actingAs($viewer, 'member')->get('/member/config?category=ai')
            ->assertOk()
            ->assertSee('member_config_connections');
    }

    public function test_a_clients_first_code_marks_it_used(): void
    {
        $viewer = Member::factory()->create();
        $client = $this->registerClient();
        $this->assertNull(Passport::client()->newQuery()->find($client['client_id'])->used_at);
        [, $challenge] = $this->pkce();

        $this->redirectQuery($this->consent($viewer, $this->authorizeUrl($client['client_id'], $challenge), ['actor' => 'self']));

        $this->assertNotNull(Passport::client()->newQuery()->find($client['client_id'])->used_at);
    }

    public function test_pruning_keeps_what_the_flow_still_needs(): void
    {
        $viewer = Member::factory()->create();
        $live = $this->grant($viewer);
        $expiredButRefreshable = $this->grant($viewer, accessExpired: true);
        $expiredButRefreshable->forceFill(['expires_at' => now()->subDays(8)])->save();
        $spent = $this->grant($viewer, accessExpired: true, refreshLive: false);
        Passport::refreshToken()->newQuery()->where('access_token_id', $spent->getKey())->update(['expires_at' => now()->subDays(8)]);
        $spent->forceFill(['expires_at' => now()->subDays(8)])->save();
        $justExpired = $this->grant($viewer, accessExpired: true, refreshLive: false);
        $freshClient = Client::factory()->asPublic()->create();
        $forgottenClient = Client::factory()->asPublic()->create(['created_at' => now()->subDays(8)]);
        // Used once, every row of it since ended or swept: the other side still holds this id.
        $onceUsedClient = Client::factory()->asPublic()->create(['created_at' => now()->subDays(40), 'used_at' => now()->subDays(40)]);
        // Unmarked, as a client from before the column, but still holding a live token.
        $unmarkedLive = Client::factory()->asPublic()->create(['created_at' => now()->subDays(8)]);
        $this->grant($viewer, client: $unmarkedLive);

        PruneOAuth::run();

        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $live->getKey()]);
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $expiredButRefreshable->getKey()]);
        $this->assertDatabaseMissing('oauth_access_tokens', ['id' => $spent->getKey()]);
        // Expired an hour ago: kept inside the grace window a refresh may still be in flight for.
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $justExpired->getKey()]);
        $this->assertDatabaseHas('oauth_clients', ['id' => $onceUsedClient->getKey()]);
        $this->assertDatabaseHas('oauth_clients', ['id' => $freshClient->getKey()]);
        $this->assertDatabaseMissing('oauth_clients', ['id' => $forgottenClient->getKey()]);
        $this->assertDatabaseHas('oauth_clients', ['id' => $unmarkedLive->getKey()]);
    }
}
