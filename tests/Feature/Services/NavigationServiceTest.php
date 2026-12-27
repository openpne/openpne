<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\Member;
use App\Models\Navigation;
use App\Services\NavigationService;
use App\Services\TermService;
use App\Support\Feature;
use Database\Seeders\NavigationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NavigationServiceTest extends TestCase
{
    use RefreshDatabase;

    private function makeNav(string $type, string $uri, ?string $sourceUri, array $captions, int $sort = 0): Navigation
    {
        $nav = Navigation::create(['type' => $type, 'uri' => $uri, 'source_uri' => $sourceUri, 'sort_order' => $sort]);
        foreach ($captions as $lang => $caption) {
            $nav->setTranslation($lang, $caption);
        }
        app(NavigationService::class)->clearCache();

        return $nav;
    }

    public function test_resolves_caption_terms_and_derives_dom_id_from_source_uri(): void
    {
        $this->makeNav('default', '/friend/list', '@friend_list', ['ja_JP' => '%my_friend%', 'en' => 'My Friends']);

        $items = app(NavigationService::class)->visibleEntries('default', 'ja');

        $this->assertCount(1, $items);
        $this->assertSame('default__friend_list', $items[0]['domId']);
        $this->assertSame(url('/friend/list'), $items[0]['href']);
        $this->assertSame('マイフレンド', $items[0]['label']); // %my_friend% resolved via TermService
        $this->assertFalse($items[0]['isPostLogout']);
    }

    public function test_threads_subject_id_into_placeholder_or_query(): void
    {
        $this->makeNav('friend', '/member/:id', '@member_profile', ['en' => 'Home'], 0);
        $this->makeNav('friend', '/friend/list', '@friend_list', ['en' => 'Friends'], 1);

        $this->makeNav('friend', '/friend/list?id=7', 'friend/list?id=7', ['en' => 'Friends of 7'], 2);

        $items = app(NavigationService::class)->visibleEntries('friend', 'en', 42);

        $this->assertSame(url('/member/42'), $items[0]['href']); // :id substituted
        $this->assertSame(url('/friend/list?id=42'), $items[1]['href']); // no :id → ?id= appended
        $this->assertSame(url('/friend/list?id=7'), $items[2]['href']); // names its own record
    }

    public function test_hides_an_id_link_with_no_subject_in_context(): void
    {
        // An upgraded @member_profile that landed in a global type normalizes to /member/:id; with
        // no subject the :id cannot be resolved, so the item is hidden rather than linking to ":id".
        $this->makeNav('secure_global', '/member/:id', '@member_profile', ['en' => 'Profile']);

        $this->assertSame([], app(NavigationService::class)->visibleEntries('secure_global', 'en'));
    }

    public function test_falls_back_to_another_language_caption(): void
    {
        // Localised only in Japanese; an English-locale render must not show an empty label.
        $this->makeNav('secure_global', '/member/search', '@member_search', ['ja_JP' => 'メンバー検索']);

        $items = app(NavigationService::class)->visibleEntries('secure_global', 'en');

        $this->assertSame('メンバー検索', $items[0]['label']);
    }

    public function test_logout_item_is_flagged_for_a_post_form(): void
    {
        $this->makeNav('secure_global', '/logout', '@member_logout', ['en' => 'Logout']);

        $items = app(NavigationService::class)->visibleEntries('secure_global', 'en');

        $this->assertCount(1, $items);
        $this->assertTrue($items[0]['isPostLogout']);
        $this->assertSame(url('/logout'), $items[0]['href']);
    }

    public function test_external_url_ending_in_logout_stays_a_plain_link(): void
    {
        $this->makeNav('secure_global', 'https://example.com/logout', null, ['en' => 'External']);

        $items = app(NavigationService::class)->visibleEntries('secure_global', 'en');

        $this->assertCount(1, $items);
        $this->assertFalse($items[0]['isPostLogout']); // external, not the logout POST form
        $this->assertSame('https://example.com/logout', $items[0]['href']);
    }

    public function test_hides_unresolved_and_missing_route_items(): void
    {
        $this->makeNav('secure_global', '@homepage', '@homepage', ['en' => 'Unconverted'], 0); // not normalized
        $this->makeNav('secure_global', '/friend/showImage', 'friend/showImage', ['en' => 'Photos'], 1); // no route (unported OpenPNE 3 screen)
        $this->makeNav('secure_global', '/friend/showImage/5', 'friend/showImage?id=5', ['en' => 'Photos of 5'], 2); // only a redirect

        $items = app(NavigationService::class)->visibleEntries('secure_global', 'en');

        $this->assertSame([], $items);
    }

    public function test_external_url_is_kept_without_a_route_check(): void
    {
        $this->makeNav('secure_global', 'https://example.com/help', null, ['en' => 'Help']);

        $items = app(NavigationService::class)->visibleEntries('secure_global', 'en');

        $this->assertCount(1, $items);
        $this->assertSame('https://example.com/help', $items[0]['href']);
        $this->assertSame('globalNav_https___example.com_help', $items[0]['domId']);
    }

    public function test_renders_a_reachable_internal_item_for_a_real_member_route(): void
    {
        Member::factory()->create();
        $this->makeNav('secure_global', '/member/search', '@member_search', ['en' => 'Search Members']);

        $items = app(NavigationService::class)->visibleEntries('secure_global', 'en');

        $this->assertCount(1, $items);
        $this->assertSame(url('/member/search'), $items[0]['href']);
    }

    /** @return list<string> the labels of the visible items, in order */
    private function labels(string $type, ?int $subjectId = null): array
    {
        return array_column(app(NavigationService::class)->visibleEntries($type, 'en', $subjectId), 'label');
    }

    public function test_hides_an_item_whose_target_belongs_to_a_switched_off_unit(): void
    {
        $this->makeNav('secure_global', '/diary/list', 'diary/list', ['en' => 'Diary'], 10);
        $this->makeNav('secure_global', '/member/search', '@member_search', ['en' => 'Search Members'], 20);

        $this->assertSame(['Diary', 'Search Members'], $this->labels('secure_global'));

        $this->setSnsSetting(Feature::Diary->settingKey(), false);

        // The ungated item is untouched — only the diary's own link goes.
        $this->assertSame(['Search Members'], $this->labels('secure_global'));
    }

    /**
     * Ownership is the gate on the matched route, not the nav it sits in: the message entry
     * OpenPNE 3 put in a member's local nav follows messages, and survives friends being off.
     */
    public function test_an_item_follows_the_unit_that_owns_its_target_not_the_nav_it_sits_in(): void
    {
        $this->makeNav('friend', '/friend/list', '@friend_list', ['en' => 'Friends'], 10);
        $this->makeNav('friend', '/message/sendToFriend?id=:id', 'message/sendToFriend', ['en' => 'Send Message'], 20);

        $this->setSnsSetting(Feature::Friend->settingKey(), false);
        $this->assertSame(['Send Message'], $this->labels('friend', 42));

        $this->setSnsSetting(Feature::Friend->settingKey(), true);
        $this->setSnsSetting(Feature::DirectMessage->settingKey(), false);
        $this->assertSame(['Friends'], $this->labels('friend', 42));
    }

    /** The gate is read off the matched route, so an alias URL is covered without naming it here. */
    public function test_hides_a_compatibility_alias_of_a_switched_off_unit(): void
    {
        $this->makeNav('secure_global', '/message/index', 'message/index', ['en' => 'Messages']);

        $this->assertSame(['Messages'], $this->labels('secure_global'));

        $this->setSnsSetting(Feature::DirectMessage->settingKey(), false);

        $this->assertSame([], $this->labels('secure_global'));
    }

    /** A child unit's link goes when the unit it lives inside goes, whatever its own row says. */
    public function test_hides_a_board_item_when_communities_are_switched_off(): void
    {
        $this->makeNav('group', '/groups/:id/topics', 'communityTopic/listCommunity', ['en' => 'Topics']);

        $this->setSnsSetting(Feature::GroupTopic->settingKey(), true);
        $this->setSnsSetting(Feature::Group->settingKey(), false);

        $this->assertSame([], $this->labels('group', 7));
    }

    /**
     * Seeded captions are data the i18n scanner never sees, so a bare vocabulary word there would
     * silently ignore the term default and every admin override — the caption must carry the
     * %placeholder% (regression: the en caption shipped as bare "Search Communities").
     */
    public function test_the_seeded_global_nav_caption_follows_the_community_term(): void
    {
        $this->seed(NavigationSeeder::class);
        app(NavigationService::class)->clearCache();

        $this->assertContains('Search Groups', $this->labels('secure_global', 7));
        $this->assertNotContains('Search Communities', $this->labels('secure_global', 7));

        DB::table('term_overrides')->insert(['name' => 'community', 'locale' => 'en', 'value' => 'club']);
        app(TermService::class)->clearCache();

        $this->assertContains('Search Clubs', $this->labels('secure_global', 7));
    }
}
