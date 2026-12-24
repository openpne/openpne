<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Middleware\SetLocale;
use App\Models\AdminOperation;
use App\Services\TermService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class TermSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/admin/term-settings';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->actingAsAdmin();
    }

    public function test_a_term_is_stored_read_by_the_site_at_once_and_shown_again(): void
    {
        $this->assertSame('フレンド', app(TermService::class)->getTerms('ja')['friend']);
        DB::table('term_overrides')->insert(['name' => 'community', 'locale' => 'en', 'value' => 'club']);

        $this->put(self::URL, ['ja__friend' => ' ともだち '])->assertSessionHasNoErrors()->assertRedirect(self::URL);
        $this->put(self::URL, ['ja__friend' => 'なかま'])->assertSessionHasNoErrors();

        $this->assertSame('なかま', app(TermService::class)->getTerms('ja')['friend']);
        $this->assertSame('なかま', $this->fields('ja')['ja__friend']['value']);
        $this->assertSame(
            ['community' => 'club', 'friend' => 'なかま'],
            DB::table('term_overrides')->orderBy('name')->pluck('value', 'name')->all(),
        );
        $this->assertEquals(['screen' => 'TermSettings', 'items' => ['friend:ja']], AdminOperation::query()->latest('id')->first()->details);
    }

    #[TestWith([''])]
    #[TestWith(['   '])]
    #[TestWith(['フレンド'])]
    public function test_a_blank_or_the_default_goes_back_to_the_default(string $value): void
    {
        DB::table('term_overrides')->insert(['name' => 'friend', 'locale' => 'ja', 'value' => 'ともだち']);

        $this->put(self::URL, ['ja__friend' => $value])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('term_overrides', 0);
        $this->assertSame('フレンド', $this->fields('ja')['ja__friend']['value']);
    }

    public function test_saving_every_default_as_shown_stores_and_records_nothing(): void
    {
        // The OpenPNE 3 upgrade stores every term, those left at their default included.
        DB::table('term_overrides')->insert(['name' => 'friend', 'locale' => 'en', 'value' => TermService::defaults('en')['friend']]);

        $this->put(self::URL, array_column($this->fields('ja'), 'value', 'name'))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('term_overrides', 0);
        $this->assertDatabaseCount('admin_operations', 0);
    }

    public function test_a_value_over_the_column_or_of_no_text_is_refused(): void
    {
        foreach ([str_repeat('あ', 256), ['a'], null] as $value) {
            $this->put(self::URL, ['ja__friend' => $value])->assertSessionHasErrors('ja__friend');
        }
        $this->assertDatabaseCount('term_overrides', 0);
    }

    #[TestWith(['ja', 'グループ (community)'])]
    #[TestWith(['en', 'Group (community)'])]
    public function test_a_label_names_the_term_by_its_default_in_the_panel_language_and_its_key(string $panel, string $expected): void
    {
        DB::table('term_overrides')->insert([
            ['name' => 'community', 'locale' => 'ja', 'value' => 'サークル'],
            ['name' => 'community', 'locale' => 'en', 'value' => 'club'],
        ]);

        $fields = $this->fields($panel);
        foreach (SetLocale::SUPPORTED_LOCALES as $locale) {
            $this->assertSame($expected, $fields["{$locale}__community"]['label']);
            $this->assertSame(TermService::defaults($locale)['community'], $fields["{$locale}__community"]['placeholder']);
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function fields(string $panel): array
    {
        $fields = [];
        $this->withSession([SetLocale::ADMIN_SESSION_KEY => $panel])->get(self::URL)->assertOk()->assertInertia(function (AssertableInertia $page) use (&$fields): void {
            $fields = array_merge(...array_column($page->component('settings', false)->toArray()['props']['sections'], 'fields'));
        });

        return array_column($fields, null, 'name');
    }
}
