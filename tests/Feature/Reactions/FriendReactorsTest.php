<?php

namespace Tests\Feature\Reactions;

use App\Features\Reactions\Queries\FriendReactors;
use App\Features\Reactions\Queries\Reactors;
use App\Features\Reactions\ReactionResponse;
use App\Features\Reactions\ReactionVocabulary;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Dom\HTMLDocument;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ShapesAudience;
use Tests\TestCase;

class FriendReactorsTest extends TestCase
{
    use RefreshDatabase;
    use ShapesAudience;

    private int $tick = 0;

    public function test_the_reactor_list_puts_the_viewers_friends_first_and_the_rest_in_the_order_they_reacted(): void
    {
        $viewer = Member::factory()->create();
        $diary = $this->diary();
        [$early, $friend, $late, $otherFriend] = Member::factory()->count(4)->create()->all();
        $this->befriend($viewer, $friend);
        $this->befriend($viewer, $otherFriend);
        foreach ([$early, $friend, $late, $otherFriend] as $member) {
            $this->react($diary, $member);
        }

        $this->assertSame(
            [$friend->getKey(), $otherFriend->getKey(), $early->getKey(), $late->getKey()],
            $this->listed($viewer, $diary),
        );
    }

    public function test_the_cap_keeps_a_friend_who_reacted_last(): void
    {
        $viewer = Member::factory()->create();
        $diary = $this->diary();
        $others = Member::factory()->count(Reactors::PER_EMOJI)->create();
        foreach ($others as $member) {
            $this->react($diary, $member);
        }
        $friend = Member::factory()->create();
        $this->befriend($viewer, $friend);
        $this->react($diary, $friend);

        $listed = $this->listed($viewer, $diary);

        $this->assertCount(Reactors::PER_EMOJI, $listed);
        $this->assertSame($friend->getKey(), $listed[0]);
    }

    public function test_with_the_friend_unit_off_the_list_is_in_the_order_they_reacted(): void
    {
        $viewer = Member::factory()->create();
        $diary = $this->diary();
        $stranger = Member::factory()->create();
        $friend = Member::factory()->create();
        $this->befriend($viewer, $friend);
        $this->react($diary, $stranger);
        $this->react($diary, $friend);
        $this->setSnsSetting(SnsSettingKey::FeatureFriendEnabled, false);

        $this->assertSame([$stranger->getKey(), $friend->getKey()], $this->listed($viewer, $diary));
        $this->assertSame([], app(FriendReactors::class)($viewer, Diary::class, [(int) $diary->getKey()]));
    }

    public function test_the_line_names_the_five_latest_friends_once_each_newest_first_and_nobody_else(): void
    {
        $viewer = Member::factory()->create();
        $diary = $this->diary();
        $friends = Member::factory()->count(FriendReactors::PER_ITEM + 1)->create();
        $this->react($diary, Member::factory()->create());
        foreach ($friends as $friend) {
            $this->befriend($viewer, $friend);
            $this->react($diary, $friend);
        }
        // A second emoji from the first friend is still one name, placed by that friend's latest reaction.
        $this->react($diary, $friends[0], ReactionVocabulary::all()[1]);
        // A stranger reacting latest takes no place among the five.
        $this->react($diary, Member::factory()->create());

        $line = app(FriendReactors::class)->of($viewer, $diary);

        $expected = [$friends[0], $friends[5], $friends[4], $friends[3], $friends[2]];
        $this->assertSame(
            array_map(fn (Member $friend): array => ['id' => $friend->getKey(), 'name' => $friend->name], $expected),
            $line,
        );
    }

