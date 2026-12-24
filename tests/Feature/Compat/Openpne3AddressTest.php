<?php

declare(strict_types=1);

namespace Tests\Feature\Compat;

use App\Compat\Openpne3Address;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class Openpne3AddressTest extends TestCase
{
    use RefreshDatabase;

    /** @return iterable<string, array{string, string}> */
    public static function addresses(): iterable
    {
        yield from collect([
            // The front controller in the address, as a site without rewriting and every phone had it.
            '/mobile_frontend.php' => '/',
            '/mobile_frontend.php/diary/5' => '/diary/5',
            '/mobile_frontend.php/friend/list?id=3' => '/friend/list?id=3',
            '/mobile_frontend.php/member/home' => '/member/home',
            '/pc_frontend_dev.php/community/3' => '/community/3',
            '/pc_frontend.php//example.com' => '/example.com',
            '/pc_frontend.php/%5Cexample.com' => '/%5Cexample.com',
            '/pc_frontend.php/timeline/tag/%E5%A4%A9%E6%B0%97' => '/timeline/tag/%E5%A4%A9%E6%B0%97',
            // symfony 1's default route.
            '/community/home/id/3' => '/community/3',
            '/community/home?id=3' => '/community/3',
            '/community/home/id/3?page=2' => '/community/3?page=2',
            '/community/memberList/id/3/page/2' => '/community/member/list?id=3&page=2',
            '/community/memberManage/id/3' => '/community/member/manage/3',
            '/community/dropMember/id/3/member_id/4' => '/community/member/drop?id=3&member_id=4',
            '/friend/list/id/3?id=9' => '/friend/list?id=3',
            '/friend/unlink/id/3' => '/friend/unlink/3',
            '/member/config/category/password' => '/member/config?category=password',
            '/member/editProfile' => '/member/edit/profile',
            '/member/home' => '/',
            '/message/reply/id/4' => '/message/reply/4',
            '/timeline/member/id/3' => '/member/3/timeline',
            '/timeline/member' => '/member/showActivity',
            '/confirmation/list/category/friend_confirm' => '/confirmation?category=friend_confirm',
            // Mailed links: their tokens are not carried on.
            '/opAuthMailAddress/requestRegisterURL' => '/register',
            '/opAuthMailAddress/register/token/abc/authMode/MailAddress' => '/member/register',
            '/member/registerInput/token/abc' => '/member/register',
            '/member/configComplete/token/abc/id/2/type/pc_address' => '/member/config/email',
            '/opAuthMailAddress/passwordRecoveryComplete/token/abc/id/2' => '/forgot-password',
            '/opAuthMailAddress/helpLoginError' => '/forgot-password',
        ])->map(fn (string $target, string $address): array => [$address, $target]);
    }

    #[DataProvider('addresses')]
    public function test_an_address_openpne3_took_is_sent_on(string $address, string $target): void
    {
        $response = $this->get($address)->assertRedirect()->assertHeader('Referrer-Policy', 'no-referrer');

        $this->assertSame(url($target), url((string) $response->headers->get('Location')));
    }

    public function test_every_target_is_a_page(): void
    {
        foreach (Openpne3Address::PAGES as $action => $pages) {
            foreach ($pages as $page) {
                $route = Route::getRoutes()->match(Request::create(str_replace('{id}', '1', ltrim($page, '='))));
                $this->assertFalse($route->isFallback, $action);
            }
        }
    }

    public function test_an_address_openpne3_did_not_take_stays_not_found(): void
    {
        foreach (['/community/home', '/community/home/id/x', '/community/home/id', '/community/home?id[]=3', '/diary/show/id/3', '/default/search', '/member/profile/x/y', '/nothing/here', '/member/config/look', '/pc_backend.php/member', '/x/mobile_frontend.php'] as $address) {
            $this->get($address)->assertNotFound();
        }

        $this->assertNull(Openpne3Address::target(Request::create('/pc_frontend.php/%2e%2e/other/login')));

        $this->post('/friend/unlink/id/3')->assertMethodNotAllowed();
    }

    public function test_the_own_profile_address_with_an_id_shows_that_member(): void
    {
        $this->actingAs($viewer = Member::factory()->create());

        $this->get('/member/profile?id=987')->assertRedirect(route('member.profile.show', ['member' => 987]));
        $this->get('/member/profile?id=x')->assertRedirect(route('member.profile.show', ['member' => $viewer->getKey()]));
        $this->get('/member/profile')->assertRedirect(route('member.profile.show', ['member' => $viewer->getKey()]));
    }
}
