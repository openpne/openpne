<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Mail\Template\MailTemplate;
use App\Mail\Template\MailTemplateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MailTemplateServiceTest extends TestCase
{
    use RefreshDatabase;

    private function service(): MailTemplateService
    {
        return app(MailTemplateService::class);
    }

    private function setSnsName(string $name): void
    {
        DB::table('sns_settings')->insert([
            ['key' => 'sns_name', 'value' => $name],
            ['key' => 'admin_mail_address', 'value' => 'ops@example.test'],
        ]);
    }

    public function test_default_render_injects_sns_name_and_appends_signature(): void
    {
        $this->setSnsName('My Group');

        $rendered = $this->service()->render(MailTemplate::FriendAccepted, 'en', ['member' => ['name' => 'Bob']]);

        $this->assertSame('Bob accepted your friend link request', $rendered->subject);
        $this->assertStringContainsString('My Group', $rendered->body);
        $this->assertStringContainsString('Bob accepted your friend link request.', $rendered->body);
        $this->assertStringContainsString('ops@example.test', $rendered->body);
    }

    public function test_registration_link_default_preserves_op3_wording_and_conditionals(): void
    {
        $this->setSnsName('My Group');

        $invite = $this->service()->render(MailTemplate::RegistrationLink, 'ja', [
            'name' => 'アリス', 'message' => 'よろしく', 'token' => 'TOK',
        ]);
        // The OpenPNE 3 list marker survives byte-exact, and the optional inviter/message blocks render.
        $this->assertStringContainsString('■', $invite->body);
        $this->assertStringContainsString('アリス', $invite->body);
        $this->assertStringContainsString('よろしく', $invite->body);
        $this->assertStringContainsString(url('/register/TOK'), $invite->body);

        $self = $this->service()->render(MailTemplate::RegistrationLink, 'ja', ['token' => 'TOK']);
        $this->assertStringNotContainsString('があなたを', $self->body);
        $this->assertStringContainsString('■', $self->body);
    }

    public function test_timeline_posting_defaults_match_the_openpne3_sample(): void
    {
        // An OpenPNE 3-origin default is kept byte-exact with the extension's sample (subject
        // spacing, the author variable, the no-space ">>") so a fresh install mails what the
        // extension mailed and an imported customised body finds its variables.
        $this->setSnsName('My Group');

        $rendered = $this->service()->render(MailTemplate::TimelinePostingNotified, 'ja', [
            'member_name' => 'アリス', 'author' => 'アリス', 'body' => '本文', 'url' => 'https://sns.example/timeline/1',
        ]);
        $this->assertSame('【My Group】 アリスさんのタイムライン投稿', $rendered->subject);
        $this->assertStringStartsWith("アリス>>\n\n本文\n\nhttps://sns.example/timeline/1", $rendered->body);
    }

    public function test_db_override_replaces_the_default_body(): void
    {
        $this->setSnsName('My Group');
        $id = DB::table('mail_templates')->insertGetId([
            'key' => MailTemplate::FriendAccepted->value,
            'is_enabled' => true,
        ]);
        DB::table('mail_template_translations')->insert([
            'mail_template_id' => $id,
            'locale' => 'en',
            'subject' => 'Custom subject',
            'body' => 'Custom {{ member.name }}',
        ]);

        $rendered = $this->service()->render(MailTemplate::FriendAccepted, 'en', ['member' => ['name' => 'Bob']]);

        $this->assertSame('Custom subject', $rendered->subject);
        $this->assertStringContainsString('Custom Bob', $rendered->body);
    }

    /** Rows written before the NULL rule may hold ''; neither value may reach the Subject header. */
    public function test_a_null_or_empty_subject_override_sends_the_default_subject(): void
    {
        $this->setSnsName('My Group');
        $id = DB::table('mail_templates')->insertGetId([
            'key' => MailTemplate::FriendAccepted->value,
            'is_enabled' => true,
        ]);
        DB::table('mail_template_translations')->insert([
            ['mail_template_id' => $id, 'locale' => 'en', 'subject' => null, 'body' => 'Custom en'],
            ['mail_template_id' => $id, 'locale' => 'ja', 'subject' => '', 'body' => 'Custom ja'],
        ]);

        $en = $this->service()->render(MailTemplate::FriendAccepted, 'en', ['member' => ['name' => 'Bob']]);
        $ja = $this->service()->render(MailTemplate::FriendAccepted, 'ja', ['member' => ['name' => 'Bob']]);

        $this->assertSame('Bob accepted your friend link request', $en->subject);
        $this->assertStringContainsString('Custom en', $en->body);
        $this->assertStringStartsWith('Bobさんがあなたの', $ja->subject);
        $this->assertStringContainsString('Custom ja', $ja->body);
    }

    public function test_override_is_per_locale_with_no_cross_language_fallback(): void
    {
        $this->setSnsName('My Group');
        $id = DB::table('mail_templates')->insertGetId([
            'key' => MailTemplate::FriendAccepted->value,
            'is_enabled' => true,
        ]);
        DB::table('mail_template_translations')->insert([
            'mail_template_id' => $id, 'locale' => 'en', 'subject' => 'EN', 'body' => 'English only',
        ]);

        $ja = $this->service()->render(MailTemplate::FriendAccepted, 'ja', ['member' => ['name' => 'Bob']]);
        $this->assertStringNotContainsString('English only', $ja->body);
        $this->assertStringContainsString('承諾', $ja->body);

        $en = $this->service()->render(MailTemplate::FriendAccepted, 'en', ['member' => ['name' => 'Bob']]);
        $this->assertStringContainsString('English only', $en->body);
    }

    public function test_blank_signature_override_appends_no_signature(): void
    {
        $this->setSnsName('My Group');
        $id = DB::table('mail_templates')->insertGetId([
            'key' => MailTemplate::Signature->value,
            'is_enabled' => true,
        ]);
        DB::table('mail_template_translations')->insert([
            'mail_template_id' => $id, 'locale' => 'en', 'subject' => null, 'body' => '',
        ]);

        $rendered = $this->service()->render(MailTemplate::FriendAccepted, 'en', ['member' => ['name' => 'Bob']]);

        $this->assertStringEndsWith('Bob accepted your friend link request.', $rendered->body);
        $this->assertStringNotContainsString('ops@example.test', $rendered->body);
    }

    public function test_required_mail_is_always_enabled_even_if_row_disabled(): void
    {
        DB::table('mail_templates')->insert([
            'key' => MailTemplate::RegistrationLink->value,
            'is_enabled' => false,
        ]);

        $this->assertTrue($this->service()->isEnabled(MailTemplate::RegistrationLink));
    }

    public function test_configurable_mail_honors_stored_flag(): void
    {
        DB::table('mail_templates')->insert([
            'key' => MailTemplate::FriendRequested->value,
            'is_enabled' => false,
        ]);

        $this->assertFalse($this->service()->isEnabled(MailTemplate::FriendRequested));
        $this->assertTrue($this->service()->isEnabled(MailTemplate::DirectMessageReceived));
    }

    public function test_clear_cache_picks_up_a_new_override(): void
    {
        $this->setSnsName('My Group');
        $service = $this->service();
        $first = $service->render(MailTemplate::FriendAccepted, 'en', ['member' => ['name' => 'Bob']]);
        $this->assertStringContainsString('accepted your friend link request', $first->body);

        $id = DB::table('mail_templates')->insertGetId([
            'key' => MailTemplate::FriendAccepted->value,
            'is_enabled' => true,
        ]);
        DB::table('mail_template_translations')->insert([
            'mail_template_id' => $id, 'locale' => 'en', 'subject' => 'S', 'body' => 'After clear',
        ]);
        $service->clearCache();

        $second = $service->render(MailTemplate::FriendAccepted, 'en', ['member' => ['name' => 'Bob']]);
        $this->assertStringContainsString('After clear', $second->body);
    }

    public function test_an_answer_given_before_the_table_exists_is_not_kept(): void
    {
        Schema::rename('mail_templates', 'mail_templates_away');
        $this->assertTrue($this->service()->isEnabled(MailTemplate::FriendAccepted));

        Schema::rename('mail_templates_away', 'mail_templates');
        DB::table('mail_templates')->insert(['key' => MailTemplate::FriendAccepted->value, 'is_enabled' => false]);

        $this->assertFalse($this->service()->isEnabled(MailTemplate::FriendAccepted));
    }
}
