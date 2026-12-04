<?php

declare(strict_types=1);

namespace Tests\Feature\AiAccount;

use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthPurpose;
use App\Features\AiAccount\Actions\IssueMcpToken;
use App\Features\AiAccount\MemberSelector;
use App\Features\AiAccount\Serializers\AiAccountSerializer;
use App\Mcp\McpAbilities;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Models\ReauthGrant;
use App\Support\SnsSettingKey;
use Illuminate\Contracts\Session\Session;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;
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

    public function test_the_owner_mints_a_token_and_sees_it_once(): void
    {
        [$owner, $aiAccount] = $this->ownerWithAccount();

        $this->actingAs($owner)->post($this->tokensUrl($aiAccount), ['reauth_grant' => $this->grant($owner, $aiAccount)])
            ->assertRedirect(route('member.config.ai.show', ['member' => $aiAccount->getKey()]));

        $minted = PersonalAccessToken::sole();
        $this->assertTrue($minted->tokenable->is($aiAccount));
        $this->assertSame([McpAbilities::READ, McpAbilities::WRITE], $minted->abilities);

        $plainText = null;
        $this->actingAs($owner)->get("/member/config/ai/{$aiAccount->getKey()}")
            ->assertInertia(function (AssertableInertia $page) use (&$plainText) {
                $plainText = $page->toArray()['props']['tokens']['newToken'];
                $page->has('tokens.tokens', 1)->where('tokens.tokens.0.readOnly', false);
            });
        $this->assertTrue(PersonalAccessToken::findToken((string) $plainText)?->is($minted));

        $this->actingAs($owner)->get("/member/config/ai/{$aiAccount->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('tokens.newToken', null));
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

    public function test_a_resend_whose_answer_was_lost_shows_the_token_the_first_save_minted(): void
    {
        [$owner, $aiAccount] = $this->ownerWithAccount();
        $grant = $this->grant($owner, $aiAccount);

        $this->actingAs($owner)->post($this->tokensUrl($aiAccount), ['reauth_grant' => $grant, 'read_only' => '1']);
        $this->actingAs($owner)->post($this->tokensUrl($aiAccount), ['reauth_grant' => $grant, 'read_only' => '1'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', __('Access token issued.'));

        $minted = PersonalAccessToken::sole();
        $this->actingAs($owner)->get("/member/config/ai/{$aiAccount->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('tokens.newToken', fn ($shown) => PersonalAccessToken::findToken((string) $shown)?->is($minted) === true));
    }

    public function test_a_used_grant_says_its_token_was_issued_without_showing_one(): void
    {
        [$owner, $aiAccount] = $this->ownerWithAccount();
        $grant = $this->grant($owner, $aiAccount);
        $this->actingAs($owner)->post($this->tokensUrl($aiAccount), ['reauth_grant' => $grant]);
        $already = __('A token was already issued with this identity check. If it was not shown to you, revoke it and issue a new one.');

        // Another choice of reach is another save, and a token already shown is not shown again.
        $this->actingAs($owner)->post($this->tokensUrl($aiAccount), ['reauth_grant' => $grant, 'read_only' => '1'])
            ->assertSessionHas('status', $already);
        $this->actingAs($owner)->get("/member/config/ai/{$aiAccount->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('tokens.newToken', null));
        $this->actingAs($owner)->post($this->tokensUrl($aiAccount), ['reauth_grant' => $grant])
            ->assertSessionHas('status', $already);

        $this->assertSame(1, PersonalAccessToken::count());
    }

    public function test_minting_is_serialised_per_session(): void
    {
        $this->assertNotNull(Route::getRoutes()->getByName('member.config.ai.tokens.store')->locksFor());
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

    public function test_a_resend_shows_only_the_token_its_own_grant_minted(): void
    {
        [$owner, $aiAccount] = $this->ownerWithAccount();
        $this->actingAs($owner)->post($this->tokensUrl($aiAccount), ['reauth_grant' => $this->grant($owner, $aiAccount)]);
        // Used by a save whose answer this session never kept, while the first token's flash is still here.
        $later = $this->grant($owner, $aiAccount);
        ReauthGrant::whereKey($later)->update(['used_at' => now()->getTimestamp()]);

        $this->actingAs($owner)->post($this->tokensUrl($aiAccount), ['reauth_grant' => $later])
            ->assertSessionHas('status', __('A token was already issued with this identity check. If it was not shown to you, revoke it and issue a new one.'))
            ->assertSessionMissing(AiAccountSerializer::NEW_TOKEN);
    }

    public function test_a_minted_credential_is_shown_only_on_the_account_it_was_minted_for(): void
    {
        // The flash is one key for the whole session, and the page read from it need not be the
        // one the mint redirected to.
        [$owner, $aiAccount] = $this->ownerWithAccount();
        $other = Member::factory()->aiAccount($owner)->create();

        $this->actingAs($owner)->post($this->tokensUrl($aiAccount), ['reauth_grant' => $this->grant($owner, $aiAccount)]);
        $this->actingAs($owner)->get("/member/config/ai/{$other->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('tokens.newToken', null));

        $this->actingAs($owner)->post($this->tokensUrl($aiAccount), ['reauth_grant' => $this->grant($owner, $aiAccount)]);
        $this->actingAs($owner)->get("/member/config/ai/{$aiAccount->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page->whereNot('tokens.newToken', null));
    }

    public function test_a_read_only_token_carries_only_the_read_ability(): void
    {
        [$owner, $aiAccount] = $this->ownerWithAccount();

        $this->actingAs($owner)->post($this->tokensUrl($aiAccount), ['reauth_grant' => $this->grant($owner, $aiAccount), 'read_only' => '1'])
            ->assertRedirect();

        $this->assertSame([McpAbilities::READ], PersonalAccessToken::sole()->abilities);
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

        $this->actingAs($owner)->post($this->tokensUrl($aiAccount), ['reauth_grant' => $this->grant($owner, $aiAccount)]);
        $plainText = (string) session('ai_account.new_token')['token'];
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
        $this->actingAs($owner)->post($this->tokensUrl($aiAccount), ['reauth_grant' => $this->grant($owner, $aiAccount)])
            ->assertRedirect();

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
            $this->actingAs($owner)->post($this->tokensUrl($aiAccount), ['reauth_grant' => $this->grant($owner, $aiAccount)])->assertRedirect();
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
            public function __invoke(Member|MemberSelector $member, bool $readOnly = false, ?Session $session = null, mixed $grant = null): NewAccessToken
            {
                $owner = ($member instanceof Member ? $member : $member->member())->owner;
                Member::whereKey($owner->getKey())->update(['password' => bcrypt('changed-elsewhere')]);

                return parent::__invoke($member, $readOnly, $session, $grant);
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

        $this->post($this->tokensUrl($account), ['reauth_grant' => $this->grant($owner, $account)])
            ->assertRedirect(route('member.config.ai.show', ['member' => $account->getKey()]));

        $this->assertSame(1, $account->tokens()->count());
    }

    public function test_a_mint_that_passed_the_door_before_a_revocation_issues_nothing_for_an_owner_without_a_password(): void
    {
        [$owner, $account] = $this->passwordlessOwnerWithAccount();
        $this->app->bind(IssueMcpToken::class, fn () => new class extends IssueMcpToken
        {
            public function __invoke(Member|MemberSelector $member, bool $readOnly = false, ?Session $session = null, mixed $grant = null): NewAccessToken
            {
                Member::whereKey(($member instanceof Member ? $member : $member->member())->owner->getKey())->increment('session_generation');

                return parent::__invoke($member, $readOnly, $session, $grant);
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
