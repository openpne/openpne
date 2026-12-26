<?php

declare(strict_types=1);

namespace Tests\Feature\AiAccount;

use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthPurpose;
use App\Features\AiAccount\Actions\IssueMcpToken;
use App\Features\AiAccount\MemberSelector;
use App\Http\Middleware\NoStore;
use App\Mcp\McpAbilities;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Models\ReauthGrant;
use App\Models\Vendor\PersonalAccessToken;
use App\Support\SnsSettingKey;
use Illuminate\Contracts\Session\Session;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\NewAccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AiTokenSelfServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'modern_default']);
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
    }

    /** @return array{0: Member, 1: Member} owner and one AI account of theirs */
    private function ownerWithAccount(): array
    {
        $owner = Member::factory()->create();

        return [$owner, Member::factory()->aiAccount($owner)->create()];
    }

    private function tokensUrl(Member $aiAccount): string
    {
        return "/member/config/ai/{$aiAccount->getKey()}/tokens";
    }

    private function grant(Member $owner, Member $aiAccount): string
    {
        return $this->grantFor($owner, ReauthPurpose::AiToken, null, (string) $aiAccount->getKey());
    }

    public function test_minting_without_a_grant_starts_the_identity_check_again(): void
    {
        [$owner, $aiAccount] = $this->ownerWithAccount();

        $this->actingAs($owner)->post($this->tokensUrl($aiAccount))
            ->assertRedirect(route('member.reauth.show', ['purpose' => 'ai-token', 'subject' => $aiAccount->getKey()]))
            ->assertSessionHasErrors('reauth');
        $this->actingAs($owner)->post($this->tokensUrl($aiAccount), ['current_password' => 'password'])
            ->assertSessionHasErrors('reauth');
        $this->actingAs($owner)->postJson($this->tokensUrl($aiAccount))
            ->assertUnprocessable()
            ->assertJsonPath('errors.reauth.0', __('Some time has passed, so please confirm it is you again.'));

        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_revoking_a_token_asks_for_no_identity_check(): void
    {
        [$owner, $aiAccount] = $this->ownerWithAccount();
        $token = $aiAccount->createToken(McpAbilities::TOKEN_NAME, [McpAbilities::READ])->accessToken;

        $this->actingAs($owner)->post($this->tokensUrl($aiAccount)."/{$token->getKey()}/delete")
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', __('Access token revoked.'));

        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_the_owner_is_handed_the_token_in_the_answer_and_the_page_never_carries_it(): void
    {
        [$owner, $aiAccount] = $this->ownerWithAccount();

        $plainText = (string) $this->actingAs($owner)->postJson($this->tokensUrl($aiAccount), ['reauth_grant' => $this->grant($owner, $aiAccount)])
            ->assertCreated()
            ->assertJsonPath('status', __('Access token issued.'))
            ->assertSessionMissing('status')
            ->json('token');

        $minted = PersonalAccessToken::sole();
        $this->assertTrue($minted->tokenable->is($aiAccount));
        $this->assertSame([McpAbilities::READ, McpAbilities::WRITE, McpAbilities::MEMBER, McpAbilities::MESSAGES], $minted->abilities);
        $this->assertTrue(PersonalAccessToken::findToken($plainText)?->is($minted));
        // The Modern panel matches a revoked row to the shown token by this prefix.
        $this->assertStringStartsWith($minted->getKey().'|', $plainText);

        $page = $this->actingAs($owner)->get("/member/config/ai/{$aiAccount->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('tokens.tokens', 1)->where('tokens.tokens.0.readOnly', false)->missing('tokens.newToken')
                ->where('flash.status', null));
        $this->assertStringNotContainsString(self::secret($plainText), (string) $page->getContent());
    }

    private static function secret(string $plainText): string
    {
        $secret = explode('|', $plainText, 2)[1] ?? '';
        self::assertGreaterThan(20, strlen($secret));

        return $secret;
    }

    /** @return array<string, array{bool}> */
    public static function transports(): array
    {
        return ['Modern, JSON' => [true], 'Classic, a form' => [false]];
    }

    #[DataProvider('transports')]
    public function test_the_saved_session_never_holds_the_minted_token(bool $json): void
    {
        config(['session.driver' => 'database']);
        $this->app->forgetInstance('session.store');
        $this->app['session']->forgetDrivers();
        [$owner, $aiAccount] = $this->ownerWithAccount();
        $form = ['reauth_grant' => $this->grant($owner, $aiAccount)];

        $answer = $json
            ? (string) $this->actingAs($owner, 'member')->postJson($this->tokensUrl($aiAccount), $form)->assertCreated()->json('token')
            : (string) $this->actingAs($owner, 'member')->post($this->tokensUrl($aiAccount), $form)->assertOk()->getContent();

        $stored = base64_decode((string) DB::table('sessions')->where('id', session()->getId())->value('payload'));
        // The row this request saved: the grant slot it spent is still in it.
        $this->assertStringContainsString($form['reauth_grant'], $stored);
        $this->assertSame(1, PersonalAccessToken::count());
        $this->assertSame(1, preg_match('/\d+\|([A-Za-z0-9]{40,})/', $answer, $shown));
        $this->assertStringNotContainsString($shown[1], $stored);
    }

    #[DataProvider('transports')]
    public function test_no_cache_stores_the_answer_to_a_mint(bool $json): void
    {
        [$owner, $aiAccount] = $this->ownerWithAccount();
        $form = ['reauth_grant' => $this->grant($owner, $aiAccount)];

        ($json ? $this->actingAs($owner)->postJson($this->tokensUrl($aiAccount), $form) : $this->actingAs($owner)->post($this->tokensUrl($aiAccount), $form))
            ->assertSuccessful()
            ->assertHeader('Cache-Control', NoStore::HEADER);
    }

    public function test_the_identity_check_issues_a_grant_for_the_account_it_names(): void
    {
        [$owner, $aiAccount] = $this->ownerWithAccount();

        $grant = $this->logInMember($owner)
            ->postJson('/member/reauth/ai-token', ['current_password' => 'password', 'subject' => (string) $aiAccount->getKey()])
            ->assertCreated()
            ->json('grant');

        $this->post($this->tokensUrl($aiAccount), ['reauth_grant' => $grant])->assertSessionHasNoErrors();
        $this->assertSame(1, $aiAccount->tokens()->count());
    }

    public function test_the_identity_check_refuses_a_subject_that_is_not_the_viewers_ai_account(): void
    {
        [$owner, $aiAccount] = $this->ownerWithAccount();
        [, $theirs] = $this->ownerWithAccount();
        $id = (string) $aiAccount->getKey();

        foreach ([null, (string) $theirs->getKey(), (string) $owner->getKey(), '0'.$id, '+'.$id, '999999'] as $subject) {
            Cache::flush(); // the probes outnumber the identity check's per-minute limit
            $body = ['current_password' => 'password'] + ($subject === null ? [] : ['subject' => $subject]);
            $this->logInMember($owner)->postJson('/member/reauth/ai-token', $body)->assertNotFound();
            $this->get(route('member.reauth.show', ['purpose' => 'ai-token', 'subject' => $subject]))->assertNotFound();
        }

        $this->assertDatabaseCount('reauth_grants', 0);
    }

    public function test_another_accounts_grant_mints_nothing(): void
    {
        [$owner, $aiAccount] = $this->ownerWithAccount();
        $other = Member::factory()->aiAccount($owner)->create();
        $grant = $this->grant($owner, $other);

        $this->actingAs($owner)->post($this->tokensUrl($aiAccount), ['reauth_grant' => $grant])
            ->assertSessionHasErrors('reauth');

        $this->assertSame(0, PersonalAccessToken::count());
        $this->assertNull(ReauthGrant::findOrFail($grant)->used_at);
    }

    public function test_a_resend_whose_answer_was_lost_says_a_token_was_issued_and_mints_no_second(): void
    {
        [$owner, $aiAccount] = $this->ownerWithAccount();
        $form = ['reauth_grant' => $this->grant($owner, $aiAccount), 'read_only' => true];
        $secret = self::secret((string) $this->actingAs($owner)->postJson($this->tokensUrl($aiAccount), $form)->assertCreated()->json('token'));
        $already = __('A token was already issued with this identity check. If it was not shown to you, revoke it and issue a new one.');

        // The page shows what the answer says: a flash would be spent by whichever request came next.
        $resent = $this->actingAs($owner)->postJson($this->tokensUrl($aiAccount), $form)
            ->assertConflict()
            ->assertExactJson(['status' => $already])
            ->assertSessionMissing('status');
        $this->assertStringNotContainsString($secret, (string) $resent->getContent());
        $this->actingAs($owner)->getJson('/unread-counts')->assertOk();
        $this->actingAs($owner)->get("/member/config/ai/{$aiAccount->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('flash.status', null));
        $this->actingAs($owner)->post($this->tokensUrl($aiAccount), $form)
            ->assertRedirect(route('member.config.ai.show', ['member' => $aiAccount->getKey()]))
            ->assertSessionHas('status', $already);

        $this->assertSame(1, PersonalAccessToken::count());
    }

    public function test_a_used_grant_says_its_token_was_issued_without_showing_one(): void
    {
        [$owner, $aiAccount] = $this->ownerWithAccount();
        $grant = $this->grant($owner, $aiAccount);
        $this->actingAs($owner)->post($this->tokensUrl($aiAccount), ['reauth_grant' => $grant]);
        $already = __('A token was already issued with this identity check. If it was not shown to you, revoke it and issue a new one.');

        $this->actingAs($owner)->post($this->tokensUrl($aiAccount), ['reauth_grant' => $grant, 'read_only' => '1'])
            ->assertSessionHas('status', $already);
        $this->actingAs($owner)->post($this->tokensUrl($aiAccount), ['reauth_grant' => $grant])
            ->assertSessionHas('status', $already);

        $this->assertSame(1, PersonalAccessToken::count());
    }

    public function test_a_grant_used_on_another_ai_account_asks_again(): void
    {
        [$owner, $aiAccount] = $this->ownerWithAccount();
        $other = Member::factory()->aiAccount($owner)->create();
        $grant = $this->grant($owner, $aiAccount);
        $this->actingAs($owner)->post($this->tokensUrl($aiAccount), ['reauth_grant' => $grant]);

        $this->actingAs($owner)->post($this->tokensUrl($other), ['reauth_grant' => $grant])
            ->assertRedirect(route('member.reauth.show', ['purpose' => 'ai-token', 'subject' => $other->getKey()]))
            ->assertSessionHasErrors('reauth')
            ->assertSessionMissing('status');

        $this->assertSame(0, $other->tokens()->count());
    }

    public function test_a_page_from_before_json_is_reloaded_rather_than_handed_a_token_it_cannot_show(): void
    {
        [$owner, $aiAccount] = $this->ownerWithAccount();
        $grant = $this->grant($owner, $aiAccount);

        $this->actingAs($owner)->withHeaders(['X-Inertia' => 'true'])->post($this->tokensUrl($aiAccount), ['reauth_grant' => $grant])
            ->assertConflict()
            ->assertHeader('X-Inertia-Location', route('member.config.ai.show', ['member' => $aiAccount->getKey()]));

        $this->assertSame(0, PersonalAccessToken::count());
        $this->assertNull(ReauthGrant::findOrFail($grant)->used_at);
    }

    public function test_minting_is_serialised_per_session(): void
    {
        $this->assertNotNull(Route::getRoutes()->getByName('member.config.ai.tokens.store')->locksFor());
    }

    public function test_a_token_for_the_settings_alone_reads_no_post(): void
    {
        [$owner, $aiAccount] = $this->ownerWithAccount();
        $page = fn () => $this->actingAs($owner)->get("/member/config/ai/{$aiAccount->getKey()}");
        $page()->assertInertia(fn (AssertableInertia $page) => $page->where('tokens.offersSettingsOnly', false));
        $aiAccount->forceFill(['proposes_settings_since' => now()])->save();

        $this->actingAs($owner)->postJson($this->tokensUrl($aiAccount), ['reauth_grant' => $this->grant($owner, $aiAccount), 'settings_only' => true])->assertCreated();

        $this->assertSame([McpAbilities::SETTINGS, McpAbilities::WRITE], PersonalAccessToken::sole()->abilities);
        $page()->assertInertia(fn (AssertableInertia $page) => $page->where('tokens.offersSettingsOnly', true)
            ->where('tokens.tokens.0.settingsOnly', true)->where('tokens.tokens.0.older', false));
        config(['openpne.surface_mode' => 'classic_only']);
        $this->grant($owner, $aiAccount);
        $page()->assertSee('Site settings only')->assertSee('name="settings_only"', false);
    }

    public function test_a_read_only_token_carries_only_the_read_ability(): void
    {
        [$owner, $aiAccount] = $this->ownerWithAccount();

        $this->actingAs($owner)->postJson($this->tokensUrl($aiAccount), ['reauth_grant' => $this->grant($owner, $aiAccount), 'read_only' => true])
            ->assertCreated();

        $this->assertSame([McpAbilities::READ, McpAbilities::MEMBER, McpAbilities::MESSAGES], PersonalAccessToken::sole()->abilities);
        $this->actingAs($owner)->get("/member/config/ai/{$aiAccount->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('tokens.tokens.0.readOnly', true));
    }

    public function test_the_owner_revokes_one_token_and_leaves_the_others(): void
    {
        [$owner, $aiAccount] = $this->ownerWithAccount();
        $doomed = $aiAccount->createToken(McpAbilities::TOKEN_NAME, [McpAbilities::READ])->accessToken;
        $survivor = $aiAccount->createToken(McpAbilities::TOKEN_NAME, [McpAbilities::READ])->accessToken;

        $this->actingAs($owner)
            ->post($this->tokensUrl($aiAccount)."/{$doomed->getKey()}/delete")
            ->assertRedirect(route('member.config.ai.show', ['member' => $aiAccount->getKey()]));

        $this->assertSame([$survivor->getKey()], PersonalAccessToken::pluck('id')->all());
    }

    public function test_a_token_that_is_not_this_accounts_is_not_there(): void
    {
        [$owner, $aiAccount] = $this->ownerWithAccount();
        [, $theirAccount] = $this->ownerWithAccount();
        $theirs = $theirAccount->createToken(McpAbilities::TOKEN_NAME, [McpAbilities::READ])->accessToken;
        $otherPurpose = $aiAccount->createToken('other', ['reporting'])->accessToken;

        foreach ([$theirs->getKey(), $otherPurpose->getKey(), 999999] as $id) {
            $this->actingAs($owner)
                ->post($this->tokensUrl($aiAccount)."/{$id}/delete")
                ->assertNotFound();
        }

        $this->assertSame(2, PersonalAccessToken::count());
    }

    public function test_someone_elses_ai_account_has_no_tokens_to_manage(): void
    {
        $viewer = Member::factory()->create();
        [, $theirs] = $this->ownerWithAccount();
        $token = $theirs->createToken(McpAbilities::TOKEN_NAME, [McpAbilities::READ])->accessToken;

        $this->actingAs($viewer)->post($this->tokensUrl($theirs), ['reauth_grant' => $this->grantFor($viewer, ReauthPurpose::AiToken)])
            ->assertNotFound();
        $this->actingAs($viewer)->post($this->tokensUrl($theirs)."/{$token->getKey()}/delete")
            ->assertNotFound();

        // A human member's own account is not mintable from this screen either.
        $this->actingAs($viewer)->post("/member/config/ai/{$viewer->getKey()}/tokens")
            ->assertNotFound();

        $this->assertSame([$token->getKey()], PersonalAccessToken::pluck('id')->all());
    }

    /**
     * @param  list<TestResponse>  $probes  refusals that must be told apart by nothing at all
     */
    private function assertIndistinguishable(array $probes): void
    {
        $first = array_shift($probes);
        // Plain assertSame rather than assertNotFound: a validation redirect carries errors whose
        // diagnostics would obscure the mismatch this is here to report.
        $this->assertSame(404, $first->status(), 'the refusal must be a 404');
        $first->assertSessionHasNoErrors();

        foreach ($probes as $i => $probe) {
            $this->assertSame($first->status(), $probe->status(), "probe {$i} answered a different status");
            $this->assertSame($first->getContent(), $probe->getContent(), "probe {$i} answered a different body");
            $probe->assertSessionHasNoErrors();
        }
    }

    public function test_a_refused_mint_reads_the_same_whatever_the_id_names(): void
    {
        // A grant error where the other answers 404 would say "this id is an AI account", for any
        // id the sender cares to try.
        $viewer = Member::factory()->create();
        [, $theirs] = $this->ownerWithAccount();

        $probes = [];
        foreach ([[], ['reauth_grant' => 'not-a-grant']] as $payload) {
            foreach ([$theirs->getKey(), 999999] as $id) {
                $probes[] = $this->actingAs($viewer)->post("/member/config/ai/{$id}/tokens", $payload);
            }
        }
        $probes[] = $this->actingAs($viewer)->post("/member/config/ai/{$viewer->getKey()}/tokens");

        $this->assertIndistinguishable($probes);
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_a_refused_revoke_reads_the_same_whatever_the_id_names(): void
    {
        $viewer = Member::factory()->create();
        [, $theirs] = $this->ownerWithAccount();
        $token = $theirs->createToken(McpAbilities::TOKEN_NAME, [McpAbilities::READ])->accessToken;
        $id = $token->getKey();

        $probes = [
            $this->actingAs($viewer)->post("/member/config/ai/{$theirs->getKey()}/tokens/{$id}/delete"),
            $this->actingAs($viewer)->post("/member/config/ai/{$theirs->getKey()}/tokens/{$id}/delete", ['confirm' => '1']),
            $this->actingAs($viewer)->post("/member/config/ai/999999/tokens/{$id}/delete"),
            $this->actingAs($viewer)->post("/member/config/ai/{$viewer->getKey()}/tokens/{$id}/delete"),
        ];

        $this->assertIndistinguishable($probes);
        $this->assertSame([$id], PersonalAccessToken::pluck('id')->all());
    }

    public function test_an_ai_account_of_a_frozen_owner_is_refused_rather_than_minted_for(): void
    {
        // Barely reachable — a ban ends the owner's sessions — so this is the belt: the mint asks
        // the freeze question again, on the locked rows, whatever the session says.
        [$owner, $aiAccount] = $this->ownerWithAccount();
        $this->actingAs($owner);
        $owner->forceFill(['is_login_rejected' => true])->save();

        $grant = $this->grant($owner, $aiAccount);
        $this->post($this->tokensUrl($aiAccount), ['reauth_grant' => $grant])
            ->assertSessionHas('error', __('This AI account cannot be given a token right now.'));
        $this->postJson($this->tokensUrl($aiAccount), ['reauth_grant' => $grant])
            ->assertConflict()
            ->assertExactJson(['error' => __('This AI account cannot be given a token right now.')])
            ->assertSessionMissing('error');

        $this->assertSame(0, PersonalAccessToken::count());
        $this->assertNull(ReauthGrant::findOrFail($grant)->used_at);
    }

    public function test_a_token_minted_here_works_at_the_endpoint_until_it_is_revoked(): void
    {
        $this->setSnsSetting(SnsSettingKey::FeatureMcpEnabled, true);
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
        [$owner, $aiAccount] = $this->ownerWithAccount();
        $group = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $aiAccount->getKey()]);

        $plainText = (string) $this->actingAs($owner)->postJson($this->tokensUrl($aiAccount), ['reauth_grant' => $this->grant($owner, $aiAccount)])->json('token');
        $token = PersonalAccessToken::sole();

        $call = fn (): TestResponse => $this->postJson('/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => 'post-talk-message', 'arguments' => ['group_id' => $group->getKey(), 'body' => 'from the client']],
        ], ['Authorization' => 'Bearer '.$plainText]);

        $this->freshRequestState();
        $call()->assertOk();
        $this->assertDatabaseHas('group_messages', [
            'group_id' => $group->getKey(),
            'member_id' => $aiAccount->getKey(),
            'body' => 'from the client',
        ]);

        // Named guard: the endpoint's own middleware left `sanctum` as the default one, and an
        // unqualified actingAs would hand the owner to that guard rather than to the session.
        $this->freshRequestState();
        $this->actingAs($owner, 'member')
            ->post($this->tokensUrl($aiAccount)."/{$token->getKey()}/delete")
            ->assertRedirect(route('member.config.ai.show', ['member' => $aiAccount->getKey()]));

        $this->freshRequestState();
        $call()->assertUnauthorized();
        $this->assertSame(1, $group->messages()->count());
    }

    public function test_a_token_is_minted_while_the_endpoint_is_switched_off(): void
    {
        [$owner, $aiAccount] = $this->ownerWithAccount();
        $this->setSnsSetting(SnsSettingKey::FeatureMcpEnabled, false);

        $this->actingAs($owner)->get("/member/config/ai/{$aiAccount->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('tokens.mcpEnabled', false));
        $this->actingAs($owner)->postJson($this->tokensUrl($aiAccount), ['reauth_grant' => $this->grant($owner, $aiAccount)])
            ->assertCreated();

        $this->assertSame(1, PersonalAccessToken::count());
    }

    public function test_the_token_posts_draw_on_the_same_budget_as_the_other_management_posts(): void
    {
        foreach (['member.config.ai.tokens.store', 'member.config.ai.tokens.destroy'] as $name) {
            $this->assertContains(
                'throttle:ai-manage',
                Route::getRoutes()->getByName($name)->gatherMiddleware(),
                "route [{$name}] lost throttle:ai-manage",
            );
        }

        [$owner, $aiAccount] = $this->ownerWithAccount();

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($owner)->postJson($this->tokensUrl($aiAccount), ['reauth_grant' => $this->grant($owner, $aiAccount)])->assertCreated();
        }

        $this->actingAs($owner)->post($this->tokensUrl($aiAccount))->assertStatus(429);
        $this->assertSame(5, PersonalAccessToken::count());
    }

    public function test_a_guest_is_sent_to_the_login_screen(): void
    {
        [, $aiAccount] = $this->ownerWithAccount();

        $this->post($this->tokensUrl($aiAccount))->assertRedirect(route('login'));
    }

    public function test_a_mint_that_passed_the_door_before_a_password_change_issues_nothing(): void
    {
        [$owner, $account] = $this->ownerWithAccount();

        // The password changes after auth.session let the request in and before the rows are locked.
        $this->app->bind(IssueMcpToken::class, fn () => new class extends IssueMcpToken
        {
            public function __invoke(Member|MemberSelector $member, bool $readOnly = false, ?Session $session = null, mixed $grant = null, bool $messages = true, bool $settingsOnly = false): NewAccessToken
            {
                $owner = ($member instanceof Member ? $member : $member->member())->owner;
                Member::whereKey($owner->getKey())->update(['password' => bcrypt('changed-elsewhere')]);

                return parent::__invoke($member, $readOnly, $session, $grant, $messages);
            }
        });

        $this->actingAs($owner, 'member')
            ->post("/member/config/ai/{$account->getKey()}/tokens", ['reauth_grant' => $this->grant($owner, $account)])
            ->assertRedirect(route('login'));

        $this->assertSame(0, $account->tokens()->count());
        $this->assertGuest('member');
    }

    /** @return array{0: Member, 1: Member} an owner signed in with no password on the row, and their AI account */
    private function passwordlessOwnerWithAccount(): array
    {
        [$owner, $account] = $this->ownerWithAccount();
        DB::table('members')->where('id', $owner->getKey())->update(['password' => null]);
        $owner = $owner->fresh();
        $this->actingAs($owner, 'member');

        return [$owner, $account];
    }

    public function test_an_owner_without_a_password_mints_on_a_grant(): void
    {
        [$owner, $account] = $this->passwordlessOwnerWithAccount();

        $this->postJson($this->tokensUrl($account), ['reauth_grant' => $this->grant($owner, $account)])
            ->assertCreated();

        $this->assertSame(1, $account->tokens()->count());
    }

    public function test_a_mint_that_passed_the_door_before_a_revocation_issues_nothing_for_an_owner_without_a_password(): void
    {
        [$owner, $account] = $this->passwordlessOwnerWithAccount();
        $this->app->bind(IssueMcpToken::class, fn () => new class extends IssueMcpToken
        {
            public function __invoke(Member|MemberSelector $member, bool $readOnly = false, ?Session $session = null, mixed $grant = null, bool $messages = true, bool $settingsOnly = false): NewAccessToken
            {
                Member::whereKey(($member instanceof Member ? $member : $member->member())->owner->getKey())->increment('session_generation');

                return parent::__invoke($member, $readOnly, $session, $grant, $messages);
            }
        });

        $this->post($this->tokensUrl($account), ['reauth_grant' => $this->grant($owner, $account)])->assertRedirect(route('login'));

        $this->assertSame(0, $account->tokens()->count());
        $this->assertGuest('member');
    }

    public function test_the_classic_check_names_the_account_and_returns_to_it(): void
    {
        config(['openpne.surface_mode' => 'classic_only']);
        $owner = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($owner)->create(['name' => 'Helper']);
        $this->logInMember($owner);

        $this->get(route('member.reauth.show', ['purpose' => 'ai-token', 'subject' => (string) $aiAccount->getKey()]))->assertOk()
            ->assertSee(__('Before you issue an access token for :name, we will confirm it is you.', ['name' => 'Helper']))
            ->assertSee('name="subject" value="'.$aiAccount->getKey().'"', false);

        $this->post('/member/reauth/ai-token', ['current_password' => 'password', 'subject' => (string) $aiAccount->getKey()])
            ->assertRedirect(route('member.config.ai.show', ['member' => $aiAccount->getKey()]));
        $this->assertSame(ReauthGrants::digest('subject', (string) $aiAccount->getKey()), ReauthGrant::sole()->subject);
    }
}
