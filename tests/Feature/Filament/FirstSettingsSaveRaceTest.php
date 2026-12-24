<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Pages\MailTemplateSettings;
use App\Mail\Template\MailTemplate;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MigratesUpgradeTargetsOnce;
use Tests\Concerns\OpensSecondConnection;
use Tests\TestCase;

/** Another admin's save commits the first row of a key between this save's first read and its write. */
class FirstSettingsSaveRaceTest extends TestCase
{
    use MigratesUpgradeTargetsOnce, OpensSecondConnection;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Two connections need a server; sqlite :memory: has one.');
        }

        $this->openSecondConnection();
        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();
    }

    protected function tearDown(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->closeSecondConnection();
        }

        parent::tearDown();
    }

    public function test_a_setting(): void
    {
        $keys = SnsSettingKey::inGroup(SettingGroup::Diary);
        $last = $keys[array_key_last($keys)];
        $ran = $this->duringSave('sns_settings', fn () => DB::table('sns_settings')->insert(['key' => $last->value, 'value' => 'other']));

        $this->put('/admin/diary-settings', array_map(static fn (SnsSettingKey $key): mixed => $key->default(), array_column($keys, null, 'value')))->assertSessionHasNoErrors();

        $this->assertTrue($ran());
        $this->assertSame($last->encode($last->default()), DB::table('sns_settings')->where('key', $last->value)->value('value'));
    }

    public function test_a_mail_template(): void
    {
        $template = array_values(array_filter(MailTemplate::cases(), fn (MailTemplate $t) => $t->isConfigurable()))[0];
        $ran = $this->duringSave('mail_templates', fn () => DB::table('mail_templates')->insert(['key' => $template->value, 'is_enabled' => true]));

        $page = app(MailTemplateSettings::class);
        $save = fn () => DB::transaction(fn () => $this->saveTemplate($template, ['enabled' => true, 'ja__body' => 'new wording']));
        Closure::bind($save, $page, MailTemplateSettings::class)();

        $this->assertTrue($ran());
        $this->assertDatabaseHas('mail_template_translations', ['locale' => 'ja', 'body' => 'new wording']);
    }

    /** Deleting a translation that is not there locks the gap where another template's would go. */
    public function test_a_mail_template_saved_in_english_alone_leaves_room_for_anothers_translation(): void
    {
        [$template, $other] = array_values(array_filter(MailTemplate::cases(), fn (MailTemplate $t) => $t->isConfigurable()));
        DB::table('mail_templates')->insert([['key' => $template->value, 'is_enabled' => true], ['key' => $other->value, 'is_enabled' => true]]);
        $otherId = DB::table('mail_templates')->where('key', $other->value)->value('id');
        $ran = $this->duringSave('mail_template_translations', fn () => DB::table('mail_template_translations')
            ->insert(['mail_template_id' => $otherId, 'locale' => 'en', 'body' => 'new wording']));

        $page = app(MailTemplateSettings::class);
        $save = fn () => DB::transaction(fn () => $this->saveTemplate($template, ['enabled' => true, 'ja__body' => $template->defaultBody('ja'), 'en__body' => 'new wording']));
        Closure::bind($save, $page, MailTemplateSettings::class)();

        $this->assertTrue($ran());
        $this->assertSame(2, DB::table('mail_template_translations')->where(['locale' => 'en', 'body' => 'new wording'])->count());
        $this->assertDatabaseMissing('mail_template_translations', ['locale' => 'ja']);
    }

    /** @return Closure(): bool whether the other write ran */
    private function duringSave(string $table, Closure $write): Closure
    {
        $ran = false;
        DB::listen(function (QueryExecuted $query) use (&$ran, $table, $write): void {
            if (! $ran && $query->connectionName !== self::SECOND && DB::transactionLevel() > 0 && str_contains($query->sql, "`{$table}`")) {
                $ran = true;
                $this->onSecondConnection($write);
            }
        });

        return function () use (&$ran): bool {
            return $ran;
        };
    }
}
