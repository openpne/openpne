<?php

declare(strict_types=1);

namespace Tests\Feature\AiAccount;

use App\Auth\Reauth\ReauthPurpose;
use App\Compat\RouteParityRegistry;
use App\Features\Group\GroupMembership;
use App\Features\Group\JoinPolicy;
use App\Features\Group\Queries\SearchGroups;
use App\Models\Group;
use App\Models\Member;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Models\Vendor\PersonalAccessToken;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Concerns\RecordsViteEntries;
use Tests\TestCase;

class AiAccountClassicTest extends TestCase
{
    use RecordsViteEntries;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'classic_default']);
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
    }

    public function test_the_category_lists_what_the_member_owns_and_offers_the_create_form(): void
    {
        $owner = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($owner)->create(['name' => 'Research helper']);

        $this->logInMember($owner)->get('/member/config?category=ai')
            ->assertOk()
            ->assertSee('id="member_config_ai"', false)
            ->assertSee('id="member_config_ai_create"', false)
            ->assertSee('Research helper')
            ->assertSee('href="'.route('member.config.ai.show', ['member' => $aiAccount->getKey()]).'"', false);
    }

    public function test_the_category_is_offered_to_owners_and_to_whoever_may_create_one(): void
    {
        $member = Member::factory()->create();
        $link = 'href="'.route('member.config', ['category' => 'ai']).'"';

        $this->logInMember($member)->get('/member/config')->assertSee($link, false);

        // The category also says how to connect an AI, while the MCP server is on (ConnectGuideTest).
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, false);
        $this->setSnsSetting(SnsSettingKey::FeatureMcpEnabled, false);

        $this->logInMember($member)->get('/member/config')->assertDontSee($link, false);
        $this->logInMember($member)->get('/member/config?category=ai')
            ->assertOk()
            ->assertSee('Please select the item')
            ->assertDontSee('id="member_config_ai"', false);

        $owner = Member::factory()->create();
        Member::factory()->aiAccount($owner)->create();
        $this->logInMember($owner)->get('/member/config?category=ai')
            ->assertOk()
            ->assertSee('id="member_config_ai"', false)
            ->assertSee('id="member_config_ai_disabled"', false)
            ->assertDontSee('id="member_config_ai_create"', false);
    }

    public function test_creating_from_the_category_form_lands_on_the_new_accounts_page(): void
    {
        $owner = Member::factory()->create();

        $this->logInMember($owner)->post('/member/config/ai', ['name' => 'Research helper'])
            ->assertRedirect(route('member.config.ai.show', ['member' => $owner->aiAccounts()->sole()->getKey()]));
    }

    public function test_a_refusal_lands_back_on_the_classic_category_page(): void
    {
        $this->setSnsSetting(SnsSettingKey::AiAccountLimit, 0);
        $owner = Member::factory()->create();

        $this->logInMember($owner)->post('/member/config/ai', ['name' => 'Research helper'])
            ->assertRedirect(route('member.config', ['category' => 'ai']))
            ->assertSessionHas('error');
    }

    public function test_the_account_page_renders_its_groups_and_its_delete_form(): void
    {
        $owner = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($owner)->create();
        $open = Group::factory()->create(['name' => 'Open group', 'register_policy' => JoinPolicy::Open]);

        $this->logInMember($owner)->get("/member/config/ai/{$aiAccount->getKey()}")
            ->assertOk()
            // The page opens the config sidemenu, so it needs the layout that floats it.
            ->assertSee('id="LayoutB"', false)
            ->assertSee('class="dparts pageNav"', false)
            ->assertSee('id="member_ai_account"', false)
            ->assertSee('id="member_ai_account_groups"', false)
            ->assertSee('id="member_ai_account_join"', false)
            ->assertSee('id="member_ai_account_delete"', false)
            ->assertSee('action="'.route('member.reauth.show', ['purpose' => 'ai-account-delete']).'"', false)
            ->assertDontSee('name="current_password"', false)
            ->assertSee('Open group');
    }

    public function test_the_delete_check_re_authenticates(): void
    {
        $owner = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($owner)->create();
        $check = route('member.reauth.show', ['purpose' => 'ai-account-delete', 'subject' => $aiAccount->getKey()]);

        $this->logInMember($owner)->get($check)->assertOk()
            ->assertSee(__('You are deleting :name. This cannot be undone.', ['name' => $aiAccount->name]));
        $this->from($check)
            ->post("/member/config/ai/{$aiAccount->getKey()}/delete", ['current_password' => 'not-the-password'])
            ->assertRedirect($check)
            ->assertSessionHasErrors('current_password');

        $this->assertNotNull($aiAccount->fresh());
    }

    public function test_the_account_page_carries_the_token_panel_and_mints_from_it(): void
    {
        $owner = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($owner)->create();
        $page = route('member.config.ai.show', ['member' => $aiAccount->getKey()]);

        $check = route('member.reauth.show', ['purpose' => 'ai-token']);
        $this->logInMember($owner)->get($page)
            ->assertOk()
            ->assertSee('id="member_ai_account_tokens"', false)
            ->assertSee('This AI account has no tokens.')
            ->assertSee('action="'.$check.'"', false)
            ->assertSee('name="subject" value="'.$aiAccount->getKey().'"', false)
            ->assertDontSee('name="reauth_grant"', false);

        $this->grantFor($owner, ReauthPurpose::AiToken, null, (string) Member::factory()->aiAccount($owner)->create()->getKey());
        $this->get($page)->assertSee('action="'.$check.'"', false)->assertDontSee('name="reauth_grant"', false);

        $grant = $this->grantFor($owner, ReauthPurpose::AiToken, null, (string) $aiAccount->getKey());
        // Posts once: a double click's second post would win the browser's tab and only meet the spent grant.
        $vite = $this->recordViteEntries();
        $this->get($page)->assertSee('name="reauth_grant" value="'.$grant.'" data-reauth-once', false)->assertDontSee('action="'.$check.'"', false);
        $this->assertContains('resources/js/reauth-submit-once-classic.ts', $vite->entries);

        // Drawn by the save itself: a redirect would have to carry the token through the session.
        $vite = $this->recordViteEntries();
        $minted = $this->post("/member/config/ai/{$aiAccount->getKey()}/tokens", ['reauth_grant' => $grant])
            ->assertOk()
            ->assertSee('id="Layout'.RouteParityRegistry::layout('member.config.ai.show').'"', false)
            ->assertSee('Access token issued.')
            ->assertSee('This token is shown only this once.')
            ->assertSee('data-shown-once', false)
            ->assertSee('action="'.$check.'"', false)
            ->assertSessionMissing('status');
        $this->assertContains('resources/js/shown-once-classic.ts', $vite->entries);
        $this->assertSame(1, preg_match('/<code>(\d+\|[A-Za-z0-9]+)<\/code>/', (string) $minted->getContent(), $shown));

        $token = $aiAccount->tokens()->sole();
        $this->assertTrue(PersonalAccessToken::findToken($shown[1])?->is($token));
        $this->logInMember($owner)->get($page)
            ->assertDontSee('This token is shown only this once.')
            ->assertDontSee($shown[1])
            ->assertDontSee('Access token issued.')
            ->assertSee(route('member.config.ai.tokens.destroy', ['member' => $aiAccount->getKey(), 'token' => $token->getKey()]));

        $this->logInMember($owner)->post("/member/config/ai/{$aiAccount->getKey()}/tokens/{$token->getKey()}/delete")
            ->assertRedirect($page);
        $this->assertSame(0, $aiAccount->tokens()->count());
    }

    public function test_the_page_a_mint_draws_pages_its_groups_through_the_account_page(): void
    {
        $owner = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($owner)->create();
        Group::factory()->count(SearchGroups::PER_PAGE + 1)->create();
        $this->logInMember($owner);
        $grant = $this->grantFor($owner, ReauthPurpose::AiToken, null, (string) $aiAccount->getKey());

        $this->post("/member/config/ai/{$aiAccount->getKey()}/tokens", ['reauth_grant' => $grant])
            ->assertOk()
            ->assertSee(e(route('member.config.ai.show', ['member' => $aiAccount->getKey(), 'page' => 2])), false)
            ->assertDontSee('/tokens?page=', false);
    }

    public function test_the_identity_box_carries_the_edit_forms_and_saves_them(): void
    {
        $field = Profile::factory()->preset('self_introduction')->create(['form_type' => 'textarea', 'is_edit_public_flag' => true]);
        $owner = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($owner)->create(['name' => 'Helper']);
        $page = route('member.config.ai.show', ['member' => $aiAccount->getKey()]);

        $this->logInMember($owner)->get($page)
            ->assertOk()
            ->assertSee('id="member_ai_account"', false)
            ->assertSee('action="'.route('member.config.ai.update', ['member' => $aiAccount->getKey()]).'"', false)
            ->assertSee('value="Helper"', false)
            ->assertSee('name="self_introduction"', false)
            // A file needs the encoding to arrive at all.
            ->assertSee('action="'.route('member.config.ai.avatar', ['member' => $aiAccount->getKey()]).'"', false)
            ->assertSee('enctype="multipart/form-data"', false);

        $this->logInMember($owner)->post("/member/config/ai/{$aiAccount->getKey()}", ['name' => 'Renamed', 'self_introduction' => 'Hello'])
            ->assertRedirect($page);

        $this->assertSame('Renamed', $aiAccount->fresh()->name);
        $this->assertSame('Hello', MemberProfile::query()
            ->where('member_id', $aiAccount->getKey())->where('profile_id', $field->getKey())->value('value'));
    }

    public function test_a_refused_rename_comes_back_to_the_page_with_its_error(): void
    {
        $owner = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($owner)->create(['name' => 'Helper']);
        $page = route('member.config.ai.show', ['member' => $aiAccount->getKey()]);

        $this->logInMember($owner)->from($page)->post("/member/config/ai/{$aiAccount->getKey()}", ['name' => ''])
            ->assertRedirect($page)
            ->assertSessionHasErrors('name');

        $this->assertSame('Helper', $aiAccount->fresh()->name);
    }

    public function test_the_classic_forms_upload_and_remove_the_image(): void
    {
        $owner = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($owner)->create();
        $page = route('member.config.ai.show', ['member' => $aiAccount->getKey()]);

        $this->logInMember($owner)->get($page)
            ->assertDontSee('action="'.route('member.config.ai.avatar.delete', ['member' => $aiAccount->getKey()]).'"', false);

        $this->logInMember($owner)->post("/member/config/ai/{$aiAccount->getKey()}/avatar", ['image' => UploadedFile::fake()->image('me.png', 10, 10)])
            ->assertRedirect($page);
        $this->assertSame(1, $aiAccount->fresh()->avatar()->count());

        $this->logInMember($owner)->get($page)
            ->assertSee('action="'.route('member.config.ai.avatar.delete', ['member' => $aiAccount->getKey()]).'"', false);

        $this->logInMember($owner)->post("/member/config/ai/{$aiAccount->getKey()}/avatar/delete")->assertRedirect($page);
        $this->assertSame(0, $aiAccount->fresh()->avatar()->count());
    }

    public function test_the_account_page_is_not_someone_elses_to_open(): void
    {
        $viewer = Member::factory()->create();
        $theirs = Member::factory()->aiAccount()->create();

        $this->logInMember($viewer)->get("/member/config/ai/{$theirs->getKey()}")->assertNotFound();
    }

    public function test_the_classic_forms_join_leave_and_delete(): void
    {
        $owner = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount($owner)->create();
        $group = Group::factory()->create(['register_policy' => JoinPolicy::Open]);
        $page = route('member.config.ai.show', ['member' => $aiAccount->getKey()]);

        $this->logInMember($owner)->post("/member/config/ai/{$aiAccount->getKey()}/groups/{$group->getKey()}/join")
            ->assertRedirect($page);
        $this->assertTrue(GroupMembership::isMember($group, $aiAccount));

        $this->logInMember($owner)->post("/member/config/ai/{$aiAccount->getKey()}/groups/{$group->getKey()}/quit")
            ->assertRedirect($page);
        $this->assertFalse(GroupMembership::isMember($group, $aiAccount));

        $this->logInMember($owner)->post("/member/config/ai/{$aiAccount->getKey()}/delete", ['current_password' => 'password'])
            ->assertRedirect(route('member.config', ['category' => 'ai']));
        $this->assertNull(Member::find($aiAccount->getKey()));
    }

    public function test_the_picture_field_states_the_cap(): void
    {
        config(['openpne.images.max_upload_kilobytes' => 1536]);
        $owner = Member::factory()->create(['locale' => 'ja']);
        $aiAccount = Member::factory()->aiAccount($owner)->create();

        $this->logInMember($owner)->get(route('member.config.ai.show', ['member' => $aiAccount->getKey()]))
            ->assertOk()
            ->assertSee(__('An image can be up to :size.', ['size' => '1536 KB']));
    }
}
