<?php

declare(strict_types=1);

namespace Tests\Unit\Home;

use App\Features\Home\HomeBlocks;
use PHPUnit\Framework\TestCase;

class HomeBlocksTest extends TestCase
{
    public function test_nothing_stored_is_the_shipped_order_with_every_block_shown_and_is_stored_as_nothing(): void
    {
        $blocks = HomeBlocks::parse('');

        foreach (HomeBlocks::SHIPPED as $page => $ids) {
            $this->assertSame($ids, array_column($blocks[$page], 'id'));
            $this->assertNotContains(false, array_column($blocks[$page], 'shown'));
        }
        $this->assertSame('', HomeBlocks::encode($blocks));
    }

    public function test_an_order_and_what_is_left_out_come_back_as_stored(): void
    {
        $stored = 'issue:talk,-newcomers,joinedEvents,birthdays,stories,upcomingEvents,newGroups';

        $this->assertSame($stored, HomeBlocks::encode(HomeBlocks::parse($stored)));
        $this->assertSame(['id' => 'newcomers', 'shown' => false], HomeBlocks::parse($stored)['issue'][1]);
        $this->assertSame(HomeBlocks::SHIPPED['whats_new'], array_column(HomeBlocks::parse($stored)['whats_new'], 'id'));
    }

    /** As after an update that added one: a site that arranged its home still gets to see it. */
    public function test_a_block_the_stored_order_does_not_name_stands_where_it_is_shipped(): void
    {
        $this->assertSame(
            ['newGroups', 'birthdays', 'newcomers', 'stories', 'talk', 'upcomingEvents', 'joinedEvents'],
            array_column(HomeBlocks::parse('issue:newGroups,newcomers,stories,talk,upcomingEvents,joinedEvents')['issue'], 'id'),
        );
        $this->assertTrue(HomeBlocks::parse('issue:newGroups,newcomers,stories,talk,upcomingEvents,joinedEvents')['issue'][1]['shown']);
    }

    /** As after an update that removed one, or a value written by hand. */
    public function test_what_is_not_a_block_is_dropped_and_one_named_twice_stands_once(): void
    {
        foreach (['issue:gone,talk,-talk,,', 'nowhere:talk', '|||', ':', 'issue'] as $stored) {
            $blocks = HomeBlocks::parse($stored);
            $this->assertSame(array_keys(HomeBlocks::SHIPPED), array_keys($blocks), $stored);
            $this->assertEqualsCanonicalizing(HomeBlocks::SHIPPED['issue'], array_column($blocks['issue'], 'id'), $stored);
        }
        $this->assertFalse(array_column(HomeBlocks::parse('issue:talk,-talk')['issue'], 'shown', 'id')['talk']);
    }

    /** One missing from its page would be a row in the look editor that does nothing. */
    public function test_every_block_is_drawn_on_its_page_and_named_in_the_look_editor(): void
    {
        $js = dirname(__DIR__, 3).'/resources/js';
        $editor = (string) file_get_contents("{$js}/admin/pages/look.tsx");

        foreach (['issue' => 'home/issue.tsx', 'whats_new' => 'dashboard.tsx'] as $page => $file) {
            $drawn = (string) file_get_contents("{$js}/pages/{$file}");
            foreach (HomeBlocks::SHIPPED[$page] as $id) {
                $this->assertMatchesRegularExpression("~^ +{$id}: .*(&&|\\?\\.map)~m", $drawn, $id);
                $this->assertMatchesRegularExpression("~^ +{$id}: '~m", $editor, $id);
            }
        }
    }
}
