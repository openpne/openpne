<?php

namespace Tests\Feature\Search;

use App\Features\Diary\Queries\SearchDiaries;
use App\Features\GroupTopic\Queries\SearchGroupBoards;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Diary;
use App\Models\Group;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Support\Visibility;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The searches that show a total (docs/internals/search.md, "The screens with a total"). */
class SearchTotalTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function searches(): array
    {
        return ['diaries' => ['diaries'], 'topics' => ['topics']];
    }

    #[DataProvider('searches')]
    public function test_the_page_and_the_total_come_out_of_one_read_of_the_text(string $of): void
    {
        $search = $this->search($of);
        $expected = [[1, 5, 2], [2, 5, 2], [3, 5, 1]];

        foreach ($expected as [$page, $total, $rows]) {
            [$found, $reads] = $this->onPage($page, fn () => $search('tea'));
            $this->assertSame([$total, $rows, 3, $page], [$found->total(), $found->count(), $found->lastPage(), $found->currentPage()]);
            $this->assertSame(1, $reads);
        }

        [$none, $reads] = $this->onPage(1, fn () => $search('coffee'));
        $this->assertSame([0, 0, 1], [$none->total(), $none->count(), $reads]);
    }

    #[DataProvider('searches')]
    public function test_a_page_past_the_last_still_knows_the_total(string $of): void
    {
        $search = $this->search($of);

        [$found] = $this->onPage(9, fn () => $search('tea'));
        $this->assertSame([5, 0, 3], [$found->total(), $found->count(), $found->lastPage()]);

        [$none] = $this->onPage(9, fn () => $search('coffee'));
        $this->assertSame([0, 0], [$none->total(), $none->count()]);
    }

    /** @return Closure(string): LengthAwarePaginator<int, mixed> two rows a page, over five that say tea */
    private function search(string $of): Closure
    {
        $viewer = Member::factory()->create();
        if ($of === 'diaries') {
            Diary::factory()->count(5)->create(['title' => 'Note', 'body' => 'tea', 'visibility' => Visibility::Members]);
            Diary::factory()->create(['title' => 'Note', 'body' => 'milk', 'visibility' => Visibility::Members]);

            return fn (string $keyword) => (new SearchDiaries)($viewer, $keyword, perPage: 2);
        }

        $group = Group::factory()->create(['topic_read_access' => TopicReadAccess::Everyone]);
        GroupTopic::factory()->for($group)->count(5)->create(['name' => 'Note', 'body' => 'tea']);
        GroupTopic::factory()->for($group)->create(['name' => 'Note', 'body' => 'milk']);

        return fn (string $keyword) => (new SearchGroupBoards)($viewer, GroupTopic::class, $keyword, perPage: 2);
    }

    /** @return array{LengthAwarePaginator<int, mixed>, int} what was found, and how many statements compared text */
    private function onPage(int $page, Closure $search): array
    {
        Paginator::currentPageResolver(fn (): int => $page);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $found = $search();
        DB::disableQueryLog();

        return [$found, collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains(strtolower($q['query']), ' like '))->count()];
    }
}
