<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Middleware\SetLocale;
use App\Models\Member;
use App\SiteCheck\MailTest;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class TestMailTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/admin/mail-template-settings';

    /** @var list<Email> */
    private array $sent = [];

    private Member $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->setLocale('en');
        $this->withoutVite()->withSession([SetLocale::ADMIN_SESSION_KEY => 'en']);
        $this->admin = Member::factory()->administrator()->create(['email' => 'admin@site.test']);
        $this->actingAsAdmin($this->admin);
        config([
            'mail.from.address' => 'sns@site.test',
            'mail.default' => 'good',
            'mail.mailers.good' => ['transport' => 'good'],
            'mail.mailers.closed' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'username' => null, 'password' => null],
        ]);
        DB::table('sns_settings')->insert(['key' => 'admin_mail_address', 'value' => 'ops@site.test']);
        $this->mailer('good', function (Email $mail): void {
            $this->sent[] = $mail;
        });
    }

    public function test_it_goes_at_once_and_only_to_the_administrator_who_pressed_it(): void
    {
        Queue::fake();
        Member::factory()->administrator()->create();

        $this->get(self::URL)->assertInertia(fn (AssertableInertia $page) => $page->where('testAddress', 'admin@site.test'));
        $this->press('The test mail was sent');

        Queue::assertNothingPushed();
        $this->assertCount(1, $this->sent);
        $this->assertSame(['admin@site.test'], array_map(fn ($to) => $to->getAddress(), $this->sent[0]->getTo()));
        $this->assertSame('sns@site.test', $this->sent[0]->getFrom()[0]->getAddress());
        $this->assertSame([], [...$this->sent[0]->getCc(), ...$this->sent[0]->getBcc()]);
    }

    public function test_a_queue_that_has_stopped_is_told_beside_a_test_that_went_through(): void
    {
        config(['queue.default' => 'database']);
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->getTimestamp() - 3600, 'created_at' => now()->getTimestamp() - 3600]);

        $body = $this->press('The test mail was sent');

        $this->assertStringContainsString('work off the waiting jobs', $body);
    }

    public function test_a_mailer_that_sends_nothing_is_not_called_a_success(): void
    {
        config(['mail.default' => 'log']);

        $this->assertStringContainsString('Mail is not set up', $this->press('The test mail could not be sent'));
    }

    public function test_a_failover_is_judged_by_what_is_behind_it_and_not_by_its_log(): void
    {
        config(['mail.default' => 'failover', 'mail.mailers.failover.mailers' => ['closed', 'log']]);
        $this->assertStringContainsString('Check MAIL_HOST, MAIL_PORT, MAIL_SCHEME', $this->press('The test mail could not be sent'));

        config(['mail.mailers.failover.mailers' => ['closed', 'good', 'log']]);
        $body = $this->press('Part of the test mails could not be sent');
        $this->assertStringStartsWith('closed: ', $body);
        $this->assertStringNotContainsString('good', $body);
        $this->assertCount(1, $this->sent);
    }

    public function test_mail_that_only_a_log_takes_is_found_behind_a_url_and_a_nested_failover(): void
    {
        config([
            'mail.default' => 'failover',
            'mail.mailers.failover.mailers' => ['inner', 'failover', 'by_url'],
            'mail.mailers.inner' => ['transport' => 'failover', 'mailers' => ['closed', 'log']],
            'mail.mailers.by_url' => ['transport' => 'smtp', 'url' => 'log://localhost'],
        ]);

        $this->assertSame(['closed'], MailTest::mailers());
    }

    /** @param array<string, mixed> $settings */
    #[TestWith([['port' => ''], '($port) must be of type'])]
    #[TestWith([['port' => 25, 'scheme' => 'tls'], '"tls" scheme is not supported'])]
    #[TestWith([['url' => 'smtp://mailbox:pa/ss@smtp.site.test:587'], 'malformed'])]
    public function test_a_setting_that_cannot_be_read_is_called_one(array $settings, string $detail): void
    {
        config(['mail.mailers.smtp' => ['transport' => 'smtp', 'host' => '127.0.0.1', ...$settings]]);

        $reason = (string) app(MailTest::class)->send('smtp', 'admin@site.test');

        $this->assertStringStartsWith('A mail setting in .env is missing or wrong.', $reason);
        $this->assertStringContainsString($detail, $reason);
        $this->assertStringNotContainsString(base_path(), $reason);
    }

    public function test_a_login_of_digits_or_cut_short_is_kept_out_too(): void
    {
        config(['mail.mailers.smtp' => ['transport' => 'smtp', 'url' => 'smtp://91827364:55667788@smtp.site.test:587']]);
        $cut = substr(base64_encode("91827364\0".'91827364'."\0".'55667788'), 0, 30);
        Mail::extend('smtp', fn () => $this->transport(fn () => throw new TransportException('Failed to authenticate on SMTP server with username "91827364": "535 no '.base64_encode('55667788')." {$cut}\"", 535)));

        $reason = (string) app(MailTest::class)->send('smtp', 'admin@site.test');

        $this->assertStringContainsString('Check MAIL_URL in .env.', $reason);
        $this->assertStringContainsString('"[username]": "535 no [password] […]"', $reason);
    }

    /** One of broken bytes would fail as JSON. */
    public function test_the_reply_is_shown_as_it_came(): void
    {
        $this->mailer('good', fn () => throw new RuntimeException("550 <b>\r\n\xff bad"));

        $this->assertStringContainsString('550 <b> ? bad', $this->press('The test mail could not be sent'));
    }

    public function test_the_presses_are_limited_and_the_result_is_told_once(): void
    {
        foreach (range(1, 5) as $press) {
            $this->press('The test mail was sent');
        }
        $this->post(self::URL.'/test')->assertRedirect(self::URL)->assertSessionHas('error');
        $this->assertCount(5, $this->sent);

        $this->get(self::URL);
        $this->get(self::URL)->assertInertia(fn (AssertableInertia $page) => $page->where('flash.error', null)->where('flash.status', null));
    }

    /** @param Closure(): \Throwable $failure */
    #[DataProvider('failures')]
    public function test_a_failure_names_what_to_check_and_no_setting(Closure $failure, string $advice): void
    {
        $url = 'smtp://mailbox%40site.test:s3cret%2Fword@smtp.site.test:587';
        config(['mail.mailers.smtp' => ['transport' => 'smtp', 'url' => $url]]);
        Mail::extend('smtp', fn () => $this->transport(fn () => throw $failure()));

        $reason = (string) app(MailTest::class)->send('smtp', 'admin@site.test');

        $this->assertStringContainsString($advice, $reason);
        foreach (['s3cret', 'mailbox', 'smtp.site.test', base64_encode('s3cret/word'), base64_encode("mailbox@site.test\0mailbox@site.test\0s3cret/word")] as $setting) {
            $this->assertStringNotContainsString($setting, $reason);
        }
    }

    /** @return array<string, array{Closure(): \Throwable, string}> */
    public static function failures(): array
    {
        return [
            'login' => [fn () => new TransportException('Failed to authenticate on SMTP server with username "mailbox@site.test" using the following authenticators: "PLAIN". Authenticator "PLAIN" returned "501 bad: AUTH PLAIN '.base64_encode("mailbox@site.test\0mailbox@site.test\0s3cret/word").' '.base64_encode('s3cret/word').'".', 535), 'Could not log in to the mail server. Check MAIL_URL'],
            'no login' => [fn () => new UnexpectedResponseException('Expected response code "250" but got code "530", with message "530 login first".', 530), 'Often it is the login or the sender’s address: MAIL_URL, MAIL_FROM_ADDRESS in .env.'],
            'sender' => [fn () => new UnexpectedResponseException('Expected response code "250" but got code "553", with message "553 not owned by mailbox@site.test".', 553), 'MAIL_FROM_ADDRESS'],
            'host' => [fn () => new TransportException('Connection could not be established with host "smtp.site.test:587": getaddrinfo for smtp.site.test failed'), 'Could not connect to the mail server. Check MAIL_URL'],
            'slow' => [fn () => new TransportException('Connection to "smtp.site.test:587" timed out.'), 'too slow'],
        ];
    }

    private function press(string $title): string
    {
        $this->post(self::URL.'/test')->assertRedirect(self::URL);
        $flash = [];
        $this->get(self::URL)->assertInertia(function (AssertableInertia $page) use (&$flash): void {
            $flash = $page->toArray()['props']['flash'];
        });
        $shown = $flash[$title === 'The test mail was sent' ? 'status' : 'error'];
        $this->assertStringStartsWith("{$title}\n", $shown);

        return substr($shown, strlen($title) + 1);
    }

    /** @param Closure(Email): void $send */
    private function mailer(string $name, Closure $send): void
    {
        Mail::extend($name, fn () => $this->transport($send));
        Mail::purge($name);
    }

    private function transport(Closure $send): AbstractTransport
    {
        return new class($send) extends AbstractTransport
        {
            public function __construct(private readonly Closure $send)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                ($this->send)($message->getOriginalMessage());
            }

            public function __toString(): string
            {
                return 'fake';
            }
        };
    }
}
