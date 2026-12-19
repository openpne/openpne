<?php

namespace Tests\Feature\Profile;

use App\Files\ImageLadder;
use App\Models\Diary;
use App\Models\DiaryImage;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Models\MemberCover;
use App\Models\MemberImage;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Models\TimelinePost;
use App\Models\TimelinePostImage;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Viewer and owner are different members here, so this exercises the clearance matrix the home slice
 * cannot.
 */
class MemberPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'modern_default']);
    }

    /** The bidirectional mirror `friendships` is read through, both rows. */
    private function makeFriends(Member $a, Member $b, ?string $at = null): void
    {
        $when = ['created_at' => $at ?? now()];

        DB::table('friendships')->insert([
            ['member_id' => $a->getKey(), 'friend_id' => $b->getKey(), ...$when],
            ['member_id' => $b->getKey(), 'friend_id' => $a->getKey(), ...$when],
        ]);
    }

    private function block(Member $blocker, Member $blocked): void
    {
        DB::table('member_blocks')->insert(['blocker_id' => $blocker->getKey(), 'blocked_id' => $blocked->getKey(), 'created_at' => now()]);
    }

    private function diary(Member $owner, string $at, int $images = 0, Visibility $visibility = Visibility::Members, string $title = 'a-title'): Diary
    {
        $diary = Diary::factory()->create([
            'member_id' => $owner->getKey(),
            'title' => $title,
            'visibility' => $visibility,
            'created_at' => Carbon::parse($at),
            'updated_at' => Carbon::parse($at),
        ]);

        for ($number = 1; $number <= $images; $number++) {
            DiaryImage::factory()->create(['diary_id' => $diary->getKey(), 'number' => $number]);
        }

        return $diary;
    }

    private function timelinePost(Member $owner, string $at, int $images = 0, Visibility $visibility = Visibility::Members): TimelinePost
    {
        $post = TimelinePost::factory()->create([
            'member_id' => $owner->getKey(),
            'visibility' => $visibility,
            'created_at' => Carbon::parse($at),
            'updated_at' => Carbon::parse($at),
        ]);

        for ($number = 1; $number <= $images; $number++) {
            TimelinePostImage::factory()->create(['timeline_post_id' => $post->getKey(), 'number' => $number]);
        }

        return $post;
    }

    /**
     * The `aggregate` alias is Laravel's `->count()` reading, and the quoting is the driver's, hence
     * the pattern. It tells those counts apart from a `withCount` subquery, which is aliased
     * `*_count` and rides inside a select the page does want.
     *
     * @return list<array{query: string}>
     */
    private function countQueries(): array
    {
        return array_values(array_filter(
            DB::getQueryLog(),
            fn (array $q): bool => preg_match('/count\(\*\) as .?aggregate/', $q['query']) === 1
                && (str_contains($q['query'], 'diaries')
                    || str_contains($q['query'], 'timeline_posts')
                    || str_contains($q['query'], 'friendships')
                    || str_contains($q['query'], 'groups')),
        ));
    }

    public function test_a_member_gets_the_page_without_a_count_of_the_owners_rows_being_run(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();

        DB::enableQueryLog();
        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('member/show')
                ->has('fields')
                ->has('groups')
                ->has('friends')
                ->has('recentPhotos')
                ->has('recentDiaries')
                ->where('profile.id', $owner->getKey())
                ->where('profile.name', $owner->name)
                ->where('profile.isAi', false)
                ->where('profile.isSelf', false)
                ->where('profile.friendStatus', 'none')
                ->missing('digest')
                ->missing('profile.stats')
            );
        $counts = $this->countQueries();
        DB::disableQueryLog();

        $this->assertSame([], $counts, 'a count of the owner\'s rows ran for a page that shows none');
    }

    public function test_the_header_carries_the_avatar_and_header_image_rungs(): void
    {
        $owner = Member::factory()->create();
        MemberImage::factory()->create(['member_id' => $owner->getKey()]);
        $viewer = Member::factory()->create();

        MemberCover::factory()->create(['member_id' => $owner->getKey()]);
        $file = $owner->fresh()->avatar->file;
        $cover = $owner->fresh()->cover->file;

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('profile.avatarUrl', $file->thumbnailUrl(180, 180, square: true))
                ->where('profile.avatarUrlLarge', $file->thumbnailUrl(320, 320, square: true))
                ->where('profile.coverUrl', $cover->thumbnailUrl(750, 250, square: true, outputFormat: ImageLadder::variantFormat()))
                ->where('profile.coverUrlLarge', $cover->thumbnailUrl(1500, 500, square: true, outputFormat: ImageLadder::variantFormat()))
            );
    }

    public function test_the_owners_own_page_offers_the_self_entries_instead_of_a_relationship(): void
    {
        $owner = Member::factory()->create();

        $this->actingAs($owner)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('member/show')
                ->where('profile.isSelf', true)
                ->where('profile.friendStatus', null)
            );
    }

    /** The owner has every kind of row the member page lists at the widest audience it can take, and one field kept to members. */
    public function test_a_guest_gets_the_heading_and_the_fields_alone(): void
    {
        $this->setSnsSetting(SnsSettingKey::TimelineAllowWebPublic, true);
        $owner = Member::factory()->create(['name' => 'Public Owner', 'profile_visibility' => Visibility::Open]);
        $profile = Profile::factory()->create(['is_edit_public_flag' => true, 'is_public_web' => true]);
        MemberProfile::factory()->create([
            'member_id' => $owner->getKey(),
            'profile_id' => $profile->getKey(),
            'value' => 'a-web-public-field',
            'visibility' => Visibility::Open,
        ]);
        MemberProfile::factory()->create([
            'member_id' => $owner->getKey(),
            'profile_id' => Profile::factory()->create(['is_edit_public_flag' => true])->getKey(),
            'value' => 'a-members-only-field',
            'visibility' => Visibility::Members,
        ]);
        $this->diary($owner, '2026-08-02 10:00:00', images: 1, visibility: Visibility::Open, title: 'a-web-public-entry');
        $this->timelinePost($owner, '2026-08-03 10:00:00', images: 1, visibility: Visibility::Open);
        $friend = Member::factory()->create(['name' => 'A Friend Of The Owner']);
        $this->makeFriends($owner, $friend);
        $group = Group::factory()->create(['name' => 'A Group Of The Owner']);
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $owner->getKey()]);

        $this->get("/member/{$owner->getKey()}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('member/show')
                ->where('profile.name', 'Public Owner')
                ->where('profile.isSelf', false)
                ->where('profile.friendStatus', null)
                ->has('fields', 1)
                ->where('fields.0.value', 'a-web-public-field')
                ->where('groups', [])
                ->where('friends', [])
                ->where('recentPhotos', [])
                ->where('recentDiaries', [])
            )
            ->assertSee('a-web-public-field')
            ->assertDontSee('a-members-only-field')
            ->assertDontSee('a-web-public-entry')
            ->assertDontSee('A Friend Of The Owner')
            ->assertDontSee('A Group Of The Owner');

        // The fixture is one a member does see, or the emptiness above would prove nothing.
        $this->actingAs(Member::factory()->create())->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('fields', 2)
                ->has('groups', 1)
                ->has('friends', 1)
                ->has('recentPhotos', 2)
                ->has('recentDiaries', 1));
    }

    public function test_the_owners_block_still_denies_the_whole_page(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $this->block($owner, $viewer);

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")->assertNotFound();
    }

    public function test_a_viewer_who_blocks_the_owner_gets_the_page_with_no_relationship_entry(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $this->block($viewer, $owner);

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('member/show')
                ->where('profile.friendStatus', null)
            );
    }

    public function test_a_friends_only_diary_reaches_a_friend_and_not_a_stranger(): void
    {
        $owner = Member::factory()->create();
        $friend = Member::factory()->create();
        $stranger = Member::factory()->create();
        $this->makeFriends($owner, $friend);
        $this->diary($owner, '2026-08-16 10:00:00', images: 1, visibility: Visibility::Friends, title: 'friends-only-entry');

        $this->actingAs($friend)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('recentDiaries', 1)
                ->where('recentDiaries.0.title', 'friends-only-entry')
                ->has('recentPhotos', 1)
            );

        $this->actingAs($stranger)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('recentDiaries', [])
                ->where('recentPhotos', [])
            )
            ->assertDontSee('friends-only-entry');
    }

    public function test_a_self_only_diary_reaches_nobody_but_its_author(): void
    {
        $owner = Member::factory()->create();
        $friend = Member::factory()->create();
        $this->makeFriends($owner, $friend);
        $this->diary($owner, '2026-08-16 10:00:00', images: 1, visibility: Visibility::Private, title: 'self-only-entry');

        $this->actingAs($friend)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('recentDiaries', [])
                ->where('recentPhotos', [])
            )
            ->assertDontSee('self-only-entry');

        $this->actingAs($owner)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('recentDiaries', 1)
                ->where('recentDiaries.0.title', 'self-only-entry')
                ->has('recentPhotos', 1)
            );
    }

    public function test_a_timeline_post_above_the_viewers_clearance_leaves_no_picture_behind(): void
    {
        $owner = Member::factory()->create();
        $friend = Member::factory()->create();
        $stranger = Member::factory()->create();
        $this->makeFriends($owner, $friend);
        $open = $this->timelinePost($owner, '2026-08-16 09:00:00', images: 1);
        $restricted = $this->timelinePost($owner, '2026-08-16 10:00:00', images: 1, visibility: Visibility::Friends);

        $this->actingAs($friend)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('recentPhotos', 2)
                ->where('recentPhotos.0.href', "/timeline/{$restricted->getKey()}")
                ->where('recentPhotos.1.href', "/timeline/{$open->getKey()}")
            );

        $this->actingAs($stranger)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('recentPhotos', 1)
                ->where('recentPhotos.0.href', "/timeline/{$open->getKey()}")
            );
    }

    public function test_the_groups_and_people_are_the_owners_not_the_viewers(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $ownersFriend = Member::factory()->create();
        $this->makeFriends($owner, $ownersFriend);

        $ownersGroup = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $ownersGroup->getKey(), 'member_id' => $owner->getKey()]);
        // The viewer's own group and own friend: neither belongs on a page about somebody else.
        $viewersGroup = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $viewersGroup->getKey(), 'member_id' => $viewer->getKey()]);
        $this->makeFriends($viewer, Member::factory()->create());

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('groups', 1)
                ->where('groups.0.id', $ownersGroup->getKey())
                ->where('groups.0.name', $ownersGroup->name)
                ->where('groups.0.href', "/groups/{$ownersGroup->getKey()}")
                ->has('friends', 1)
                ->where('friends.0.id', $ownersFriend->getKey())
                ->where('friends.0.name', $ownersFriend->name)
                ->where('friends.0.isAi', false)
                ->where('friends.0.href', "/member/{$ownersFriend->getKey()}")
            );
    }

    public function test_the_faces_are_the_owners_nine_newest_friendships(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        // Dates scattered across the order the members were created, so the expected row is neither the
        // members ascending nor descending: only the friendship's own timestamp produces it.
        $friends = [];

        foreach ([5, 11, 3, 8, 1, 9, 6, 2, 10, 4, 7] as $day) {
            $friend = Member::factory()->create();
            $this->makeFriends($owner, $friend, sprintf('2026-08-%02d 10:00:00', $day));
            $friends[] = $friend;
        }

        $expected = array_map(fn (int $made): int => $friends[$made]->getKey(), [1, 8, 5, 3, 10, 6, 0, 9, 2]);

        $page = $this->actingAs($viewer)->get("/member/{$owner->getKey()}")->viewData('page');

        $this->assertSame($expected, array_column($page['props']['friends'], 'id'));
    }

    public function test_the_group_unit_off_empties_its_section_without_reading_it(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $group = Group::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $owner->getKey()]);

        $this->setSnsSetting(SnsSettingKey::FeatureGroupEnabled, false);

        DB::enableQueryLog();
        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('groups', []));
        $groupQueries = array_filter(
            DB::getQueryLog(),
            fn (array $q): bool => str_contains($q['query'], 'groups') || str_contains($q['query'], 'group_members'),
        );
        DB::disableQueryLog();

        $this->assertSame([], $groupQueries, 'a switched-off unit still read its table');
    }

    public function test_the_friend_unit_off_empties_its_section_and_the_relationship(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $friend = Member::factory()->create();
        $this->makeFriends($owner, $friend);

        $this->setSnsSetting(SnsSettingKey::FeatureFriendEnabled, false);

        DB::enableQueryLog();
        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('friends', [])
                ->where('profile.friendStatus', null)
                ->where('enabledFeatures.friend', false)
            );
        // The pair probes stay (the page's one warm and the `exists` fallbacks): a friends-only diary
        // is friends-only whatever the section is doing.
        $friendQueries = array_filter(
            DB::getQueryLog(),
            fn (array $q): bool => str_contains($q['query'], 'friendships')
                && ! str_contains($q['query'], 'select exists(')
                && preg_match('/^select (["`])friend_id\1 from \1friendships\1 where \1member_id\1 = \? and \1friend_id\1 in \(/', $q['query']) !== 1,
        );
        DB::disableQueryLog();

        $this->assertSame([], $friendQueries, 'a switched-off unit still listed its rows');
    }

    public function test_the_diary_unit_off_empties_its_half_without_reading_it(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $this->diary($owner, '2026-08-16 10:00:00', images: 1);
        $post = $this->timelinePost($owner, '2026-08-16 09:00:00', images: 1);

        $this->setSnsSetting(SnsSettingKey::FeatureDiaryEnabled, false);

        DB::enableQueryLog();
        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('recentDiaries', [])
                ->has('recentPhotos', 1)
                ->where('recentPhotos.0.source', 'timeline')
                ->where('recentPhotos.0.href', "/timeline/{$post->getKey()}")
            );
        $diaryQueries = array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'diaries'));
        DB::disableQueryLog();

        $this->assertSame([], $diaryQueries, 'a switched-off unit still read its table');
    }

    public function test_the_timeline_unit_off_empties_its_half_without_reading_it(): void
    {
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();
        $diary = $this->diary($owner, '2026-08-16 09:00:00', images: 1);
        $this->timelinePost($owner, '2026-08-16 10:00:00', images: 1);

        $this->setSnsSetting(SnsSettingKey::FeatureTimelineEnabled, false);

        DB::enableQueryLog();
        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('recentPhotos', 1)
                ->where('recentPhotos.0.source', 'diary')
                ->where('recentPhotos.0.href', "/diary/{$diary->getKey()}")
            );
        $postQueries = array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'timeline_posts'));
        DB::disableQueryLog();

        $this->assertSame([], $postQueries, 'a switched-off unit still read its table');
    }

    public function test_the_message_unit_off_reaches_the_client_as_a_switched_off_unit(): void
    {
        // The action row reads the shared unit map: there is no per-page prop for it to disagree with.
        $owner = Member::factory()->create();
        $viewer = Member::factory()->create();

        $this->setSnsSetting(SnsSettingKey::FeatureDirectMessageEnabled, false);

        $this->actingAs($viewer)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('member/show')
                ->where('enabledFeatures.directMessage', false)
            );
    }

    public function test_photos_mix_the_two_sources_newest_parent_first(): void
    {
        $owner = Member::factory()->create();
        $friend = Member::factory()->create();
        $this->makeFriends($owner, $friend);
        $oldest = $this->diary($owner, '2026-08-16 10:00:00', images: 1, visibility: Visibility::Friends);
        $middle = $this->timelinePost($owner, '2026-08-16 10:00:05', images: 1);
        // Same second as each other, so only the parent id can separate them — and the later row
        // (higher id) is the newer post.
        $tied = $this->diary($owner, '2026-08-16 10:00:10', images: 1);
        $newest = $this->diary($owner, '2026-08-16 10:00:10', images: 1);

        $this->actingAs($friend)->get("/member/{$owner->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('recentPhotos', 4)
                ->where('recentPhotos.0.href', "/diary/{$newest->getKey()}")
                ->where('recentPhotos.1.href', "/diary/{$tied->getKey()}")
                ->where('recentPhotos.2.href', "/timeline/{$middle->getKey()}")
                ->where('recentPhotos.3.href', "/diary/{$oldest->getKey()}")
            );
    }

    public function test_the_grid_caps_at_eight_without_disturbing_the_order(): void
    {
        $owner = Member::factory()->create();
        $friend = Member::factory()->create();
        $this->makeFriends($owner, $friend);
        // Four pictures on the newest post, then eight older ones with a picture each: twelve in all,
        // so the cap has to cut somewhere and must cut the oldest.
        $rich = $this->diary($owner, '2026-08-16 10:10:00', images: 4);
        $posts = [];
        foreach (range(1, 8) as $minute) {
            $posts[$minute] = $this->timelinePost($owner, "2026-08-16 10:0{$minute}:00", images: 1);
        }

        $expected = [
            // The rich parent's own pictures keep the order their author arranged them in.
            ...array_fill(0, 4, "/diary/{$rich->getKey()}"),
            ...array_map(fn (int $minute): string => "/timeline/{$posts[$minute]->getKey()}", [8, 7, 6, 5]),
        ];

        $this->actingAs($friend)->get("/member/{$owner->getKey()}")
            ->assertInertia(function (AssertableInertia $page) use ($expected) {
                $page->has('recentPhotos', 8);
                foreach ($expected as $i => $href) {
                    $page->where("recentPhotos.{$i}.href", $href);
                }

                return $page;
            });
    }
}
