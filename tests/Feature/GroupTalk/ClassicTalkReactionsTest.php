<?php

namespace Tests\Feature\GroupTalk;

use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Reactions\ReactionResponse;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;

class ClassicTalkReactionsTest extends TalkReactionTestCase
{
    private const FETCH = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'classic_default']);
    }

    public function test_a_member_presses_on_every_message_and_the_page_loads_the_script_once(): void
    {
        // Another room first, so the message ids are not the group's.
        $elsewhere = $this->group();
        $this->message($elsewhere);
        $this->message($elsewhere);
        $group = $this->group();
        $member = $this->memberOf($group);
        $reacted = $this->message($group);
        $bare = $this->message($group);
        $this->reactAs($reacted, $member, $this->emoji(1));
        $this->reactAs($reacted, $this->memberOf($group), $this->emoji(0));

        $html = (string) $this->actingAs($member)->get(route('group.talk.show', $group))->assertOk()->getContent();
        $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);

        $box = $this->box($page, $reacted);
        // Where OpenPNE 3's patch put div.like, so a site's CSS for it still matches.
        $this->assertSame('timeline-post-control', $box->parentElement->getAttribute('class'));
        $base = "/groups/{$group->getKey()}/talk/messages/{$reacted->getKey()}/reactions";
        $this->assertSame([
            [$this->emoji(1), '1', 'true', "{$base}/delete"],
            [$this->emoji(0), '1', 'false', $base],
        ], $this->chips($box));
        $this->assertSame($base, (string) parse_url((string) $box->getAttribute('data-reactions-list'), PHP_URL_PATH));
        $this->assertSame([], $this->chips($this->box($page, $bare)));
        $this->assertNotNull($this->box($page, $bare)->querySelector('details.reactionAdd summary'));
        $this->assertSame(1, substr_count($html, 'js/classic-reactions.js'));
    }

    public function test_a_reader_who_may_not_post_sees_counts_without_a_button_and_may_ask_who(): void
    {
        $group = $this->group(TopicReadAccess::Everyone);
        $message = $this->message($group);
        $this->reactAs($message, $this->memberOf($group), $this->emoji(0));
        $bare = $this->message($group);
        $outsider = Member::factory()->create();
        // Reacted while a member, then left: the chip is still theirs.
        $this->reactAs($message, $outsider, $this->emoji(1));

        $page = HTMLDocument::createFromString((string) $this->actingAs($outsider)->get(route('group.talk.show', $group))->assertOk()->getContent(), LIBXML_NOERROR);

        $box = $this->box($page, $message);
        $this->assertNull($box->querySelector('form'));
        [$theirs, $mine] = iterator_to_array($box->querySelectorAll('.reactionChip'));
        $this->assertSame([$this->emoji(0), '0'], [$theirs->getAttribute('data-emoji'), $theirs->getAttribute('tabindex')]);
        $this->assertSame(['reactionChip', 'reactionChip reactionChipMine'], [$theirs->getAttribute('class'), $mine->getAttribute('class')]);
        $this->assertSame("/groups/{$group->getKey()}/talk/messages/{$message->getKey()}/reactions", (string) parse_url((string) $box->getAttribute('data-reactions-list'), PHP_URL_PATH));
        // Nothing to count and nothing to press: no box at all.
        $this->assertNull($page->getElementById(ReactionResponse::anchor($bare)));
    }

    public function test_the_rows_fragment_carries_the_boxes(): void
    {
        $group = $this->group();
        $member = $this->memberOf($group);
        $message = $this->message($group);
        $this->reactAs($message, $member, $this->emoji(0));

        $html = (string) $this->actingAs($member)->withHeaders(self::FETCH)->get(route('group.talk.rows', $group))->assertOk()->getContent();
        $rows = HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR);

        $this->assertSame('true', $this->chips($this->box($rows, $message))[0][2]);
        $this->assertStringNotContainsString('classic-reactions.js', $html);
    }

    public function test_the_page_and_the_rows_fragment_name_the_friends_who_reacted(): void
    {
        $group = $this->group();
        $viewer = $this->memberOf($group);
        $friend = $this->memberOf($group);
        DB::table('friendships')->insert([
            ['member_id' => $viewer->getKey(), 'friend_id' => $friend->getKey(), 'created_at' => now()],
            ['member_id' => $friend->getKey(), 'friend_id' => $viewer->getKey(), 'created_at' => now()],
        ]);
        $message = $this->message($group);
        $this->reactAs($message, $friend, $this->emoji(0));

        $page = HTMLDocument::createFromString((string) $this->actingAs($viewer)->get(route('group.talk.show', $group))->assertOk()->getContent(), LIBXML_NOERROR);
        $this->assertSame([$friend->name], $this->friendNames($this->box($page, $message)));

        $html = (string) $this->actingAs($viewer)->withHeaders(self::FETCH)->get(route('group.talk.rows', $group))->assertOk()->getContent();
        $rows = HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR);
        $this->assertSame([$friend->name], $this->friendNames($this->box($rows, $message)));
    }

    public function test_the_page_reads_its_reactions_in_one_query(): void
    {
        $group = $this->group();
        $member = $this->memberOf($group);
        foreach (range(1, 5) as $i) {
            $this->reactAs($this->message($group), $member, $this->emoji(0));
        }

        $counts = $this->actingAs($member)->applicationQueryCounts(fn () => $this->get(route('group.talk.show', $group))->assertOk());

        $reads = array_filter($counts, fn (string $sql): bool => str_contains($sql, '"reactions"') || str_contains($sql, '`reactions`'), ARRAY_FILTER_USE_KEY);
        // The chips and the friends' names, each read once for the whole page.
        $this->assertSame([1, 1], array_values($reads));
    }

    public function test_switched_off_neither_the_page_nor_the_rows_draw_a_box(): void
    {
        $group = $this->group();
        $member = $this->memberOf($group);
        $this->reactAs($this->message($group), $member, $this->emoji(0));
        $this->setSnsSetting(SnsSettingKey::FeatureReactionsEnabled, false);

        foreach ([[route('group.talk.show', $group), []], [route('group.talk.rows', $group), self::FETCH]] as [$url, $headers]) {
            $html = (string) $this->actingAs($member)->withHeaders($headers)->get($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('class="like"', $html, $url);
            $this->assertStringNotContainsString('classic-reactions', $html, $url);
        }
    }

    private function reactAs(GroupMessage $message, Member $member, string $emoji): void
    {
        DB::table('reactions')->insert([
            'reactable_type' => $message->getMorphClass(),
            'reactable_id' => $message->getKey(),
            'member_id' => $member->getKey(),
            'emoji' => $emoji,
            'created_at' => now(),
        ]);
    }

    private function box(HTMLDocument $page, GroupMessage $item): Element
    {
        $box = $page->getElementById(ReactionResponse::anchor($item));
        $this->assertNotNull($box, 'no reactions box for '.ReactionResponse::anchor($item));

        return $box;
    }

    /** @return list<array{string, string, string, string}> emoji, count, pressed, target */
    private function chips(Element $box): array
    {
        $chips = [];
        foreach ($box->querySelectorAll('.reactionChips button') as $button) {
            $chips[] = [
                $button->getAttribute('value'),
                $button->querySelector('.reactionCount')->textContent,
                $button->getAttribute('aria-pressed'),
                (string) parse_url((string) $button->getAttribute('formaction'), PHP_URL_PATH),
            ];
        }

        return $chips;
    }

    /** @return list<string> the names the friends' line links, in order */
    private function friendNames(Element $box): array
    {
        $names = [];
        foreach ($box->querySelectorAll('.reactionFriends a') as $link) {
            $names[] = $link->textContent;
        }

        return $names;
    }
}
