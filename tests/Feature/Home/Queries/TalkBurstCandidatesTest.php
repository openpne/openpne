<?php

declare(strict_types=1);

namespace Tests\Feature\Home\Queries;

use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Home\Data\HomeIssueWindow;
use App\Features\Home\Data\PlannedItem;
use App\Features\Home\Queries\TalkBurstCandidates;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\Feature;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TalkBurstCandidatesTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-08-27 06:00:00';

    private function window(): HomeIssueWindow
    {
        $end = CarbonImmutable::parse(self::NOW);

        return new HomeIssueWindow($end->subDay(), $end);
    }

    private function said(Group $group, ?Member $by, CarbonImmutable $at): GroupMessage
    {
        Carbon::setTestNow($at);

        try {
            return GroupMessage::factory()->create(['group_id' => $group->getKey(), 'member_id' => $by?->getKey()]);
        } finally {
            Carbon::setTestNow();
        }
    }

    private function reacted(GroupMessage $message, Member $by): void
    {
        DB::table('reactions')->insert([
            'reactable_type' => $message->getMorphClass(),
            'reactable_id' => $message->getKey(),
            'member_id' => $by->getKey(),
            'emoji' => "\u{1F44D}",
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  Collection<int, PlannedItem>  $items
     * @return list<int>
     */
    private function ids($items): array
    {
        return $items->map(fn (PlannedItem $item): int => $item->sourceId)->values()->all();
    }

    public function test_a_burst_is_scored_by_what_was_said_inside_the_window_and_dated_by_its_last_word(): void
    {
        $window = $this->window();
        $group = Group::factory()->create();
        $a = Member::factory()->create();
        $b = Member::factory()->create();
        $this->reacted($this->said($group, $a, $window->start), $b);
        $first = $this->said($group, $a, $window->start->addSecond());
        $this->said($group, $a, $window->end->subHours(2));
        $last = $this->said($group, $b, $window->end->subHour());
        $this->said($group, $b, $window->end->addSecond());
        $this->reacted($first, $b);
        $this->reacted($last, $a);
        $this->reacted($this->said($group, $b, $window->end->addMinute()), $a);

        $items = app(TalkBurstCandidates::class)($window, 10);

        $this->assertSame([$group->getKey()], $this->ids($items));
        $burst = $items->first();
        $this->assertSame(3 + 2 + 2, $burst?->score);
        $this->assertSame([
            'messages' => 3,
            'authors' => 2,
            'reactions' => 2,
            'since' => $window->start->toIso8601String(),
            'until' => $window->end->toIso8601String(),
        ], $burst?->stats);
        $this->assertTrue($window->end->subHour()->equalTo($burst?->createdAt));
    }

    public function test_a_withdrawn_author_is_nobody_and_a_members_only_talk_is_no_story(): void
    {
        $window = $this->window();
        $open = Group::factory()->create();
        $this->said($open, null, $window->end);
        $this->said($open, null, $window->end);
        $walled = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        $this->said($walled, Member::factory()->create(), $window->end);

        $items = app(TalkBurstCandidates::class)($window, 10);

        $this->assertSame([$open->getKey()], $this->ids($items));
        $this->assertSame(['messages' => 2, 'authors' => 0], array_intersect_key($items->first()?->stats ?? [], ['messages' => 0, 'authors' => 0]));
    }

    public function test_ranked_by_the_whole_score_then_by_the_last_word_and_cut_to_the_limit(): void
    {
        $window = $this->window();
        $member = Member::factory()->create();
        // Made in the wrong order on purpose: an id tiebreak alone would rank the earlier talk first.
        $quietLate = Group::factory()->create();
        $this->said($quietLate, $member, $window->end->subHour());
        $quietEarly = Group::factory()->create();
        $this->said($quietEarly, $member, $window->end->subHours(5));
        $wordy = Group::factory()->create();
        $this->said($wordy, $member, $window->end->subHours(8));
        // Reacted to as well, so each room's count has to be its own and not the site's.
        $this->reacted($this->said($wordy, $member, $window->end->subHours(7)), Member::factory()->create());
        $liked = Group::factory()->create();
        $once = $this->said($liked, $member, $window->end->subHours(9));
        foreach (Member::factory()->count(3)->create() as $reader) {
            $this->reacted($once, $reader);
        }

        $items = app(TalkBurstCandidates::class)($window, 3);

        $this->assertSame([$liked->getKey(), $wordy->getKey(), $quietLate->getKey()], $this->ids($items));
        $this->assertSame([3, 1, 0], $items->map(fn (PlannedItem $item): int => $item->stats['reactions'])->all());
    }

    public function test_messages_authors_and_reactions_each_count_toward_the_score(): void
    {
        $window = $this->window();
        $member = Member::factory()->create();
        // Scored 6, 5, 4 and 3; leaving any one of the three out of the sum reorders them.
        $talkative = Group::factory()->create();
        foreach ([10, 9, 8, 7, 6] as $hoursAgo) {
            $this->said($talkative, $member, $window->end->subHours($hoursAgo));
        }
        $reacted = Group::factory()->create();
        $once = $this->said($reacted, $member, $window->end->subHours(5));
        foreach (Member::factory()->count(3)->create() as $reader) {
            $this->reacted($once, $reader);
        }
        $pair = Group::factory()->create();
        $this->said($pair, Member::factory()->create(), $window->end->subHours(4));
        $this->said($pair, Member::factory()->create(), $window->end->subHours(3));
        $alone = Group::factory()->create();
        $this->said($alone, $member, $window->end->subHours(2));
        $this->said($alone, $member, $window->end->subHour());

        $items = app(TalkBurstCandidates::class)($window, 10);

        $this->assertSame([$talkative->getKey(), $reacted->getKey(), $pair->getKey(), $alone->getKey()], $this->ids($items));
    }

    public function test_reactions_score_nothing_while_the_unit_is_off(): void
    {
        $window = $this->window();
        $member = Member::factory()->create();
        // On, the reacted room's 1 + 1 + 3 outranks the pair's 2 + 2; off, the pair leads.
        $reacted = Group::factory()->create();
        $once = $this->said($reacted, $member, $window->end->subHours(5));
        foreach (Member::factory()->count(3)->create() as $reader) {
            $this->reacted($once, $reader);
        }
        $pair = Group::factory()->create();
        $this->said($pair, Member::factory()->create(), $window->end->subHours(6));
        $this->said($pair, Member::factory()->create(), $window->end->subHours(6));
        $this->assertSame([$reacted->getKey(), $pair->getKey()], $this->ids(app(TalkBurstCandidates::class)($window, 10)));

        $this->setSnsSetting(Feature::Reactions->settingKey(), false);
        $items = app(TalkBurstCandidates::class)($window, 10);

        $this->assertSame([$pair->getKey(), $reacted->getKey()], $this->ids($items));
        $this->assertSame(0, $items->firstWhere('sourceId', $reacted->getKey())->stats['reactions']);
    }
}
