<?php

declare(strict_types=1);

namespace Tests\Feature\File;

use App\Features\Diary\Queries\DiaryCommentHistory;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Member;
use App\Models\TimelinePost;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Two reads that SQLite answers by walking a whole table unless they are worded for it. */
final class SqlitePlanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('The plans of SQLite.');
        }
    }

    public function test_counting_the_pictures_of_a_page_does_not_list_every_file_of_the_site(): void
    {
        foreach ([
            Diary::query()->withCount(['pictures', 'nonPictures'])->orderByDesc('created_at')->limit(20),
            TimelinePost::query()->withExists(['pictures', 'images'])->whereKey([1, 2]),
        ] as $query) {
            /** @var Builder<Diary>|Builder<TimelinePost> $query */
            $this->assertStringNotContainsString('SCAN files', $this->plan($query->toSql(), $query->getBindings()));
        }
    }

    public function test_the_diaries_a_member_commented_on_are_found_from_the_comments(): void
    {
        $viewer = Member::factory()->create();
        DiaryComment::factory()->for($viewer, 'member')->for(Diary::factory())->create();
        $asked = [];
        DB::listen(function (QueryExecuted $query) use (&$asked): void {
            $asked[] = $query;
        });

        $this->assertCount(1, (new DiaryCommentHistory)($viewer));

        $history = collect($asked)->sole(fn (QueryExecuted $query): bool => str_contains($query->sql, 'last_comment_time'));
        $this->assertStringNotContainsString('SCAN diaries', $this->plan($history->sql, $history->bindings));
    }

    /** @param  array<int, mixed>  $bindings */
    private function plan(string $sql, array $bindings): string
    {
        return implode("\n", array_column(DB::select('explain query plan '.$sql, $bindings), 'detail'));
    }
}