    public function test_the_classic_entry_and_comments_draw_the_line_with_profile_links(): void
    {
        $viewer = Member::factory()->create(['name' => 'Viewer']);
        $diary = $this->diary();
        $comment = DiaryComment::factory()->for($diary)->create(['number' => 1]);
        $bare = DiaryComment::factory()->for($diary)->create(['number' => 2]);
        $rin = Member::factory()->create(['name' => 'Rin']);
        $aoi = Member::factory()->create(['name' => 'Aoi']);
        $stranger = Member::factory()->create(['name' => 'Stranger']);
        $this->befriend($viewer, $rin);
        $this->befriend($viewer, $aoi);
        $this->react($diary, $stranger);
        $this->react($diary, $rin);
        $this->react($diary, $aoi);
        $this->react($diary, $viewer);
        $this->react($comment, $rin);
        $this->react($bare, $stranger);

        $page = HTMLDocument::createFromString((string) $this->actingAs($viewer)->get("/diary/{$diary->getKey()}")->assertOk()->getContent(), LIBXML_NOERROR);

        $line = $page->getElementById(ReactionResponse::anchor($diary))->querySelector('.reactionFriends');
        $this->assertSame(str_replace(':names', 'Aoi, Rin', __(':names reacted')), trim($line->textContent));
        $links = [];
        foreach ($line->querySelectorAll('a') as $link) {
            $links[] = parse_url((string) $link->getAttribute('href'), PHP_URL_PATH);
        }
        $this->assertSame(["/member/{$aoi->getKey()}", "/member/{$rin->getKey()}"], $links);
        $this->assertSame(str_replace(':names', 'Rin', __(':names reacted')), trim((string) $page->getElementById(ReactionResponse::anchor($comment))->querySelector('.reactionFriends')?->textContent));
        $this->assertNull($page->getElementById(ReactionResponse::anchor($bare))->querySelector('.reactionFriends'));
    }

    public function test_the_timeline_reads_the_names_for_every_row_in_one_query(): void
    {
        $viewer = Member::factory()->create();
        $friend = Member::factory()->create(['name' => 'Rin']);
        $this->befriend($viewer, $friend);
        $posts = [];
        foreach (range(1, 5) as $i) {
            $post = TimelinePost::factory()->create(['member_id' => $viewer->getKey()]);
            $reply = TimelinePost::factory()->replyTo($post)->create();
            $this->react($post, $friend);
            $this->react($reply, $friend);
            $posts[] = $post;
            $posts[] = $reply;
        }

        $html = '';
        $counts = $this->actingAs($viewer)->applicationQueryCounts(function () use (&$html): void {
            $html = (string) $this->get(route('timeline.index'))->assertOk()->getContent();
        });

        $friendReads = array_filter($counts, fn (string $sql): bool => str_contains($sql, 'friendships') && (str_contains($sql, '"reactions"') || str_contains($sql, '`reactions`')), ARRAY_FILTER_USE_KEY);
        $this->assertSame([1], array_values($friendReads));
        $page = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        foreach ($posts as $post) {
            $this->assertSame(
                str_replace(':names', 'Rin', __(':names reacted')),
                trim((string) $page->getElementById(ReactionResponse::anchor($post))?->querySelector('.reactionFriends')?->textContent),
            );
        }
    }

    public function test_an_ai_account_has_no_friends_lens(): void
    {
        $owner = Member::factory()->create();
        $ai = Member::factory()->aiAccount($owner)->create();

        $this->assertNull(FriendReactors::lensOf(null));
        $this->assertNull(FriendReactors::lensOf($ai));
        $this->assertSame((int) $owner->getKey(), FriendReactors::lensOf($owner));
    }

    private function diary(): Diary
    {
        return Diary::factory()->create(['visibility' => Visibility::Members]);
    }

    private function react(Model $target, Member $member, ?string $emoji = null): void
    {
        // A second apart, so the order they reacted in is never a tie.
        DB::table('reactions')->insert([
            'reactable_type' => $target->getMorphClass(),
            'reactable_id' => $target->getKey(),
            'member_id' => $member->getKey(),
            'emoji' => $emoji ?? ReactionVocabulary::all()[0],
            'created_at' => now()->addSeconds($this->tick++),
        ]);
    }

    /** @return list<int> */
    private function listed(Member $viewer, Diary $diary): array
    {
        return array_column($this->actingAs($viewer)->getJson("/diary/{$diary->getKey()}/reactions")->assertOk()->json('groups.0.members'), 'id');
    }
}
