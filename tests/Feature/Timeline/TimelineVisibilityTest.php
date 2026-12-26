<?php

namespace Tests\Feature\Timeline;

use App\Features\Timeline\TimelineVisibility;
use App\Support\Feature;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class TimelineVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_form_offers_and_accepts_what_the_site_allows(): void
    {
        // Web-public is off by default, as OpenPNE 3's op_activity_is_open is.
        $this->assertOffered([Visibility::Members, Visibility::Friends, Visibility::Private]);

        $this->setSnsSetting(SnsSettingKey::TimelineAllowWebPublic, true);
        $this->assertOffered([Visibility::Open, Visibility::Members, Visibility::Friends, Visibility::Private]);

        $this->setSnsSetting(Feature::Friend->settingKey(), false);
        $this->assertOffered([Visibility::Open, Visibility::Members, Visibility::Private]);

        $this->setSnsSetting(SnsSettingKey::TimelineAllowWebPublic, false);
        $this->assertOffered([Visibility::Members, Visibility::Private]);
    }

    /** @param  list<Visibility>  $offered */
    private function assertOffered(array $offered): void
    {
        $this->assertSame($offered, TimelineVisibility::options());
        $accepted = array_filter(Visibility::cases(), fn (Visibility $visibility): bool => Validator::make(
            ['visibility' => (string) $visibility->value],
            ['visibility' => TimelineVisibility::rule()],
        )->passes());
        $this->assertEqualsCanonicalizing(array_column($offered, 'name'), array_column($accepted, 'name'));
    }
}
