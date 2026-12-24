<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Support\CollatedSearch;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CollatedSearchTest extends TestCase
{
    use RefreshDatabase;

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
