<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\Files\Pages\ListFiles;
use App\Filament\Resources\GroupCategories\Pages\ListGroupCategories;
use App\Filament\Resources\Groups\GroupResource;
use App\Filament\Resources\Groups\Pages\ListGroups;
use App\Filament\Resources\Profiles\Pages\ListProfiles;
use App\Models\Group;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SearchAndNameOrderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();
    }

    public function test_a_table_search_folds_ascii_case(): void
    {
        $group = Group::factory()->create(['name' => 'tanaka']);

        Livewire::test(ListGroups::class)->searchTable('TANAKA')->assertCanSeeTableRecords([$group]);
    }

    public function test_mysql_table_search_folds_kana_but_tells_the_voiced_mark_apart(): void
    {
        $this->skipUnlessDriver('mysql');
        $katakana = Group::factory()->create(['name' => 'タナカ']);
        $voiced = Group::factory()->create(['name' => 'ば']);

        Livewire::test(ListGroups::class)->searchTable('たなか')->assertCanSeeTableRecords([$katakana]);
        Livewire::test(ListGroups::class)->searchTable('は')->assertCanNotSeeTableRecords([$voiced]);
    }

    public function test_mariadb_table_search_tells_kana_and_the_voiced_mark_apart(): void
    {
        $this->skipUnlessDriver('mariadb');
        $katakana = Group::factory()->create(['name' => 'タナカ']);
        $voiced = Group::factory()->create(['name' => 'ば']);

        Livewire::test(ListGroups::class)->searchTable('たなか')->assertCanNotSeeTableRecords([$katakana]);
        Livewire::test(ListGroups::class)->searchTable('は')->assertCanNotSeeTableRecords([$voiced]);
    }

    public function test_the_global_search_folds_ascii_case(): void
    {
        Group::factory()->create(['name' => 'tanaka']);

        $this->assertContains('tanaka', $this->globalSearchTitles('TANAKA'));
    }

    public function test_mysql_global_search_folds_kana_but_tells_the_voiced_mark_apart(): void
    {
        $this->skipUnlessDriver('mysql');
        Group::factory()->create(['name' => 'タナカ']);
        Group::factory()->create(['name' => 'ば']);

        $this->assertContains('タナカ', $this->globalSearchTitles('たなか'));
        $this->assertNotContains('ば', $this->globalSearchTitles('は'));
    }

    public function test_mariadb_global_search_tells_kana_and_the_voiced_mark_apart(): void
    {
        $this->skipUnlessDriver('mariadb');
        Group::factory()->create(['name' => 'タナカ']);
        Group::factory()->create(['name' => 'ば']);

        $this->assertNotContains('タナカ', $this->globalSearchTitles('たなか'));
        $this->assertNotContains('ば', $this->globalSearchTitles('は'));
    }

    /**
     * PHP's and MySQL's lower case differ for these, so lowering the term in PHP and the column in
     * SQL misses the very name that was typed.
     *
     * @return array<string, array{string}>
     */
    public static function names(): array
    {
        return [
            'dotted capital I' => ['İstanbul'],
            'final sigma' => ['ΟΣ'],
            'Deseret' => ['𐐀'],
            'Georgian' => ['Ⴀ'],
            'umlaut' => ['ÄRZTE'],
            'full-width' => ['ＡＢＣ部'],
            'acute' => ['Émile'],
        ];
    }

    #[DataProvider('names')]
    public function test_a_name_finds_itself_in_a_table_and_the_global_search(string $name): void
    {
        $group = Group::factory()->create(['name' => $name]);

        Livewire::test(ListGroups::class)->searchTable($name)->assertCanSeeTableRecords([$group]);
        $this->assertContains($name, $this->globalSearchTitles($name));
    }

    /** @return array<string, array{class-string}> */
    public static function lists(): array
    {
        return [
            'groups' => [ListGroups::class],
            'group categories' => [ListGroupCategories::class],
            'files' => [ListFiles::class],
            'profile fields' => [ListProfiles::class],
        ];
    }

    /** Filament's own search SQL ends in escape '!'; the helper binds its escape character. */
    #[DataProvider('lists')]
    public function test_every_table_search_goes_through_the_helper(string $list): void
    {
        DB::enableQueryLog();
        Livewire::test($list)->searchTable('x')->assertOk();
        $searches = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => stripos($sql, ' like ') !== false);

        $this->assertNotEmpty($searches);
        foreach ($searches as $sql) {
            $this->assertStringContainsString('ESCAPE ?', $sql);
            $this->assertStringNotContainsStringIgnoringCase("escape '!'", $sql);
        }
    }

    public function test_every_global_search_goes_through_the_helper(): void
    {
        $resources = array_filter(
            Filament::getPanel('admin')->getResources(),
            fn (string $resource): bool => $resource::getGloballySearchableAttributes() !== [],
        );
        $this->assertNotEmpty($resources);

        foreach ($resources as $resource) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $resource::getGlobalSearchResults('x');
            $searches = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => stripos($sql, ' like ') !== false);

            $this->assertNotEmpty($searches, $resource);
            foreach ($searches as $sql) {
                $this->assertStringContainsString('ESCAPE ?', $sql, $resource);
                $this->assertStringNotContainsStringIgnoringCase("escape '!'", $sql, $resource);
            }
        }
    }

    /** @return list<string> */
    private function globalSearchTitles(string $search): array
    {
        return GroupResource::getGlobalSearchResults($search)->map(fn ($result): string => (string) $result->title)->all();
    }

    private function skipUnlessDriver(string $driver): void
    {
        if (DB::connection()->getDriverName() !== $driver) {
            $this->markTestSkipped("{$driver} only");
        }
    }
}
