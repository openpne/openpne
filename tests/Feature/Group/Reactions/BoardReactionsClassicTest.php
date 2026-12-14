<?php

namespace Tests\Feature\Group\Reactions;

use App\Features\Reactions\ReactionResponse;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

class BoardReactionsClassicTest extends BoardReactionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'classic_default']);
    }

    /** @return iterable<string, array{string}> */
    public static function boards(): iterable
    {
        yield 'topic' => ['topic'];
        yield 'event' => ['event'];
    }

    #[DataProvider('boards')]
    public function test_the_body_and_each_comment_carry_their_reactions_as_a_working_form_for_who_may_comment(string $board): void
    {
        $group = $this->group();
        $viewer = $this->joined($group);
        [$body, $reacted] = $this->thread($group, $board);
        $bare = $this->comment($body, 2);
        $this->insert($body, $viewer, $this->emoji(1));
        $this->insert($body, $this->joined($group), $this->emoji(0));
        $this->insert($reacted, $this->joined($group), $this->emoji(0));

        $page = $this->page($viewer, $body);

        $box = $this->box($page, $body);
        $this->assertSame([
            [$this->emoji(1), '1', 'true', $this->path($body).'/delete'],
            [$this->emoji(0), '1', 'false', $this->path($body)],
        ], $this->chips($box));
        $this->assertSame($this->path($body), $this->urlPath($box->getAttribute('data-reactions-list')));
        $this->assertSame('page', $box->querySelector('input[name="respond"]')?->getAttribute('value'));
        $this->assertSame([[$this->emoji(0), '1', 'false', $this->path($reacted)]], $this->chips($this->box($page, $reacted)));
        $this->assertSame($this->path($reacted), $this->urlPath($this->box($page, $reacted)->getAttribute('data-reactions-list')));
        // No chip yet, and still a way to add the first one.
        $this->assertSame([], $this->chips($this->box($page, $bare)));
        $this->assertNotNull($this->box($page, $bare)->querySelector('details.reactionAdd summary'));

        $html = $page->saveHtml();
        $this->assertSame(1, substr_count($html, 'js/classic-reactions.js'));
        $this->assertSame(1, substr_count($html, 'css/classic-reactions.css'));
    }

    #[DataProvider('boards')]
    public function test_a_reader_who_may_not_comment_sees_counts_and_nothing_to_press(string $board): void
    {
        $group = $this->group();
        [$body, $reacted] = $this->thread($group, $board);
        $bare = $this->comment($body, 2);
        $this->insert($reacted, $this->joined($group), $this->emoji(0));
        $reader = Member::factory()->create();
        $this->insert($reacted, $reader, $this->emoji(1));

        $page = $this->page($reader, $body);

        $box = $this->box($page, $reacted);
        $this->assertNull($box->querySelector('form'));
        $this->assertNull($box->getAttribute('data-reactions-list'));
        [$theirs, $mine] = iterator_to_array($box->querySelectorAll('.reactionChip'));
        $this->assertNull($theirs->getAttribute('tabindex'));
        $this->assertSame($this->emoji(0).' 1', trim($theirs->textContent));
        $this->assertSame(['reactionChip', 'reactionChip reactionChipMine'], [$theirs->getAttribute('class'), $mine->getAttribute('class')]);
        $this->assertNull($page->getElementById(ReactionResponse::anchor($body)));
        $this->assertNull($page->getElementById(ReactionResponse::anchor($bare)));
    }

    #[DataProvider('boards')]
    public function test_the_body_and_each_comment_name_the_friends_who_reacted_to_who_may_comment(string $board): void
    {
        $group = $this->group();
        $viewer = $this->joined($group);
        [$body, $reacted] = $this->thread($group, $board);
        $friend = $this->joined($group);
        $outsider = Member::factory()->create();
        foreach ([$viewer, $outsider] as $member) {
            DB::table('friendships')->insert([
                ['member_id' => $member->getKey(), 'friend_id' => $friend->getKey(), 'created_at' => now()],
                ['member_id' => $friend->getKey(), 'friend_id' => $member->getKey(), 'created_at' => now()],
            ]);
        }
        $this->insert($body, $friend, $this->emoji(0));
        $this->insert($reacted, $friend, $this->emoji(0));

        $page = $this->page($viewer, $body);
        $this->assertSame([$friend->name], $this->friendNames($this->box($page, $body)));
        $this->assertSame([$friend->name], $this->friendNames($this->box($page, $reacted)));

        // A reader who may not comment is offered no list of who reacted, so no line either.
        $this->assertNull($this->box($this->page($outsider, $body), $reacted)->querySelector('.reactionFriends'));
    }

    #[DataProvider('boards')]
    public function test_switched_off_the_page_draws_no_reactions_and_loads_no_script(string $board): void
    {
        $group = $this->group();
        $viewer = $this->joined($group);
        [$body, $reacted] = $this->thread($group, $board);
        $this->insert($reacted, $viewer, $this->emoji(0));
        $this->setSnsSetting(SnsSettingKey::FeatureReactionsEnabled, false);

        $html = $this->page($viewer, $body)->saveHtml();

        $this->assertStringNotContainsString('class="like"', $html);
        $this->assertStringNotContainsString('classic-reactions', $html);
    }

    /** @return array{GroupTopic|GroupEvent, GroupTopicComment|GroupEventComment} */
    private function thread(Group $group, string $board): array
    {
        $comment = $board === 'topic' ? $this->topicComment($group) : $this->eventComment($group);
        $comment->update(['number' => 1]);

        return [$board === 'topic' ? $comment->topic : $comment->event, $comment];
    }

    private function comment(GroupTopic|GroupEvent $body, int $number): GroupTopicComment|GroupEventComment
    {
        return $body instanceof GroupTopic
            ? GroupTopicComment::factory()->create(['group_topic_id' => $body->getKey(), 'number' => $number])
            : GroupEventComment::factory()->create(['group_event_id' => $body->getKey(), 'number' => $number]);
    }

    private function insert(GroupTopic|GroupEvent|GroupTopicComment|GroupEventComment $target, Member $member, string $emoji): void
    {
        DB::table('reactions')->insert([
            'reactable_type' => $target->getMorphClass(),
            'reactable_id' => $target->getKey(),
            'member_id' => $member->getKey(),
            'emoji' => $emoji,
            'created_at' => now(),
        ]);
    }

    private function page(Member $viewer, GroupTopic|GroupEvent $body): HTMLDocument
    {
        $url = $body instanceof GroupTopic ? route('group.topics.show', $body) : route('group.events.show', $body);
        $html = (string) $this->actingAs($viewer)->get($url)->assertOk()->getContent();

        return HTMLDocument::createFromString($html, LIBXML_NOERROR);
    }

    private function box(HTMLDocument $page, GroupTopic|GroupEvent|GroupTopicComment|GroupEventComment $item): Element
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
                $this->urlPath($button->getAttribute('formaction')),
            ];
        }

        return $chips;
    }

    private function urlPath(?string $url): string
    {
        return (string) parse_url((string) $url, PHP_URL_PATH);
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
