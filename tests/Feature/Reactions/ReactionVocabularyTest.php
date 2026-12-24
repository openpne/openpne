<?php

namespace Tests\Feature\Reactions;

use App\Features\Reactions\ReactionVocabulary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The exact bytes of what a new site offers. Stored rows carry them, the picker is handed them and the add rule
 * compares against them, so an editor that helpfully drops a variation selector or swaps a lookalike
 * would strand every reaction already written with the old sequence — invisibly, since both spellings
 * draw the same glyph.
 */
class ReactionVocabularyTest extends TestCase
{
    use RefreshDatabase;

    /** Pinned as a literal, not as `all()[0]`: a per-site vocabulary may drop or move 👍, and the transfer still writes this. */
    public function test_an_openpne3_like_is_the_thumbs_up(): void
    {
        $this->assertSame("\u{1F44D}", ReactionVocabulary::LIKE);
    }

    public function test_the_vocabulary_is_the_pinned_code_points(): void
    {
        $this->assertSame(
            [
                "\u{1F44D}",
                "\u{2764}\u{FE0F}",
                "\u{1F602}",
                "\u{1F62E}",
                "\u{1F622}",
                "\u{1F64F}",
                "\u{1F389}",
                "\u{2705}",
            ],
            ReactionVocabulary::all(),
        );
    }
}
