<?php

declare(strict_types=1);

namespace Tests\Feature\Classic;

use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** What the script does is tested in resources/js/classic-submit-once.test.tsx. */
class ClassicSubmitOnceTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_classic_page_carries_the_script_that_posts_a_form_once(): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, 'classic_default');

        $this->get('/login')->assertOk()->assertSee('js/classic-submit-once.js', false);
        $this->actingAs(Member::factory()->create())->get('/diary/new')
            ->assertOk()->assertSee('js/classic-submit-once.js', false);
    }
}
