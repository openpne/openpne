<?php

namespace Tests\Feature\Diary\Queries;

use App\Features\Diary\Queries\SearchDiaries;
use App\Models\Diary;
use App\Models\Member;
use App\Support\BodyFormat;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SearchDiariesTest extends TestCase
{
    use RefreshDatabase;

    public function test_matches_keyword_in_title_or_body(): void
    {
        $viewer = Member::factory()->create();
        $this->diary('Laravel tips', 'about the framework');
        $this->diary('Cooking', 'I love laravel pasta');
        $this->diary('Unrelated', 'nothing here');

        $result = (new SearchDiaries)($viewer, 'laravel');

        // Case-insensitive LIKE matches the title of one and the body of the other.
        $this->assertSame(2, $result->total());
    }

    public function test_the_separator_beside_a_mark_is_not_matched(): void
    {
        $viewer = Member::factory()->create();
        $this->diary('Shop', '東京&#8288;**「本店」**&#8288;で88円')->update(['format' => BodyFormat::Markdown]);
        $this->diary('Trip', '東京&#8288;**「駅」**')->update(['format' => BodyFormat::Markdown]);
        $foldsWidth = DB::connection()->getDriverName() === 'mysql';

        foreach (['88' => 1, '８８' => $foldsWidth ? 1 : 0, '٨٨' => $foldsWidth ? 1 : 0, '8288' => 0, '&#' => 0, ';' => 0, '東京' => 2, '88円' => 1] as $term => $found) {
            $this->assertSame($found, (new SearchDiaries)($viewer, (string) $term)->total(), (string) $term);
        }
    }

    public function test_the_same_text_in_a_plain_body_is_found_since_its_reader_sees_it(): void
    {
        $this->diary('Tip', 'HTMLでは &#8288; と書くと改行されません');

        $this->assertSame(1, (new SearchDiaries)(Member::factory()->create(), '&#8288;')->total());
    }

    public function test_multiple_terms_are_and_connected(): void
    {
        $viewer = Member::factory()->create();
        $this->diary('Laravel and React', 'full stack');
        $this->diary('Laravel only', 'backend');

        $result = (new SearchDiaries)($viewer, 'laravel react');

        $this->assertSame(1, $result->total());
    }

    public function test_full_width_space_separates_terms(): void
    {
        $viewer = Member::factory()->create();
        $this->diary('Laravel React', 'x');
        $this->diary('Laravel', 'y');

        $result = (new SearchDiaries)($viewer, 'laravel　react');

        $this->assertSame(1, $result->total());
    }

    public function test_empty_keyword_returns_all_member_visible_diaries(): void
    {
        $viewer = Member::factory()->create();
        $this->diary('A', 'a');
        $this->diary('B', 'b');

        $this->assertSame(2, (new SearchDiaries)($viewer, '   ')->total());
    }

    public function test_only_searches_the_all_member_tier(): void
    {
        $viewer = Member::factory()->create();
        $owner = Member::factory()->create();
        Diary::factory()->create([
            'member_id' => $owner->getKey(), 'title' => 'secret laravel',
            'visibility' => Visibility::Friends,
        ]);
        Diary::factory()->create([
            'member_id' => $owner->getKey(), 'title' => 'public laravel',
            'visibility' => Visibility::Members,
        ]);

        $result = (new SearchDiaries)($viewer, 'laravel');

        // Friend-only/private diaries are out of the searchable tier.
        $this->assertSame(1, $result->total());
    }

    public function test_excludes_a_blocking_owners_diary(): void
    {
        $viewer = Member::factory()->create();
        $blocker = Member::factory()->create();
        Diary::factory()->create([
            'member_id' => $blocker->getKey(), 'title' => 'blocked laravel',
            'visibility' => Visibility::Members,
        ]);
        DB::table('member_blocks')->insert([
            'blocker_id' => $blocker->getKey(), 'blocked_id' => $viewer->getKey(),
            'created_at' => now(),
        ]);

        $this->assertSame(0, (new SearchDiaries)($viewer, 'laravel')->total());
    }

    public function test_results_are_paginated(): void
    {
        $viewer = Member::factory()->create();
        Diary::factory()->count(25)->create([
            'title' => 'laravel', 'visibility' => Visibility::Members,
        ]);

        $result = (new SearchDiaries)($viewer, 'laravel', perPage: 20);

        $this->assertSame(20, $result->perPage());
        $this->assertSame(25, $result->total());
    }

    private function diary(string $title, string $body): Diary
    {
        return Diary::factory()->create([
            'title' => $title, 'body' => $body, 'visibility' => Visibility::Members,
        ]);
    }
}
