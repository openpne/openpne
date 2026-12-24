<?php

declare(strict_types=1);

namespace Tests\Feature\AdminNext;

use App\Admin\Http\SettingsController;
use App\Models\AdminOperation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->actingAsAdmin();
    }

    /** @return array<string, array{string}> */
    public static function screens(): array
    {
        return array_map(static fn (string $screen): array => [$screen], array_combine(array_keys(SettingsController::SCREENS), array_keys(SettingsController::SCREENS)));
    }

    #[DataProvider('screens')]
    public function test_a_screen_saves_what_it_shows_and_an_unchanged_save_is_not_recorded(string $screen): void
    {
        $values = [];
        $this->get("/admin/next/settings/{$screen}")->assertOk()->assertInertia(function (AssertableInertia $page) use (&$values): void {
            $values = array_column($page->toArray()['props']['fields'], 'value', 'name');
        });

        $this->assertNotSame([], $values);
        $this->put("/admin/next/settings/{$screen}", $values)->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame(0, AdminOperation::query()->count());
        $this->get("/admin/next/settings/{$screen}")->assertInertia(fn (AssertableInertia $page) => $this->assertSame(
            $values,
            array_column($page->toArray()['props']['fields'], 'value', 'name'),
        ));
    }

    public function test_a_change_is_stored_and_recorded_by_item(): void
    {
        $this->put('/admin/next/settings/diary', ['diary_search_period_enabled' => true, 'diary_search_period_days' => '7'])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('sns_settings', ['key' => 'diary_search_period_days', 'value' => '7']);
        // Not sent, as by a page from before an update that added it: left as it was, not switched off.
        $this->assertDatabaseMissing('sns_settings', ['key' => 'diary_allow_web_public']);
        $details = AdminOperation::query()->sole()->details;
        $this->assertSame('DiarySettings', $details['screen']);
        $this->assertSame(['diary_search_period_enabled', 'diary_search_period_days'], $details['items']);
    }

    public function test_a_value_out_of_bounds_is_refused_by_its_name(): void
    {
        $this->put('/admin/next/settings/diary', ['diary_search_period_days' => '-1'])->assertSessionHasErrors('diary_search_period_days');
        $this->put('/admin/next/settings/registration', ['registration_mode' => 'everyone'])->assertSessionHasErrors('registration_mode');

        $this->assertDatabaseMissing('sns_settings', ['value' => 'everyone']);
    }

    public function test_an_unknown_screen_is_not_there(): void
    {
        $this->get('/admin/next/settings/nothing')->assertNotFound();
    }
}
