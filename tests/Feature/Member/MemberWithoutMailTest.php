<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Models\Member;
use App\Notifications\Member\MfaDisabledNotification;
use App\Notifications\Member\MfaEnabledNotification;
use App\Notifications\Member\NewBrowserLoginNotification;
use App\Notifications\Member\PasskeyRegisteredNotification;
use App\Notifications\Member\PasskeyRemovedNotification;
use App\Notifications\Member\PasswordChangedNotification;
use App\Notifications\Member\SecondStepFailedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** What the site does in place of a mail for a member who has no address. */
class MemberWithoutMailTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'sufficiently-long-pw';

    private function member(?string $email = null): Member
    {
        return Member::factory()->create(['email' => $email, 'login_id' => 'taro', 'password' => Hash::make(self::PASSWORD), 'locale' => 'ja']);
    }

    /** @return array<string, array{callable(): object, string}> */
    public static function notices(): array
    {
        return [
            'login' => [fn () => new NewBrowserLoginNotification(now()->getTimestamp(), 'Chrome (Windows)', 'ja'), '新しい端末（Chrome (Windows)）でログインがありました。'],
            'password' => [fn () => new PasswordChangedNotification('ja', now()->getTimestamp(), 'Chrome (Windows)'), 'パスワードが変更されました（Chrome (Windows)）。'],
            'second step' => [fn () => new SecondStepFailedNotification(now()->getTimestamp(), null, 'ja'), '2段階認証を通りませんでした（不明な端末）'],
            'app added' => [fn () => new MfaEnabledNotification('token', 'ja'), '認証アプリが登録されました。'],
            'app removed' => [fn () => new MfaDisabledNotification('ja'), '2段階認証の設定が削除されました。'],
            'passkey added' => [fn () => new PasskeyRegisteredNotification('token', 'ja'), 'パスキーが登録されました。'],
            'passkey removed' => [fn () => new PasskeyRemovedNotification('ja'), 'パスキーが削除されました。'],
        ];
    }

    #[DataProvider('notices')]
    public function test_a_security_mail_becomes_a_notification_on_the_site(callable $notice, string $told): void
    {
        $member = $this->member();
        $member->notify($notice());

        $row = $member->notifications()->sole();
        $this->assertArrayNotHasKey('undo', $row->data);
        $this->assertStringNotContainsString('token', (string) json_encode($row->data));
        $this->actingAs($member, 'member')->withHeader('Accept-Language', 'ja')->get('/notifications')->assertOk()->assertSee($told);
        $this->post('/notifications/'.$row->id.'/open')->assertRedirect('/member/config');
    }

    public function test_a_member_with_an_address_is_mailed_and_told_on_the_site_only_with_a_login_id(): void
    {
        $changed = new PasswordChangedNotification('ja', now()->getTimestamp(), null);

        $this->assertSame(['mail', 'database'], $changed->via($this->member('taro@example.com')));
        $this->assertSame(['mail'], $changed->via(Member::factory()->create()));
    }

    public function test_signing_in_from_a_second_browser_is_told_on_the_site(): void
    {
        $member = $this->member();
        $this->post('/login', ['email' => 'taro', 'password' => self::PASSWORD]);

        $this->assertSame('new_login', $member->notifications()->sole()->data['reason']);
    }

    public function test_the_classic_look_takes_a_login_id(): void
    {
        $this->member();
        $this->get('/login')->assertOk()->assertSee('type="text" id="authMailAddress_mail_address"', false);
        $this->get('/forgot-password')->assertOk()->assertSee(route('password_help'), false);
    }

    public function test_the_settings_offer_no_mail(): void
    {
        $this->assertSame(['web'], $this->channelsOffered($this->member()));
    }

    public function test_the_settings_offer_mail_to_a_member_with_an_address(): void
    {
        $this->assertSame(['mail', 'web'], $this->channelsOffered(Member::factory()->create()));
    }

    /** @return list<string> */
    private function channelsOffered(Member $member): array
    {
        return collect($this->actingAs($member)->get('/member/config/notifications')->assertOk()->inertiaProps('form.groups'))
            ->flatMap(fn (array $group): array => $group['kinds'])->flatMap(fn (array $kind): array => $kind['channels'])->unique()->sort()->values()->all();
    }
}
