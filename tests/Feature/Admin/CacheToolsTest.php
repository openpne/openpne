<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class CacheToolsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_press_forgets_the_managed_caches_and_says_so(): void
    {
        $this->withoutVite();
        $this->actingAsAdmin();
        $this->get('/admin/cache-tools')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('cache-tools', false));
        Cache::put('sns_settings', ['sentinel' => true], 60);
        Cache::put('terms.ja', ['sentinel' => true], 60);

        $this->post('/admin/cache-tools/clear')->assertRedirect('/admin/cache-tools')->assertSessionHas('status', __('Caches cleared'));

        $this->assertNotSame(['sentinel' => true], Cache::get('sns_settings'));
        $this->assertNotSame(['sentinel' => true], Cache::get('terms.ja'));
    }
}
