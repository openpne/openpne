<?php

namespace Tests\Unit\Support;

use App\Support\SearchExcerpt;
use PHPUnit\Framework\TestCase;

class SearchExcerptTest extends TestCase
{
    public function test_a_short_text_is_whole_and_on_one_line(): void
    {
        $this->assertSame('green tea at noon', SearchExcerpt::of(" green tea\n\tat　noon ", ['noon']));
    }

    public function test_a_term_far_into_the_text_is_shown_with_what_leads_to_it(): void
    {
        $text = str_repeat('あ', 300).'抹茶'.str_repeat('い', 300);

        $this->assertSame('…'.str_repeat('あ', 12).'抹茶'.str_repeat('い', 126).'…', SearchExcerpt::of($text, ['抹茶']));
    }

    public function test_the_first_of_the_terms_decides(): void
    {
        $text = 'tea '.str_repeat('あ', 300).'抹茶';

        $this->assertStringStartsWith('tea ', SearchExcerpt::of($text, ['抹茶', 'tea']));
    }

    public function test_a_term_is_found_across_case_kana_and_width(): void
    {
        $lead = str_repeat('。', 300);

        foreach ([['ＴＥＡ', 'tea'], ['コーヒー', 'こーひー'], ['ｶﾚｰ', 'カレ'], ['İ TEA', 'tea']] as [$written, $term]) {
            $this->assertStringContainsString($written, SearchExcerpt::of($lead.$written, [$term]), $written);
        }
    }

    public function test_a_term_not_found_leaves_the_beginning(): void
    {
        $this->assertSame(str_repeat('あ', 140).'…', SearchExcerpt::of(str_repeat('あ', 141), ['x']));
    }
}
