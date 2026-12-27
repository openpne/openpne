<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Mail\Template\MailTemplate;
use App\Mail\Template\MailTemplateService;
use App\Models\AdminOperation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MailTemplateSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/admin/mail-template-settings';

    private const ONE = self::URL.'/friend-accepted';

    private const BODY = "カスタム本文 {{ member.name }}\n";

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->actingAsAdmin();
    }

    public function test_the_list_shows_every_template_and_what_was_made_of_it(): void
    {
        $this->put(self::ONE, ['enabled' => false])->assertSessionHasNoErrors();
        $this->put(self::URL.'/signature', ['ja__body' => 'よろしく'])->assertSessionHasNoErrors();

        $templates = [];
        $this->get(self::URL)->assertOk()->assertInertia(function (AssertableInertia $page) use (&$templates): void {
            $templates = array_column($page->component('mail-templates', false)->toArray()['props']['templates'], null, 'key');
        });

        $this->assertSame(array_column(MailTemplate::cases(), 'value'), array_keys($templates));
        $this->assertSame([__('Can be turned off'), true, false], [$templates['friend-accepted']['kind'], $templates['friend-accepted']['stopped'], $templates['friend-accepted']['customized']]);
        $this->assertSame([__('Signature'), false, true], [$templates['signature']['kind'], $templates['signature']['stopped'], $templates['signature']['customized']]);
        $this->assertSame([__('Cannot be turned off'), false, false], [$templates['registration-link']['kind'], $templates['registration-link']['stopped'], $templates['registration-link']['customized']]);
    }

    public function test_each_form_holds_what_its_mail_has(): void
    {
        foreach (MailTemplate::cases() as $template) {
            $this->get(self::URL."/{$template->value}/edit")->assertOk();
        }
        $this->assertSame(['ja__body', 'en__body'], array_keys($this->values('signature')));
        $this->assertSame(['ja__subject', 'ja__body', 'en__subject', 'en__body'], array_keys($this->values('registration-link')));
        $this->assertSame(['enabled', 'ja__subject', 'ja__body', 'en__subject', 'en__body'], array_keys($this->values('friend-accepted')));
        $this->get(self::URL.'/no-such-mail/edit')->assertNotFound();
        $this->put(self::URL.'/no-such-mail', [])->assertNotFound();
    }

    public function test_the_standard_texts_come_with_the_form_whatever_is_stored(): void
    {
        $this->put(self::ONE, ['ja__subject' => '件名', 'ja__body' => self::BODY])->assertSessionHasNoErrors();

        $this->get(self::ONE.'/edit')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('defaults.ja__subject', MailTemplate::FriendAccepted->defaultSubject('ja'))
            ->where('defaults.ja__body', MailTemplate::FriendAccepted->defaultBody('ja'))
            ->where('defaults.en__body', MailTemplate::FriendAccepted->defaultBody('en')));
    }

    public function test_a_body_is_stored_as_written_and_the_mail_is_made_of_it(): void
    {
        $this->put(self::ONE, ['ja__body' => self::BODY])->assertSessionHasNoErrors()->assertRedirect(self::ONE.'/edit');

        $row = DB::table('mail_template_translations')->sole();
        $this->assertSame(['ja', null, self::BODY], [$row->locale, $row->subject, $row->body]);
        $mail = $this->mail();
        $this->assertStringStartsWith('Bobさんがあなたの', $mail->subject);
        $this->assertStringContainsString('カスタム本文 Bob', $mail->body);
        $this->assertEquals(['screen' => 'MailTemplateSettings', 'items' => ['friend-accepted']], AdminOperation::query()->sole()->details);
    }

    public function test_a_subject_alone_leaves_the_body_tracking_the_default(): void
    {
        $this->put(self::ONE, ['ja__subject' => ' 件名だけ '])->assertSessionHasNoErrors();

        $this->assertSame(1, DB::table('mail_template_translations')->count());
        $this->assertDatabaseHas('mail_template_translations', ['locale' => 'ja', 'subject' => '件名だけ', 'body' => null]);
        $this->assertSame('件名だけ', $this->mail()->subject);
        $this->assertStringContainsString('承諾', $this->mail()->body);
        $values = $this->values('friend-accepted');
        $this->assertSame(['件名だけ', MailTemplate::FriendAccepted->defaultBody('ja')], [$values['ja__subject'], $values['ja__body']]);
    }

    /** By another tab or administrator, the switch and the other language included. */
    public function test_what_was_not_sent_stays(): void
    {
        $this->put(self::ONE, ['enabled' => false, 'en__body' => 'English'])->assertSessionHasNoErrors();
        $this->put(self::ONE, ['ja__body' => self::BODY])->assertSessionHasNoErrors();
        $this->put(self::ONE, ['ja__subject' => '件名'])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('mail_templates', ['key' => 'friend-accepted', 'is_enabled' => false]);
        $this->assertDatabaseHas('mail_template_translations', ['locale' => 'en', 'body' => 'English']);
        $this->assertDatabaseHas('mail_template_translations', ['locale' => 'ja', 'subject' => '件名', 'body' => self::BODY]);
        $this->assertFalse(app(MailTemplateService::class)->isEnabled(MailTemplate::FriendAccepted));
    }

    #[TestWith([''])]
    #[TestWith(['  '])]
    #[TestWith(['　'])]
    public function test_going_back_to_the_defaults_removes_the_row(string $blank): void
    {
        $this->put(self::ONE, ['ja__subject' => '件名', 'ja__body' => self::BODY])->assertSessionHasNoErrors();

        $this->put(self::ONE, ['ja__subject' => $blank, 'ja__body' => str_replace("\n", "\r\n", MailTemplate::FriendAccepted->defaultBody('ja'))])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('mail_templates', 0);
        $this->assertDatabaseCount('mail_template_translations', 0);
    }

    public function test_a_save_of_nothing_stores_and_records_nothing(): void
    {
        $this->put(self::ONE, [])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('mail_templates', 0);
        $this->assertDatabaseCount('admin_operations', 0);
    }

    public function test_an_emptied_body_is_a_mail_of_the_signature_alone(): void
    {
        $this->put(self::ONE, ['ja__body' => ''])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('mail_template_translations', ['locale' => 'ja', 'body' => '']);
        $this->assertSame('', $this->values('friend-accepted')['ja__body']);
    }

    public function test_what_cannot_be_sent_or_stored_is_refused(): void
    {
        foreach ([
            ['ja__body' => str_repeat('x', 65536)],
            ['ja__body' => '{% set x = 1 %}{{ x }}'],
            ['ja__body' => null],
            ['ja__body' => ['a']],
            ['en__subject' => '{{ member.name'],
            ['en__subject' => str_repeat('あ', 256)],
            ['enabled' => 'x'],
        ] as $values) {
            $this->put(self::ONE, $values)->assertSessionHasErrors(array_key_first($values));
        }
        $this->assertDatabaseCount('mail_templates', 0);
    }

    /** One brought from OpenPNE 3 may hold a tag this site does not know. */
    public function test_a_mail_that_cannot_be_sent_can_be_stopped_but_not_started(): void
    {
        $id = DB::table('mail_templates')->insertGetId(['key' => 'friend-accepted', 'is_enabled' => true]);
        DB::table('mail_template_translations')->insert(['mail_template_id' => $id, 'locale' => 'ja', 'subject' => null, 'body' => '{% set x = 1 %}']);

        $this->put(self::ONE, ['enabled' => false])->assertSessionHasNoErrors();
        $this->put(self::ONE, ['enabled' => true])->assertSessionHasErrors('ja__body');

        $this->assertDatabaseHas('mail_templates', ['key' => 'friend-accepted', 'is_enabled' => false]);
    }

    private function mail(): object
    {
        return app(MailTemplateService::class)->render(MailTemplate::FriendAccepted, 'ja', ['member' => ['name' => 'Bob']]);
    }

    /** @return array<string, bool|string> */
    private function values(string $template): array
    {
        $values = [];
        $this->get(self::URL."/{$template}/edit")->assertInertia(function (AssertableInertia $page) use (&$values): void {
            $values = $page->component('mail-template-form', false)->toArray()['props']['values'];
        });

        return $values;
    }
}
