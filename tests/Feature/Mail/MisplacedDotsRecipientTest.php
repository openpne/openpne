<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Auth\Reauth\ReauthPurpose;
use App\Mail\MailManager;
use App\Models\Member;
use App\Notifications\Auth\RegistrationLinkNotification;
use App\Notifications\Member\PasswordChangedNotification;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\MailManager as FrameworkMailManager;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Tests\TestCase;

class MisplacedDotsRecipientTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<array{string, string}> */
    public static function addresses(): array
    {
        return [
            ['a..b@example.test', '"a..b"@example.test'],
            ['a.@example.test', '"a."@example.test'],
            ['.a@example.test', '".a"@example.test'],
            ['a.b@example.test', 'a.b@example.test'],
        ];
    }

    #[DataProvider('addresses')]
    public function test_a_notification_to_a_member_is_sent_with_the_local_part_quoted(string $address, string $sentTo): void
    {
        $member = $this->memberAt($address);

        $member->notifyNow(new PasswordChangedNotification('en'));

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame([$sentTo], $this->envelopeRecipients($sent[0]));
        $this->assertStringContainsString("To: {$sentTo}\r\n", $sent[0]->toString());
        $this->assertSame($address, $member->fresh()->email);
    }

    #[DataProvider('addresses')]
    public function test_a_notification_to_a_bare_address_is_sent_with_the_local_part_quoted(string $address, string $sentTo): void
    {
        Notification::route('mail', $address)->notifyNow(new RegistrationLinkNotification('raw-token', 'en'));
        Notification::route('mail', [$address => 'Taro'])->notifyNow(new RegistrationLinkNotification('raw-token', 'en'));

        $this->assertSame([[$sentTo], [$sentTo]], array_map($this->envelopeRecipients(...), $this->sent()));
    }

    public function test_every_way_of_naming_a_recipient_is_covered(): void
    {
        Mail::raw('body', fn ($message) => $message
            ->to(['a..b@example.test', 'c..d@example.test' => 'Name'])
            ->to('e..f@example.test')
            ->cc('g..h@example.test')
            ->bcc([['email' => 'i..j@example.test', 'name' => 'Name']])
            ->subject('raw'));
        Mail::raw('body', fn ($message) => $message->to(['a..b@example.test'], override: true)->subject('raw'));

        $this->assertSame([
            ['"a..b"@example.test', '"c..d"@example.test', '"e..f"@example.test', '"g..h"@example.test', '"i..j"@example.test'],
            ['"a..b"@example.test'],
        ], array_map($this->envelopeRecipients(...), $this->sent()));
    }

    public function test_the_notice_of_an_email_change_reaches_the_current_address(): void
    {
        $member = $this->memberAt('a..b@example.test');

        $this->actingAs($member)
            ->post('/member/config/email', ['reauth_grant' => $this->grantFor($member, ReauthPurpose::EmailChange), 'new_email' => 'new@example.test'])
            ->assertSessionHasNoErrors();

        $this->assertSame([['new@example.test'], ['"a..b"@example.test']], array_map($this->envelopeRecipients(...), $this->sent()));
    }

    public function test_an_administrator_address_in_this_form_does_not_stop_mail(): void
    {
        config(['mail.from.address' => 'noreply@example.test']);
        Mail::forgetMailers();
        $this->setSnsSetting(SnsSettingKey::AdminMailAddress, 'ops.@example.test');

        Mail::raw('body', fn ($message) => $message->to('member@example.test')->subject('raw'));

        $this->assertSame('"ops."@example.test', $this->sent()[0]->getOriginalMessage()->getReplyTo()[0]->getAddress());
    }

    public function test_a_driver_a_package_registered_before_is_kept(): void
    {
        $before = new FrameworkMailManager($this->app);
        $before->extend('package', fn (): ArrayTransport => new ArrayTransport);
        config(['mail.mailers.package' => ['transport' => 'package']]);

        $mailer = MailManager::replacing($before)->mailer('package');
        $mailer->raw('body', fn ($message) => $message->from('noreply@example.test')->to('a..b@example.test')->subject('raw'));

        $this->assertSame(['"a..b"@example.test'], $this->envelopeRecipients($mailer->getSymfonyTransport()->messages()[0]));
    }

    public function test_an_address_invalid_otherwise_is_still_refused(): void
    {
        $refused = [
            'a..b' => RfcComplianceException::class,
            'a..b,c@example.test' => RfcComplianceException::class,
            "a..b@example.test\r\nBcc: x@example.test" => InvalidArgumentException::class,
        ];
        foreach ($refused as $address => $exception) {
            foreach ([$address, [$address]] as $to) {
                try {
                    Mail::raw('body', fn ($message) => $message->to($to)->subject('raw'));
                    $this->fail('Sent to '.json_encode($to));
                } catch (InvalidArgumentException $e) {
                    $this->assertInstanceOf($exception, $e);
                }
            }
        }
        $this->assertSame([], $this->sent());
    }

    /** Stored the way an upgrade carries it, past the checks a new address goes through. */
    private function memberAt(string $email): Member
    {
        $member = Member::factory()->create();
        DB::table('members')->where('id', $member->getKey())->update(['email' => $email]);

        return $member->refresh();
    }

    /** @return list<SentMessage> */
    private function sent(): array
    {
        return Mail::mailer()->getSymfonyTransport()->messages()->values()->all();
    }

    /** @return list<string> */
    private function envelopeRecipients(SentMessage $sent): array
    {
        return array_map(fn ($address): string => $address->getEncodedAddress(), $sent->getEnvelope()->getRecipients());
    }
}
