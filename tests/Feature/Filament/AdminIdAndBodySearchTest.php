<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\Diaries\Pages\ListDiaries;
use App\Filament\Resources\GroupEvents\Pages\ListGroupEvents;
use App\Filament\Resources\Groups\Pages\ListGroups;
use App\Filament\Resources\GroupTopics\Pages\ListGroupTopics;
use App\Filament\Resources\Members\Pages\ListMembers;
use App\Filament\Support\CollatedSearch;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Group;
use App\Models\GroupCategory;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\GroupTopic;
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
            'members' => [ListMembers::class, fn (int $id): Model => Member::factory()->create(['id' => $id, 'name' => 'Plain', 'email' => fake()->unique()->lexify('????????').'@example.com'])],
            'groups' => [ListGroups::class, fn (int $id): Model => Group::factory()->create(['id' => $id, 'name' => 'Plain '.fake()->unique()->lexify('????')])],
            'diaries' => [ListDiaries::class, fn (int $id): Model => Diary::factory()->create(['id' => $id, 'title' => 'Plain', 'body' => 'Plain'])],
            'topics' => [ListGroupTopics::class, fn (int $id): Model => GroupTopic::factory()->create(['id' => $id, 'name' => 'Plain', 'body' => 'Plain'])],
            'events' => [ListGroupEvents::class, fn (int $id): Model => GroupEvent::factory()->create(['id' => $id, 'name' => 'Plain', 'body' => 'Plain'])],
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
