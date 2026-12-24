<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** How the search and the order by name read letters, which each database does its own way (App\Support\Database\SearchCollation). */
class MemberListCollationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite()->actingAsAdmin(Member::factory()->administrator()->create(['name' => '0', 'email' => 'zero@example.test']));
    }

    public function test_the_search_folds_ascii_case(): void
    {
        $member = $this->named('tanaka');

        $this->assertSame([$member->id], $this->ids(['q' => 'TANAKA']));
    }

    public function test_kana_are_told_apart_as_the_database_does(): void
    {
        $katakana = $this->named('タナカ');
        $this->named('ば');

        $this->assertSame(DB::connection()->getDriverName() === 'mysql' ? [$katakana->id] : [], $this->ids(['q' => 'たなか']));
        $this->assertSame([], $this->ids(['q' => 'は']));
    }

    #[DataProvider('names')]
    public function test_a_name_finds_itself(string $name): void
    {
        $this->assertSame([$this->named($name)->id], $this->ids(['q' => $name]));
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

    /** Created in neither the expected order nor its reverse, nor in the order of a plain comparison. */
    public function test_names_sort_as_the_database_orders_letters(): void
    {
        [$created, $sorted] = match (DB::connection()->getDriverName()) {
            'mysql' => [['阿', '愛', '亜'], ['亜', '阿', '愛']],
            'mariadb', 'sqlite' => [['Tanaka', 'たなか', 'abe'], ['abe', 'Tanaka', 'たなか']],
        };
        $ids = [];
        foreach ($created as $name) {
            $ids[$name] = $this->named($name)->id;
        }

        $this->assertSame(array_map(fn (string $name): int => $ids[$name], $sorted), array_slice($this->ids(['sort' => 'name']), 1));
    }

    private function named(string $name): Member
    {
        return Member::factory()->create(['name' => $name, 'email' => fake()->unique()->numerify('########').'@example.test']);
    }

    /**
     * @param  array<string, string>  $query
     * @return list<int>
     */
    private function ids(array $query): array
    {
        $ids = [];
        $this->get('/admin/members?'.http_build_query($query))->assertInertia(function (AssertableInertia $page) use (&$ids): void {
            $ids = array_column($page->toArray()['props']['list']['rows'], 'id');
        });

        return $ids;
    }
}
