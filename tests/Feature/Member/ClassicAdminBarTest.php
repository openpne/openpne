<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Models\EmailChangeRequest;
use App\Models\Member;
use App\Support\ClassicAdminBar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClassicAdminBarTest extends TestCase
{
    use RefreshDatabase;

    public function test_classic_pages_carry_the_bar_for_an_administrator_only(): void
    {
        $admin = Member::factory()->administrator()->create();
        foreach (['/', '/member/config'] as $page) {
            $html = $this->actingAs($admin, 'member')->get($page)->assertOk()->getContent();
            $this->assertMatchesRegularExpression(
                '~<nav id="opAdminBar".*href="'.preg_quote(e(url('/admin')), '~').'".*<form [^>]*action="'.preg_quote(e(route('member.config.admin_bar.hide')), '~').'">\s*<input type="hidden" name="_token"~s',
                $html,
            );
        }

        foreach ([Member::factory()->create(), Member::factory()->administrator()->create(['is_login_rejected' => true])] as $viewer) {
            $this->actingAs($viewer, 'member')->get('/member/config')
                ->assertOk()
                ->assertDontSee('opAdminBar', false)
                ->assertDontSee('pageNav_adminBar', false);
        }
    }

    public function test_a_page_drawn_in_reply_to_a_post_carries_no_bar_or_show_row(): void
    {
        $admin = Member::factory()->administrator()->create();
        $this->actingAs($admin, 'member');
        request()->setMethod('POST');

        $this->assertSame('', trim(view('layouts.partials.admin-bar')->render()));

        $admin->setClassicAdminBar(ClassicAdminBar::Hidden);
        $this->assertStringNotContainsString('pageNav_adminBar', view('components.member.config-sidemenu')->render());
    }

    public function test_modern_pages_carry_no_bar(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);

        $this->actingAs(Member::factory()->administrator()->create(), 'member')->get('/member/config')
            ->assertOk()
            ->assertDontSee('opAdminBar', false);
    }

    public function test_hiding_moves_the_way_in_to_the_settings_side_menu_until_shown_again(): void
    {
        $admin = Member::factory()->administrator()->create();

        $this->actingAs($admin, 'member')->from(url('/diary'))->post('/member/config/admin-bar/hide')
            ->assertRedirect('/diary');
        $this->assertSame(ClassicAdminBar::Hidden, $admin->fresh()->classicAdminBar());

        $this->get('/member/config')
            ->assertOk()
            ->assertDontSee('<nav id="opAdminBar"', false)
            ->assertSee(e(__('The admin bar is hidden. Bring it back from "Show the admin bar" in your settings.')), false)
            ->assertSee('<li id="pageNav_admin">', false)
            ->assertSee('<li id="pageNav_adminBar"><button type="submit" form="pageNav_adminBarForm">'.e(__('Show the admin bar')).'</button></li>', false)
            ->assertSee('<form id="pageNav_adminBarForm" method="post" action="'.e(route('member.config.admin_bar.show')).'" hidden><input type="hidden" name="_token"', false);

        $this->from(url('/block/list'))->post('/member/config/admin-bar/show')->assertRedirect('/block/list');
        $this->assertSame(ClassicAdminBar::Shown, $admin->fresh()->classicAdminBar());

        $this->get('/member/config')
            ->assertSee('<nav id="opAdminBar"', false)
            ->assertSee('<li id="pageNav_admin">', false)
            ->assertDontSee('pageNav_adminBar', false);
    }

    public function test_a_referer_from_another_site_lands_on_this_sites_own_page(): void
    {
        $this->actingAs(Member::factory()->administrator()->create(), 'member');

        $this->withHeader('Referer', 'https://elsewhere.example/page')->post('/member/config/admin-bar/hide')->assertRedirect(route('home'));
        $this->post('/member/config/admin-bar/show')->assertRedirect(route('member.config'));
        session()->setPreviousUrl(url('/diary'));
        $this->post('/member/config/admin-bar/hide')->assertRedirect('/diary');
        $this->post('/member/config/admin-bar/show')->assertRedirect('/diary');
        $this->withHeader('Referer', url('/search'))->post('/member/config/admin-bar/hide')->assertRedirect('/search');
        $this->withHeader('Referer', url('/search'))->post('/member/config/admin-bar/show')->assertRedirect('/search');
    }

    public function test_hiding_on_a_page_opened_by_a_mailed_link_returns_to_it(): void
    {
        $admin = Member::factory()->administrator()->create();
        $raw = str_repeat('a', 40);
        EmailChangeRequest::create(['member_id' => $admin->id, 'new_email' => 'new@example.com', 'token' => hash('sha256', $raw), 'created_at' => now()]);
        $page = route('member.config.email.confirm', ['token' => $raw]);

        $this->actingAs($admin, 'member')->get($page)->assertOk()
            ->assertSeeInOrder(['class="op-admin-bar__hide"', 'name="return" value="'.$page.'"', 'op-admin-bar__hide-btn'], false);
        $this->post('/member/config/admin-bar/hide', ['return' => $page])->assertRedirect($page);
        $this->get($page)->assertOk()->assertDontSee('name="return"', false);
        $this->get('/member/config?category=password')
            ->assertSeeInOrder(['id="pageNav_adminBarForm"', 'name="return" value="'.url('/member/config?category=password').'"'], false);
        $this->post('/member/config/admin-bar/show', ['return' => $page])->assertRedirect($page);
        session()->forget('_previous');
        $this->post('/member/config/admin-bar/show', ['return' => 'https://elsewhere.example/'])->assertRedirect(route('member.config'));
    }

    public function test_a_member_who_cannot_enter_the_panel_is_refused_and_stores_nothing(): void
    {
        $member = Member::factory()->create();
        $suspended = Member::factory()->administrator()->create(['is_login_rejected' => true]);

        foreach ([$member, $suspended] as $viewer) {
            foreach (['hide', 'show'] as $action) {
                $this->actingAs($viewer, 'member')->post("/member/config/admin-bar/{$action}")->assertForbidden();
            }
        }

        $this->assertDatabaseMissing('member_preferences', ['key' => 'classic_admin_bar']);
    }

    public function test_a_guest_is_sent_to_login_and_stores_nothing(): void
    {
        $this->post('/member/config/admin-bar/hide')->assertRedirect('/login');

        $this->assertDatabaseMissing('member_preferences', ['key' => 'classic_admin_bar']);
    }
}
