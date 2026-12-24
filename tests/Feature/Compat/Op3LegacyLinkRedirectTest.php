<?php

declare(strict_types=1);

namespace Tests\Feature\Compat;

use App\Http\Middleware\RedirectOpenpne2Urls;
use App\Models\Member;
use App\Support\Feature;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class Op3LegacyLinkRedirectTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_mailed_registration_link_lands_on_the_expired_notice_in_every_mode(): void
    {
        foreach (['invite', 'admin_only'] as $mode) {
            $this->setSnsSetting(SnsSettingKey::RegistrationMode, $mode);
            foreach (['/member/register/token/abc123', '/member/register?token=abc123'] as $url) {
                $this->get($url)
                    ->assertRedirect(route('login'))
                    ->assertSessionHas('status', __('This registration link is no longer valid. If you have already registered, please sign in; otherwise, ask to be invited again.'))
                    ->assertHeader('Referrer-Policy', 'no-referrer');
            }
        }

        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'open');
        $this->get('/member/register/token/abc123')
            ->assertRedirect(route('register'))
            ->assertSessionHas('status', __('This registration link is no longer valid. If you have already registered, please sign in; otherwise, enter your email again to get a new link.'));

        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'closed');
        $this->get('/member/register/token/abc123')->assertNotFound();
    }

    public function test_the_mail_settings_land_on_the_notification_settings(): void
    {
        $this->actingAs(Member::factory()->create())->get('/member/config?category=mail')
            ->assertRedirect(route('member.config', ['category' => 'notification']));
    }

    /** OpenPNE 3 answered these at its home too, for the links of a site that had moved from OpenPNE 2. */
    public function test_an_openpne2_address_lands_on_its_page(): void
    {
        foreach ([null, Member::factory()->create()] as $viewer) {
            $viewer === null ?: $this->actingAs($viewer);
            $this->get('/?m=pc&a=page_fh_diary&target_c_diary_id=5')->assertRedirect('/diary/5');
            $this->get('/?m=pc&a=page_c_home&target_c_commu_id=2')->assertRedirect('/community/2');
            $this->get('/?m=pc&a=page_fh_friend_list&target_c_member_id=3&page=2')->assertRedirect('/friend/list?id=3');
            $this->get('/?m=pc&a=page_fh_friend_list')->assertRedirect('/friend/list');
            $this->get('/?m=pc&a=page_c_member_list&target_c_commu_id=2')->assertRedirect('/community/member/list?id=2');
            $this->get('/?m=pc&a=page_h_diary_list_all')->assertRedirect('/diary/list');
        }
    }

    public function test_an_address_that_names_no_openpne2_page_stays_on_the_home(): void
    {
        $this->actingAs(Member::factory()->create());

        foreach (['a=page_h_home', 'a=page_fh_diary', 'a=page_c_member_list', 'a=page_fh_diary&target_c_diary_id=1%2F..', 'a=page_fh_diary&target_c_diary_id[]=1', 'a[]=page_fh_diary', 'a=x'] as $query) {
            $this->get('/?'.$query)->assertOk();
        }
    }

    public function test_every_openpne2_target_is_a_page(): void
    {
        foreach (RedirectOpenpne2Urls::PAGES as $page => [$path, $parameter]) {
            $route = Route::getRoutes()->match(Request::create(str_replace('{id}', '1', $path)));
            $this->assertFalse($route->isFallback, $page);
        }
    }

    public function test_the_activity_lists_land_on_the_timelines(): void
    {
        $viewer = Member::factory()->create();
        $other = Member::factory()->create();

        $this->actingAs($viewer)->get('/member/showActivity')->assertRedirect(route('timeline.member', ['member' => $viewer->getKey()]));
        $this->actingAs($viewer)->get('/member/showActivity?id='.$other->getKey())->assertRedirect(route('timeline.member', ['member' => $other->getKey()]));
        $this->actingAs($viewer)->get('/member/showActivity/id/'.$other->getKey())->assertRedirect(route('timeline.member', ['member' => $other->getKey()]));
        $this->actingAs($viewer)->get('/member/showActivity/page/2/id/'.$other->getKey())->assertRedirect(route('timeline.member', ['member' => $other->getKey()]));
        $this->actingAs($viewer)->get('/member/showActivity/page/2')->assertRedirect(route('timeline.member', ['member' => $viewer->getKey()]));
        $this->actingAs($viewer)->get('/member/showActivity/id/'.$other->getKey().'?id='.$viewer->getKey())->assertRedirect(route('timeline.member', ['member' => $other->getKey()]));
        $this->actingAs($viewer)->get('/member/showActivity?id=abc')->assertRedirect(route('timeline.member', ['member' => $viewer->getKey()]));
        $this->actingAs($viewer)->get('/member/showActivity?id[]=1')->assertRedirect(route('timeline.member', ['member' => $viewer->getKey()]));
        $this->actingAs($viewer)->get('/member/showAllMemberActivity')->assertRedirect(route('timeline.index'));
        $this->actingAs($viewer)->get('/friend/showActivity')->assertRedirect(route('timeline.friend'));
        $this->actingAs($viewer)->get('/friend/showActivity/page/2')->assertRedirect(route('timeline.friend'));
        $this->actingAs($viewer)->get('/member/showAllMemberActivity/page/3')->assertRedirect(route('timeline.index'));

        $this->setSnsSetting(Feature::Friend->settingKey(), false);
        $this->actingAs($viewer)->get('/friend/showActivity')->assertRedirect(route('timeline.index'));
    }

    public function test_the_activity_lists_need_login_and_the_timeline(): void
    {
        $this->get('/member/showActivity')->assertRedirect(route('login'));

        $this->setSnsSetting(Feature::Timeline->settingKey(), false);
        $this->actingAs(Member::factory()->create())->get('/friend/showActivity')->assertNotFound();
    }
}
