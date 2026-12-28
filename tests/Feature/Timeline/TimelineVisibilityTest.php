<?php

namespace Tests\Feature\Timeline;

use App\Features\Timeline\TimelineVisibility;
use App\Support\Feature;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class TimelineVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_form_offers_and_accepts_the_audiences_inside_the_site(): void
    {
        $this->assertOffered([Visibility::Members, Visibility::Friends, Visibility::Private]);

        $this->setSnsSetting(Feature::Friend->settingKey(), false);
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
