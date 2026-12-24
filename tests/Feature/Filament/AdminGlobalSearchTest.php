<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\InstallsPanelExtension;
use Tests\TestCase;

class AdminGlobalSearchTest extends TestCase
{
    use InstallsPanelExtension;
    use RefreshDatabase;

    /** Without a rendered snapshot the browser holds nothing to send a search to; the locale switch, once beside the box, must stay. */
    public function test_the_panel_renders_no_global_search(): void
    {
        $this->actingAsAdmin();

        $this->get('/admin/add-on-page')
            ->assertOk()
            ->assertDontSee('fi-global-search', false)
            ->assertDontSee('Livewire\\\\GlobalSearch', false)
            ->assertSee('op-locale-switch', false);

        Filament::setCurrentPanel('admin');
        $this->assertFalse(Filament::isGlobalSearchEnabled());
        $this->assertNull(Filament::getGlobalSearchProvider());
    }
}
