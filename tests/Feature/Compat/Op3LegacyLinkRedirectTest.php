<?php

declare(strict_types=1);

namespace Tests\Feature\Compat;

use App\Models\Member;
use App\Support\Feature;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
