<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Listeners\Auth\MarkSignOut;
use App\Models\Member;
use Illuminate\Auth\Events\Logout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BrowserHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('openpne.surface_mode', 'modern_default');
    }

    public function test_pages_are_encrypted_in_the_history_where_the_browser_can(): void
    {
        $this->logInMember(Member::factory()->create());

        $this->assertTrue($this->get('https://localhost/member/config')->assertOk()->inertiaPage()['encryptHistory'] ?? false);
        $this->assertFalse($this->get('http://localhost/member/config')->assertOk()->inertiaPage()['encryptHistory'] ?? false);
    }

    public function test_a_logout_clears_the_cache_and_the_login_screen_the_history(): void
    {
        $this->logInMember(Member::factory()->create());

        $this->post('/logout')->assertRedirect()->assertHeader('Clear-Site-Data', '"cache"');

        $this->assertTrue($this->get('/login')->assertOk()->assertHeaderMissing('Clear-Site-Data')->inertiaPage()['clearHistory'] ?? false);
    }

    public function test_only_the_members_own_sign_out_is_marked(): void
    {
        event(new Logout('api', null));
        $this->assertFalse(request()->attributes->has(MarkSignOut::ATTRIBUTE));

        event(new Logout('member', null));
        $this->assertTrue(request()->attributes->has(MarkSignOut::ATTRIBUTE));
    }

    public function test_the_logout_of_the_admin_screens_clears_the_cache_too(): void
    {
        $this->logInMember(Member::factory()->administrator()->create());

        $this->post('/admin/logout')->assertRedirect('/login')->assertHeader('Clear-Site-Data', '"cache"');
    }

    public function test_so_does_the_answer_to_a_device_signed_out_from_another(): void
    {
        $member = Member::factory()->create();
        $this->logInMember($member);
        $this->get('/member/config')->assertOk()->assertHeaderMissing('Clear-Site-Data');

        $member->increment('session_generation');
        // A new request; the array driver keeps the session only as long as its store.
        $this->app['auth']->forgetGuards();

        $this->get('/member/config')->assertRedirect('/login')->assertHeader('Clear-Site-Data', '"cache"');
    }

    public function test_a_browser_that_can_encrypt_tells_so_behind_a_proxy_the_site_does_not_name(): void
    {
        $this->logInMember(Member::factory()->create());

        $page = $this->get('http://localhost/member/config', ['Sec-Fetch-Site' => 'none', 'Sec-Fetch-Dest' => 'document'])->assertOk()->inertiaPage();

        $this->assertTrue($page['encryptHistory'] ?? false);
    }

    public function test_the_classic_login_screen_drops_the_key_of_the_history_too(): void
    {
        config()->set('openpne.surface_mode', 'classic_default');

        $this->get('/login')->assertOk()->assertSee("sessionStorage.removeItem('historyKey')", false)->assertSee("sessionStorage.removeItem('historyIv')", false);
    }
}
