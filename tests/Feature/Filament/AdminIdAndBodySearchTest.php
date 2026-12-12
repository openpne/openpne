<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\Diaries\Pages\ListDiaries;
use App\Filament\Resources\GroupEvents\Pages\ListGroupEvents;
use App\Filament\Resources\Groups\Pages\ListGroups;
use App\Filament\Resources\GroupTopics\Pages\ListGroupTopics;
use App\Filament\Resources\Members\Pages\ListMembers;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupCategory;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\Member;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminIdAndBodySearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();
    }

    /** @return array<string, array{class-string, callable(): Model}> */
    public static function idLists(): array
    {
        return [
            'members' => [ListMembers::class, fn (): Model => Member::factory()->create(['name' => 'Plain', 'email' => fake()->unique()->lexify('????????').'@example.com'])],
            'groups' => [ListGroups::class, fn (): Model => Group::factory()->create(['name' => 'Plain '.fake()->unique()->word()])],
            'diaries' => [ListDiaries::class, fn (): Model => Diary::factory()->create(['title' => 'Plain', 'body' => 'Plain'])],
            'topics' => [ListGroupTopics::class, fn (): Model => GroupTopic::factory()->create(['name' => 'Plain', 'body' => 'Plain'])],
            'events' => [ListGroupEvents::class, fn (): Model => GroupEvent::factory()->create(['name' => 'Plain', 'body' => 'Plain'])],
        ];
    }

    /** One ID is picked inside another (1 in 11), so a LIKE match on the ID would see both; no other searched column holds a digit. */
    #[DataProvider('idLists')]
    public function test_a_whole_number_finds_the_row_with_that_id_and_no_other(string $list, callable $make): void
    {
        $rows = collect(range(1, 12))->map(fn (): Model => $make());
        $one = $rows->first(fn (Model $m): bool => (string) $m->getKey() !== '' && $rows->contains(fn (Model $o): bool => $o->getKey() !== $m->getKey() && str_contains((string) $o->getKey(), (string) $m->getKey())));
        $this->assertNotNull($one);
        $others = $rows->reject(fn (Model $m): bool => $m->is($one));

        Livewire::test($list)->searchTable((string) $one->getKey())
            ->assertCanSeeTableRecords([$one])
            ->assertCanNotSeeTableRecords($others);
        Livewire::test($list)->searchTable('0'.$one->getKey())->assertCanNotSeeTableRecords([$one]);
    }

    /** @return array<string, array{class-string, callable(string, string): Model}> */
    public static function bodyLists(): array
    {
        return [
            'diaries' => [ListDiaries::class, fn (string $t, string $b): Model => Diary::factory()->create(['title' => $t, 'body' => $b])],
            'topics' => [ListGroupTopics::class, fn (string $t, string $b): Model => GroupTopic::factory()->create(['name' => $t, 'body' => $b])],
            'events' => [ListGroupEvents::class, fn (string $t, string $b): Model => GroupEvent::factory()->create(['name' => $t, 'body' => $b])],
        ];
    }

    #[DataProvider('bodyLists')]
    public function test_the_title_search_also_reaches_the_body(string $list, callable $make): void
    {
        $inBody = $make('Plain', 'mentions Needle here');
        $inTitle = $make('Needle in title', 'plain');
        $neither = $make('Plain', 'plain');

        Livewire::test($list)->searchTable('needle')
            ->assertCanSeeTableRecords([$inBody, $inTitle])
            ->assertCanNotSeeTableRecords([$neither])
            ->assertDontSee('mentions Needle here');
    }

    public function test_groups_filter_by_category_and_list_their_admin_and_sub_admins(): void
    {
        $sports = GroupCategory::factory()->create(['name' => 'Sports']);
        $music = GroupCategory::factory()->create(['name' => 'Music']);
        $group = Group::factory()->create(['group_category_id' => $sports->getKey()]);
        $other = Group::factory()->create(['group_category_id' => $music->getKey()]);
        GroupMember::factory()->admin()->create(['group_id' => $group->getKey(), 'member_id' => Member::factory()->create(['name' => 'Akane'])->getKey()]);
        GroupMember::factory()->subAdmin()->create(['group_id' => $group->getKey(), 'member_id' => Member::factory()->create(['name' => 'Botan'])->getKey()]);
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => Member::factory()->create(['name' => 'Chika'])->getKey()]);

        Livewire::test(ListGroups::class)
            ->filterTable('group_category_id', $sports->getKey())
            ->assertCanSeeTableRecords([$group])
            ->assertCanNotSeeTableRecords([$other])
            ->assertTableColumnStateSet('admin', 'Akane', $group)
            ->assertTableColumnStateSet('sub_admins', ['Botan'], $group)
            ->assertDontSee('Chika');
    }
}
