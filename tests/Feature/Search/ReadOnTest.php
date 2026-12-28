<?php

namespace Tests\Feature\Search;

use App\Features\Search\Data\SearchPage;
use App\Features\Search\Queries\ReadOn;
use App\Features\Search\Queries\SearchEntries;
use App\Features\Search\SearchKind;
use App\Models\Diary;
use App\Models\Member;
use App\Support\Stream\StreamCursor;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ReadOnTest extends TestCase
{
    use RefreshDatabase;

    private Member $viewer;

    private int $windows = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->viewer = Member::factory()->create();
    }

    public function test_the_first_request_reads_one_window(): void
    {
        $this->diaries(['tea', ...array_fill(0, 8, 'milk')]);

        $page = $this->read(null);

        $this->assertSame(1, $this->windows);
        $this->assertCount(0, $page->rows);
        $this->assertNotNull($page->searchedTo);
    }

    public function test_reading_on_passes_over_empty_windows_to_the_end(): void
    {
        [$oldest] = $this->diaries(['tea', ...array_fill(0, 12, 'milk')]);

        $page = $this->read($this->read(null)->next);

        $this->assertSame([$oldest], $page->rows->modelKeys());
        $this->assertNull($page->next);
        $this->assertNull($page->searchedTo);
    }

    /** @return array<string, array{int}> */
    public static function sizes(): array
    {
        return ['one' => [1], 'two' => [2], 'three' => [3], 'as many as there are' => [7]];
    }

    #[DataProvider('sizes')]
    public function test_pages_filled_over_several_windows_meet_without_a_gap_or_a_repeat(int $perPage): void
    {
        $words = ['tea', 'milk', 'milk', 'tea', 'tea', 'milk', 'milk', 'milk', 'milk', 'tea', 'tea', 'tea', 'milk', 'tea'];
        $ids = $this->diaries($words);
        $expected = array_reverse(array_values(array_filter($ids, fn (int $i): bool => $words[$i] === 'tea', ARRAY_FILTER_USE_KEY)));

        $seen = [];
        $before = null;
        for ($i = 0; $i < 20; $i++) {
            $page = $this->read($before, $perPage);
            $this->assertLessThanOrEqual($perPage, $page->rows->count());
            array_push($seen, ...$page->rows->modelKeys());
            if (($before = $page->next) === null) {
                break;
            }
        }

        $this->assertNull($before);
        $this->assertSame($expected, $seen);
    }

    public function test_a_restored_page_reads_on_until_it_has_the_rows_it_held(): void
    {
        $ids = $this->diaries(['tea', ...array_fill(0, 8, 'milk'), 'tea', 'tea']);

        $this->assertSame([$ids[10], $ids[9], $ids[0]], $this->read(null, held: 3)->rows->modelKeys());
        $this->assertSame([$ids[10], $ids[9]], $this->read(null, held: 2)->rows->modelKeys());
    }

    public function test_no_window_starts_once_the_time_is_spent(): void
    {
        $this->diaries(['tea', ...array_fill(0, 12, 'milk')]);
        $first = $this->read(null);
        $this->windows = 0;

        $page = $this->read($first->next, seconds: 0.0);

        $this->assertSame(1, $this->windows);
        $this->assertNotNull($page->searchedTo);
        $this->assertTrue($page->next->at->lessThan($first->next->at));
    }

    public function test_a_row_that_moves_back_between_two_windows_is_listed_once(): void
    {
        $ids = $this->diaries(['tea', 'milk', 'milk', 'milk', 'tea', 'milk', 'milk', 'milk']);
        $first = $this->read(null);

        $page = ReadOn::from($first->next, 20, function (?StreamCursor $from, int $rows) use ($ids): SearchPage {
            $found = app(SearchEntries::class)($this->viewer, SearchKind::Diary, ['tea'], $from, window: 3, perPage: $rows);
            Diary::query()->whereKey($ids[4])->update(['created_at' => now()->subYear()]);

            return $found;
        }, 60.0);

        $this->assertSame([$ids[0], $ids[4]], $page->rows->modelKeys());
    }

    /** @return SearchPage<Diary> */
    private function read(?StreamCursor $before, int $perPage = 20, float $seconds = 60.0, int $held = 0): SearchPage
    {
        return ReadOn::from($before, $perPage, function (?StreamCursor $from, int $rows): SearchPage {
            $this->windows++;

            return app(SearchEntries::class)($this->viewer, SearchKind::Diary, ['tea'], $from, window: 3, perPage: $rows);
        }, $seconds, $held);
    }

    /**
     * @param  list<string>  $bodies  oldest first, a day apart
     * @return list<int>
     */
    private function diaries(array $bodies): array
    {
        return array_map(fn (int $i): int => Diary::factory()->create([
            'title' => 'Note',
            'body' => $bodies[$i],
            'visibility' => Visibility::Members,
            'created_at' => now()->subDays(count($bodies) - $i),
        ])->getKey(), array_keys($bodies));
    }
}
