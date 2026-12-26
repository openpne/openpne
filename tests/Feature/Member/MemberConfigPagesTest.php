<?php

namespace Tests\Feature\Member;

use App\Auth\Reauth\ReauthPurpose;
use App\Models\Member;
use App\Models\Profile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CapturesSecurityLog;
use Tests\TestCase;

class MemberConfigPagesTest extends TestCase
{
    use CapturesSecurityLog;
    use RefreshDatabase;

    /** Each category and the id of its form (a `name="locale"` would also be the side banner's). */
    private const SECTIONS = [
        'diary' => 'diaryForm',
        'publicFlag' => 'publicFlagForm',
        'language' => 'languageForm',
        'general' => 'generalForm',
        'password' => 'passwordForm',
        'email' => 'member_config_email',
        'withdrawal' => 'member_config_withdrawal',
    ];

    public function test_a_guest_is_redirected_to_login(): void
    {
        $this->get('/member/config')->assertRedirect('/login');
        $this->get('/member/config/password')->assertRedirect('/login');
    }

    public function test_the_classic_landing_shows_the_category_nav_and_no_form(): void
    {
        // OpenPNE 3 member/config with no ?category=: LayoutB, the category pageNav, and the
        // "select an item" box, no section form yet. An unknown category is the same, not a 404.
        $this->actingAs(Member::factory()->create());

        foreach (['', '?category=profile', '?category=zzz'] as $query) {
            $landing = $this->get('/member/config'.$query)
                ->assertOk()
                ->assertSee('id="page_member_config"', false)
                ->assertSee('id="LayoutB"', false)
                ->assertSee('id="Left"', false)
                ->assertSee('class="dparts pageNav"', false)
                ->assertSee('Please select the item');
            foreach (self::SECTIONS as $form) {
                $landing->assertDontSee('id="'.$form.'"', false);
            }
        }

        $this->get('/member/config?category=accessBlock')->assertRedirect(route('block.list'));
    }

    public function test_each_category_shows_only_its_section_and_links_to_the_others(): void
    {
        $this->actingAs(Member::factory()->create());
        Profile::factory()->preset('birthday')->create(['form_type' => 'date']); // offers the age category

        foreach (array_keys(self::SECTIONS) as $category) {
            $page = $this->get('/member/config?category='.$category)->assertOk()->assertSee('id="LayoutB"', false);
            foreach (self::SECTIONS as $other => $form) {
                $link = 'href="'.route('member.config', ['category' => $other]).'"';
                $other === $category
                    ? $page->assertSee('id="'.$form.'"', false)->assertDontSee($link, false)
                    : $page->assertDontSee('id="'.$form.'"', false)->assertSee($link, false);
            }
        }
    }

    public function test_the_modern_page_is_one_page_whatever_the_category(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $this->actingAs(Member::factory()->create());

        foreach (['', '?category=zzz'] as $query) {
            $this->get('/member/config'.$query)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('member/config')
                    ->where('form.surface.value', 'modern') // preselected to the current surface (mode default)
                    ->where('form.surface.options', fn ($options) => count($options) === 2) // binary: no "default" option
                    ->has('form.diary.options')
                    ->missing('form.age')
                );
        }
    }

    public function test_the_modern_account_detail_pages_render(): void
    {
        // The consequential account forms live one level under the settings hub (Modern only;
        // Classic keeps its ?category= pages).
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/member/config/email')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('member/config/email')->where('email', $member->email));

        $this->actingAs($member)->get('/member/config/password')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('member/config/password'));

        $this->actingAs($member)->get('/member/config/withdrawal')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('member/config/withdrawal'));
    }

    public function test_a_validation_failure_returns_to_the_detail_page(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $member = Member::factory()->create();

        $this->actingAs($member)
            ->from('/member/config/password')
            ->post('/member/config/password', [
                'reauth_grant' => $this->grantFor($member, ReauthPurpose::PasswordChange),
                'password' => 'new-secret-pass',
                'password_confirmation' => 'another-secret-pass',
            ])
            ->assertRedirect('/member/config/password')
            ->assertSessionHasErrors('password');
    }
}
