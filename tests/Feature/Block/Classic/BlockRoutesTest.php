<?php

namespace Tests\Feature\Block\Classic;

use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BlockRoutesTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/block/list')->assertRedirect('/login');
        $this->get('/member/config?category=accessBlock')->assertRedirect('/login');
    }

    public function test_list_renders_blocks_and_add_form(): void
    {
        $member = Member::factory()->create();
        $blocked = Member::factory()->create(['name' => 'Mallory']);
        DB::table('member_blocks')->insert([
            'blocker_id' => $member->getKey(),
            'blocked_id' => $blocked->getKey(),
            'created_at' => now(),
        ]);

        $response = $this->actingAs($member)->get('/block/list');

        $response->assertOk();
        $response->assertSee('id="page_block_list"', false);
        $response->assertSee('Mallory');
        $response->assertSee('name="id"', false);
        // The Classic pager brackets the list, as op_include_pager_navigation does elsewhere.
        $this->assertSame(2, substr_count((string) $response->getContent(), 'class="pagerRelative"'));
    }

    public function test_list_without_blocks_renders_no_pager(): void
    {
        $member = Member::factory()->create();

        $response = $this->actingAs($member)->get('/block/list');

        $response->assertOk();
        $response->assertDontSee('class="pagerRelative"', false);
    }

    public function test_show_add_renders_confirmation(): void
    {
        $member = Member::factory()->create();
        $target = Member::factory()->create(['name' => 'Trent']);

        $response = $this->actingAs($member)->get('/block/add?id='.$target->getKey());

        $response->assertOk();
        $response->assertSee('Trent');
    }

    public function test_show_add_404_for_self(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/block/add?id='.$member->getKey())->assertNotFound();
    }

    public function test_show_add_404_when_viewer_already_blocks_target(): void
    {
        $member = Member::factory()->create();
        $target = Member::factory()->create();
        DB::table('member_blocks')->insert([
            'blocker_id' => $member->getKey(),
            'blocked_id' => $target->getKey(),
            'created_at' => now(),
        ]);

        $this->actingAs($member)->get('/block/add?id='.$target->getKey())->assertNotFound();
    }

    public function test_the_pages_say_what_a_block_means_for_ai_accounts(): void
    {
        $viewer = Member::factory()->create();
        $person = Member::factory()->create();
        $covers = 'Blocking a member also blocks all of their AI accounts';
        $stops = 'Blocking an AI account blocks only that account';
        $this->actingAs($viewer);

        // Nothing to explain where members can meet no AI account.
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, false);
        $this->get('/block/list')->assertOk()->assertDontSee($covers);
        $this->get("/block/add?id={$person->getKey()}")->assertOk()->assertDontSee($covers);

        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, true);
        $this->get('/block/list')->assertSee($covers);
        $this->setSnsSetting(SnsSettingKey::AiAccountsEnabled, false);

        // One that exists outlives the offer being switched off.
        $aiAccount = Member::factory()->aiAccount($person)->create();
        $this->get('/block/list')->assertSee($covers)->assertSee($stops);
        $this->get("/block/add?id={$person->getKey()}")->assertSee($covers)->assertDontSee($stops);
        $this->get("/block/add?id={$aiAccount->getKey()}")->assertSee($stops)->assertDontSee($covers);
    }

    public function test_submit_add_self_flashes_error(): void
    {
        $member = Member::factory()->create();

        $response = $this->actingAs($member)->post('/block/add', [
            'target_id' => $member->getKey(),
        ]);

        $response->assertRedirect(route('block.list'));
        $response->assertSessionHas('error');
        $this->assertDatabaseCount('member_blocks', 0);
    }

    public function test_submit_add_creates_block(): void
    {
        $member = Member::factory()->create();
        $target = Member::factory()->create();

        $response = $this->actingAs($member)->post('/block/add', [
            'target_id' => $target->getKey(),
        ]);

        $response->assertRedirect(route('block.list'));
        $this->assertDatabaseHas('member_blocks', [
            'blocker_id' => $member->getKey(),
            'blocked_id' => $target->getKey(),
        ]);
    }

    public function test_submit_add_twice_flashes_error(): void
    {
        $member = Member::factory()->create();
        $target = Member::factory()->create();
        DB::table('member_blocks')->insert([
            'blocker_id' => $member->getKey(),
            'blocked_id' => $target->getKey(),
            'created_at' => now(),
        ]);

        $response = $this->actingAs($member)->post('/block/add', [
            'target_id' => $target->getKey(),
        ]);

        $response->assertRedirect(route('block.list'));
        $response->assertSessionHas('error');
    }

    public function test_show_remove_renders_confirmation(): void
    {
        $member = Member::factory()->create();
        $target = Member::factory()->create(['name' => 'Oscar']);
        DB::table('member_blocks')->insert([
            'blocker_id' => $member->getKey(),
            'blocked_id' => $target->getKey(),
            'created_at' => now(),
        ]);

        $response = $this->actingAs($member)->get('/block/remove/'.$target->getKey());

        $response->assertOk();
        $response->assertSee('Oscar');
    }

    public function test_show_remove_404_when_not_blocked(): void
    {
        $member = Member::factory()->create();
        $target = Member::factory()->create();

        $this->actingAs($member)->get('/block/remove/'.$target->getKey())->assertNotFound();
    }

    public function test_submit_remove_deletes_block(): void
    {
        $member = Member::factory()->create();
        $target = Member::factory()->create();
        DB::table('member_blocks')->insert([
            'blocker_id' => $member->getKey(),
            'blocked_id' => $target->getKey(),
            'created_at' => now(),
        ]);

        $response = $this->actingAs($member)->post('/block/remove/'.$target->getKey());

        $response->assertRedirect(route('block.list'));
        $this->assertDatabaseMissing('member_blocks', [
            'blocker_id' => $member->getKey(),
            'blocked_id' => $target->getKey(),
        ]);
    }

    public function test_legacy_access_block_url_redirects_to_block_list(): void
    {
        $member = Member::factory()->create();

        $response = $this->actingAs($member)->get('/member/config?category=accessBlock');

        $response->assertStatus(302);
        $response->assertRedirect(route('block.list'));
    }

    public function test_member_config_with_another_category_renders_the_settings_page(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/member/config?category=profile')->assertOk();
    }

    public function test_list_sits_in_the_member_config_category_nav(): void
    {
        $member = Member::factory()->create();

        $content = (string) $this->actingAs($member)->get('/block/list')->assertOk()->getContent();

        // OpenPNE 3 drew access block as a member-config category under the pageNav sidemenu; block
        // is its own screen here, so no row is the current one and every row stays a link.
        $this->assertStringContainsString('<div class="dparts pageNav" id="pageNav">', $content);
        $this->assertStringContainsString('<div id="LayoutB" class="Layout">', $content);
        $this->assertStringContainsString(route('member.config', ['category' => 'general']), $content);
        $this->assertStringNotContainsString('class="current"', $content);
    }
}
