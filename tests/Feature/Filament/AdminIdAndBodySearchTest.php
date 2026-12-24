<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\Groups\Pages\ListGroups;
use App\Filament\Support\CollatedSearch;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Group;
use App\Models\GroupCategory;
use App\Models\GroupMember;
use App\Models\Member;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    /** @return array<string, array{class-string, callable(int): Model}> */
    public static function idLists(): array
    {
        return [
            'groups' => [ListGroups::class, fn (int $id): Model => Group::factory()->create(['id' => $id, 'name' => 'Plain '.fake()->unique()->lexify('????')])],
        ];
    }

    /** Explicit IDs hold one inside the other (a LIKE would see both) whatever the AUTO_INCREMENT state. */
    #[DataProvider('idLists')]
    public function test_a_whole_number_finds_the_row_with_that_id_and_no_other(string $list, callable $make): void
    {
        $one = $make(9100007);
        $other = $make(91000070);

        Livewire::test($list)->searchTable('9100007')
            ->assertCanSeeTableRecords([$one])
            ->assertCanNotSeeTableRecords([$other]);
        Livewire::test($list)->searchTable('９１００００７')->assertCanSeeTableRecords([$one]);
        Livewire::test($list)->searchTable('09100007')->assertCanNotSeeTableRecords([$one]);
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

    public function test_the_manager_columns_do_not_query_per_group(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Livewire::test(ListGroups::class)->assertOk();

            return count(DB::getQueryLog());
        };
        $addGroup = function (): void {
            $group = Group::factory()->create();
            GroupMember::factory()->admin()->create(['group_id' => $group->getKey()]);
            GroupMember::factory()->subAdmin()->create(['group_id' => $group->getKey()]);
        };

        $addGroup();
        $count();
        $one = $count();
        $addGroup();
        $addGroup();

        $this->assertSame($one, $count());
    }

    public function test_a_parent_is_searched_at_any_depth_and_a_row_without_one_is_passed_over(): void
    {
        $diary = Diary::factory()->for(Member::factory()->create(['name' => 'Garden keeper']), 'member')->create();
        $onDiary = DiaryComment::factory()->for($diary)->create(['body' => 'Plain']);
        $authorGone = DiaryComment::factory()->create(['body' => 'garden', 'member_id' => null]);

        $of = fn (string $attribute): array => CollatedSearch::apply(DiaryComment::query(), $attribute, 'garden')->pluck('id')->all();

        $this->assertSame([$onDiary->id], $of('diary.member.name'));
        $this->assertSame([], $of('member.name'));
        $this->assertSame([$onDiary->id, $authorGone->id], CollatedSearch::apply(CollatedSearch::apply(DiaryComment::query(), 'diary.member.name', 'garden'), 'body', 'garden', 'or')->orderBy('id')->pluck('id')->all());
    }
}
