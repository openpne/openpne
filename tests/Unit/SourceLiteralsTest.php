<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\SourceLiterals;

class SourceLiteralsTest extends TestCase
{
    public function test_comments_are_skipped_inside_an_array(): void
    {
        $source = "export const LIST: readonly string[] = [\n"
            ."    // A guest's page isn't a member's [either].\n"
            ."    'a/one', // it's shared\n"
            ."    /* don't 'b/off' ] */\n"
            ."    'c/two',\n"
            ."];\n"
            ."const LATER = ['d/after'];\n";

        $this->assertSame(['a/one', 'c/two'], SourceLiterals::after($source, '/LIST[^=]*=\s*\[/'));
    }

    public function test_the_closing_token_can_be_other_than_a_bracket(): void
    {
        $source = "    layout: 'wide' // isn't 'tall'; not yet\n        | 'compact';\n    size: 'x';\n";

        $this->assertSame(['wide', 'compact'], SourceLiterals::after($source, '/layout: /', ';'));
    }

    public function test_a_missing_declaration_reads_as_null(): void
    {
        $this->assertNull(SourceLiterals::after("const OTHER = ['a'];", '/LIST = \[/'));
    }
}
