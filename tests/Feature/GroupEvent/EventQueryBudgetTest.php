<?php

declare(strict_types=1);

namespace Tests\Feature\GroupEvent;

use App\Features\Group\GroupRole;
use App\Models\GroupEvent;
use PHPUnit\Framework\Attributes\DataProvider;

class EventQueryBudgetTest extends GroupEventTestCase
{
    /**
     * A sub-admin may delete every comment, so each row draws its delete control; a plain member's draw none.
     *
     * @return iterable<string, array{string, GroupRole}>
     */
    public static function readers(): iterable
    {
        yield 'Classic' => ['classic_default', GroupRole::Member];
        yield 'Modern' => ['modern_default', GroupRole::Member];
        yield 'Classic, a sub-admin' => ['classic_default', GroupRole::SubAdmin];
        yield 'Modern, a sub-admin' => ['modern_default', GroupRole::SubAdmin];
    }

    /**
     * Each comment has an author of its own, so a lookup for each comment would grow with the page. They are
     * marked as examined for link cards: marking them on the first view is not a read. Three are enough to
     * show growth over one.
     */
    #[DataProvider('readers')]
    public function test_a_page_of_comments_costs_no_query_per_comment(string $surface, GroupRole $role): void
    {
        config(['openpne.surface_mode' => $surface]);
        $this->actingAs($this->joined($role));
        [$short, $long] = [$this->eventWithComments(1), $this->eventWithComments(3)];

        $forOne = $this->applicationQueryCounts(fn () => $this->get(route('group.events.show', $short))->assertOk());
        $forThree = $this->applicationQueryCounts(fn () => $this->get(route('group.events.show', $long))->assertOk());

        $grew = array_filter($forThree, fn (int $count, string $sql): bool => $count > ($forOne[$sql] ?? 0), ARRAY_FILTER_USE_BOTH);
        $this->assertSame([], $grew, 'queries that ran more often for 3 comments than for 1');
    }

    private function eventWithComments(int $count): GroupEvent
    {
        $event = $this->event();
        foreach (range(1, $count) as $number) {
            $this->comment($event, $this->joined(), ['number' => $number, 'link_card_synced_at' => now()]);
        }

        return $event;
    }
}
