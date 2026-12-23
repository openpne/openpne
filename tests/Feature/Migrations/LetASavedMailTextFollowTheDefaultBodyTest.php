<?php

declare(strict_types=1);

namespace Tests\Feature\Migrations;

use App\Mail\Template\MailTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LetASavedMailTextFollowTheDefaultBodyTest extends TestCase
{
    use RefreshDatabase;

    /** What 4.0.0-alpha.1 and alpha.2 shipped, before the space beside a variable was dropped. */
    private const OLDER_DEFAULT = "こんにちは！{{ op_config.sns_name }} からのお知らせです。\n\n{{ member.name }} さんがあなたの{{ op_term.friend }}リンクリクエストを承諾しました。";

    /** What every release up to 4.0.0-alpha.4 shipped. */
    private const SHIPPED = "Hello! This is information from {{ op_config.sns_name }}.\n\n{{ member.name }} accepted your {{ op_term.friend }} link request.";

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_24_000002_let_a_saved_mail_text_follow_the_default_body.php');
    }

    public function test_only_a_body_a_release_shipped_for_that_mail_becomes_null(): void
    {
        $this->migration()->down();
        $this->assertFalse($this->bodyIsNullable());

        $accepted = $this->template('friend-accepted');
        $reset = $this->template('password-reset');
        $copy = $this->translation($accepted, 'en', self::SHIPPED);
        $older = $this->translation($accepted, 'ja', self::OLDER_DEFAULT);
        $edited = $this->translation($reset, 'en', MailTemplate::PasswordReset->defaultBody('en').' ');
        $another = $this->translation($reset, 'ja', self::SHIPPED);

        $this->migration()->up();

        $this->assertTrue($this->bodyIsNullable());
        $this->assertNull($this->body($copy));
        $this->assertNull($this->body($older));
        $this->assertSame(MailTemplate::PasswordReset->defaultBody('en').' ', $this->body($edited));
        $this->assertSame(self::SHIPPED, $this->body($another));
        $this->assertSame(4, DB::table('mail_template_translations')->where('subject', 'Mine')->count());

        $this->migration()->down();

        $this->assertSame(MailTemplate::FriendAccepted->defaultBody('en'), $this->body($copy));
    }

    public function test_a_row_with_no_subject_of_its_own_goes_when_its_body_is_a_shipped_one(): void
    {
        $this->migration()->down();

        $accepted = $this->template('friend-accepted');
        $shipped = str_replace("\n", "\r\n", self::SHIPPED);
        $this->translation($accepted, 'en', $shipped, null);
        $this->translation($accepted, 'ja', self::OLDER_DEFAULT, '');
        $off = $this->translation($this->template('signature'), 'ja', '', null);

        $this->migration()->up();

        $this->assertSame([$off], DB::table('mail_template_translations')->pluck('id')->all());
        $this->assertSame('', $this->body($off));
    }

    private function template(string $key): int
    {
        return DB::table('mail_templates')->insertGetId(['key' => $key, 'is_enabled' => true]);
    }

    private function translation(int $template, string $locale, string $body, ?string $subject = 'Mine'): int
    {
        return DB::table('mail_template_translations')->insertGetId(
            ['mail_template_id' => $template, 'locale' => $locale, 'subject' => $subject, 'body' => $body],
        );
    }

    private function body(int $id): ?string
    {
        return DB::table('mail_template_translations')->where('id', $id)->value('body');
    }

    private function bodyIsNullable(): bool
    {
        return collect(Schema::getColumns('mail_template_translations'))->firstWhere('name', 'body')['nullable'];
    }
}
