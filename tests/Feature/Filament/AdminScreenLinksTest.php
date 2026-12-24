<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Admin\Items\GroupCategories;
use App\Admin\Settings\Screens\GroupSettings;
use App\Filament\Resources\Groups\Pages\ListGroups;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminScreenLinksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();
    }

    public function test_the_group_list_links_to_the_settings_and_categories_of_groups(): void
    {
        $page = Livewire::test(ListGroups::class);

        foreach ([GroupSettings::getUrl(), GroupCategories::getUrl()] as $url) {
            $page->assertSeeHtml('href="'.$url.'"');
        }
    }
}
