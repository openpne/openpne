<?php

namespace Tests\Feature\Upgrade\Navigation;

use App\Services\NavigationService;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Runner\NavigationPreflight;
use App\Upgrade\Steps\NavigationTranslationUpgrade;
use App\Upgrade\Steps\NavigationUpgrade;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Upgrade\UpgradeSqlTestCase;

class NavigationUpgradeSqlTest extends UpgradeSqlTestCase
{
    protected function sourceTables(): array
    {
        return ['navigation', 'navigation_translation'];
    }

    public function test_keeps_an_already_formed_url(): void
    {
        $this->seedNav(1, 'secure_global', '/custom/path');
        $this->seedNav(2, 'secure_global', 'https://example.com/help');

        $this->runUpgrade();

        $this->assertSame('/custom/path', $this->upgradedUri(1));
        $this->assertSame('https://example.com/help', $this->upgradedUri(2));
    }

    public function test_resolves_a_route_name_token(): void
    {
        $this->seedNav(1, 'secure_global', '@homepage');
        $this->seedNav(2, 'secure_global', '@member_search');
        $this->seedNav(3, 'secure_global', '@member_logout');

        $this->runUpgrade();

        $this->assertSame('/', $this->upgradedUri(1));
        $this->assertSame('/member/search', $this->upgradedUri(2));
        $this->assertSame('/logout', $this->upgradedUri(3));
    }

    public function test_keeps_an_id_bearing_route_name(): void
    {
        // A route name fixes its URL regardless of type, so @member_profile normalizes the same in a
        // global context; the renderer, not the upgrade, hides a row with no subject id.
        $this->seedNav(1, 'friend', '@member_profile');
        $this->seedNav(2, 'secure_global', '@member_profile');

        $this->runUpgrade();

        $this->assertSame('/member/:id', $this->upgradedUri(1));
        $this->assertSame('/member/:id', $this->upgradedUri(2));
    }

    public function test_module_action_is_type_aware(): void
    {
        $this->seedNav(1, 'default', 'diary/listMember');
        $this->seedNav(2, 'friend', 'diary/listMember');
        $this->seedNav(3, 'secure_global', 'diary/index');

        $this->runUpgrade();

        $this->assertSame('/diary/listMember', $this->upgradedUri(1)); // id-less context
        $this->assertSame('/diary/listMember/:id', $this->upgradedUri(2)); // friend context
        $this->assertSame('/diary', $this->upgradedUri(3));
    }

    public function test_keeps_an_unresolved_value_verbatim(): void
    {
        $this->seedNav(1, 'secure_global', '@unported_plugin_route'); // a route name not in the inventory
        $this->seedNav(2, 'friend', 'message/reply'); // a module/action with no nav mapping

        $this->runUpgrade();

        $this->assertSame('@unported_plugin_route', $this->upgradedUri(1));
        $this->assertSame('message/reply', $this->upgradedUri(2));
    }

    public function test_resolves_ported_message_links(): void
    {
        // OpenPNE 3 links the inbox by route name (@receiveList) and by module/action (message/index),
        // and the friend nav's message/sendToFriend has no named route, so it maps to its literal
        // fallback URL with the :id slot.
        $this->seedNav(1, 'secure_global', '@receiveList');
        $this->seedNav(2, 'default', 'message/index');
        $this->seedNav(3, 'friend', 'message/sendToFriend');

        $this->runUpgrade();

        $this->assertSame('/message/receiveList', $this->upgradedUri(1));
        $this->assertSame('/message/receiveList', $this->upgradedUri(2));
        $this->assertSame('/message/sendToFriend?id=:id', $this->upgradedUri(3));
    }

    public function test_an_item_that_names_one_record_or_a_query_keeps_it(): void
    {
        $uris = [
            ['default', 'community/home?id=3', '/groups/3'],
            ['secure_global', '@community_home?id=3', '/groups/3'],
            ['community', 'community/home?id=3', '/groups/3'],
            ['default', 'diary/listMember?id=2', '/diary/listMember/2'],
            ['default', '@communityTopic_show?id=1', '/communityTopic/1'],
            ['default', '@member_profile?id=2', '/member/2'],
            ['default', 'friend/list?id=2', '/friend/list?id=2'],
            ['default', '@friend_list?id=2', '/friend/list?id=2'],
            ['default', 'friend/link?id=2', '/friend/link?id=2'],
            ['default', 'community/edit?id=2', '/groups/edit?id=2'],
            ['default', 'member/config?category=password', '/member/config?category=password'],
            ['default', '@community_search?search_query=a%3Fb', '/groups?search_query=a%3Fb'],
            ['friend', 'member/showActivity?x=1', '/member/showActivity?id=:id&x=1'],
            ['friend', 'message/sendToFriend?id=3', '/message/sendToFriend?id=3'],
            // Nothing says which record, so there is nothing to link to.
            ['default', 'community/home?id=x', 'community/home?id=x'],
            ['default', '@unported_plugin_route?id=3', '@unported_plugin_route?id=3'],
        ];
        foreach ($uris as $i => [$type, $uri]) {
            $this->seedNav($i + 1, $type, $uri);
        }

        $this->runUpgrade();

        foreach ($uris as $i => [, $uri, $upgraded]) {
            $this->assertSame($upgraded, $this->upgradedUri($i + 1), $uri);
        }
        app(NavigationService::class)->clearCache();
        $this->assertSame([url('/member/showActivity?id=9&x=1'), url('/message/sendToFriend?id=3')], array_column(app(NavigationService::class)->visibleEntries('friend', 'ja', 9), 'href'));
    }

    public function test_every_named_action_becomes_a_page_that_is_shown(): void
    {
        $actions = array_keys(require database_path('parity/openpne3-module-actions.php'));
        foreach ($actions as $i => $action) {
            $this->seedNav($i + 1, 'friend', $action);
        }

        $this->runUpgrade();

        foreach ($actions as $i => $action) {
            $this->assertNull(app(NavigationService::class)->hiddenFrom('friend', (string) $this->upgradedUri($i + 1)), $action);
        }
    }

    public function test_the_items_that_will_be_hidden_are_named_before_the_run(): void
    {
        $this->seedNav(1, 'secure_global', '@homepage');
        $this->seedNav(2, 'secure_global', '@unported_plugin_route');
        $this->seedNav(3, 'default', 'community/home');
        $this->seedNav(4, 'mobile_home', '@unported_mobile_route');
        $this->seedNav(5, 'friend', "ashiato/list\nERROR x");

        $report = (new NavigationPreflight)->inspect('', null);

        $this->assertSame([], $report->errors);
        $this->assertCount(1, $report->warnings);
        $this->assertSame(NavigationPreflight::W_HIDDEN, $report->warnings[0]->code);
        $this->assertSame(NavigationPreflight::message([2 => '@unported_plugin_route', 3 => 'community/home', 5 => 'ashiato/list ERROR x']), $report->warnings[0]->message);
    }

    public function test_links_to_the_core_activity_pages_stay_in_the_menu(): void
    {
        $this->seedNav(1, 'secure_global', 'friend/showActivity');
        $this->seedNav(2, 'default', 'member/showAllMemberActivity');
        $this->seedNav(3, 'default', 'member/showActivity');
        $this->seedNav(4, 'friend', 'member/showActivity');

        $this->runUpgrade();

        $navigation = app(NavigationService::class);
        $navigation->clearCache();
        $hrefs = fn (string $type, ?int $subject = null): array => array_column($navigation->visibleEntries($type, 'ja', $subject), 'href');
        $this->assertSame([url('/friend/showActivity')], $hrefs('secure_global'));
        $this->assertSame([url('/member/showAllMemberActivity'), url('/member/showActivity')], $hrefs('default'));
        $this->assertSame([url('/member/showActivity?id=5')], $hrefs('friend', 5));
    }

    public function test_carries_the_original_in_source_uri(): void
    {
        $this->seedNav(1, 'secure_global', '@homepage');

        $this->runUpgrade();

        $this->assertSame('@homepage', DB::table('navigations')->where('id', 1)->value('source_uri'));
    }

    public function test_excludes_non_pc_types_and_their_translations(): void
    {
        $this->seedNav(1, 'secure_global', '@homepage');
        $this->seedNavTranslation(1, 'en', 'My Home');
        $this->seedNav(2, 'mobile_home', '@homepage');
        $this->seedNavTranslation(2, 'en', 'Mobile Home');

        $this->runUpgrade();

        $this->assertDatabaseHas('navigations', ['id' => 1]);
        $this->assertDatabaseMissing('navigations', ['id' => 2]);
        $this->assertDatabaseHas('navigation_translations', ['id' => 1, 'lang' => 'en', 'caption' => 'My Home']);
        $this->assertDatabaseMissing('navigation_translations', ['id' => 2]);
    }

    public function test_every_copied_type_keeps_its_captions(): void
    {
        $types = ['insecure_global', 'secure_global', 'default', 'friend', 'community'];
        foreach ($types as $index => $type) {
            $this->seedNav($index + 1, $type, '@homepage');
            $this->seedNavTranslation($index + 1, 'ja_JP', "caption {$type}");
        }

        $this->runUpgrade();

        $this->assertSame(count($types), DB::table('navigations')->count());
        foreach ($types as $index => $type) {
            $this->assertDatabaseHas('navigation_translations', ['id' => $index + 1, 'lang' => 'ja_JP', 'caption' => "caption {$type}"]);
        }
    }

    public function test_resolves_the_policy_tokens_to_their_canonical_pages(): void
    {
        // OpenPNE 3 named the policy pages four ways; all four moved to /terms and /privacy, and a
        // nav row links there rather than through the permanent redirects the old URLs became.
        $this->seedNav(11, 'secure_global', '@global_user_agreement');
        $this->seedNav(12, 'secure_global', '@user_agreement');
        $this->seedNav(13, 'secure_global', '@global_privacy_policy');
        $this->seedNav(14, 'secure_global', '@privacy_policy');
        $this->runUpgrade();
        $rows = DB::table('navigations')->whereIn('id', [11, 12, 13, 14])->get()->keyBy('id');
        $this->assertSame('/terms', $rows[11]->uri);
        $this->assertSame('/terms', $rows[12]->uri);
        $this->assertSame('/privacy', $rows[13]->uri);
        $this->assertSame('/privacy', $rows[14]->uri);
        $this->assertSame('@global_user_agreement', $rows[11]->source_uri);
    }

    public function test_maps_the_community_type_and_tokens_into_the_group_space(): void
    {
        $this->seedNav(1, 'community', '@community_search');
        $this->seedNav(2, 'community', 'community/home');
        $this->seedNav(3, 'community', 'communityTopic/listCommunity');
        $this->seedNav(4, 'community', '@communityTopic_new');
        $this->seedNav(5, 'community', 'communityEvent/listCommunity');
        $this->seedNav(6, 'community', '@communityEvent_new');

        $this->runUpgrade();

        $rows = DB::table('navigations')->whereIn('id', [1, 2, 3, 4, 5, 6])->get()->keyBy('id');
        // Storage moves to the new vocabulary; the OpenPNE 3 original stays verbatim in source_uri.
        $this->assertSame('group', $rows[1]->type);
        $this->assertSame('group', $rows[2]->type);
        $this->assertSame('@community_search', $rows[1]->source_uri);
        $this->assertSame('community/home', $rows[2]->source_uri);
        $this->assertSame('communityTopic/listCommunity', $rows[3]->source_uri);
        $this->assertSame('communityEvent/listCommunity', $rows[5]->source_uri);
        // Tokens resolve into the new canonical space, not the redirect layer.
        $this->assertSame('/groups', $rows[1]->uri);
        $this->assertSame('/groups/:id', $rows[2]->uri);
        $this->assertSame('/groups/:id/topics', $rows[3]->uri);
        $this->assertSame('/groups/:id/topics/new', $rows[4]->uri);
        $this->assertSame('/groups/:id/events', $rows[5]->uri);
        $this->assertSame('/groups/:id/events/new', $rows[6]->uri);
    }

    private function runUpgrade(): void
    {
        $compiler = new InsertSelectCompiler;
        DB::statement($compiler->compile(new NavigationUpgrade));
        DB::statement($compiler->compile(new NavigationTranslationUpgrade));
    }

    private function seedNav(int $id, string $type, string $uri, ?int $sort = 0): void
    {
        DB::table('navigation')->insert([
            'id' => $id,
            'type' => $type,
            'uri' => $uri,
            'sort_order' => $sort,
            'created_at' => '2018-03-04 12:34:56',
            'updated_at' => '2019-06-07 01:02:03',
        ]);
    }

    private function seedNavTranslation(int $id, string $lang, string $caption): void
    {
        DB::table('navigation_translation')->insert(['id' => $id, 'lang' => $lang, 'caption' => $caption]);
    }

    private function upgradedUri(int $id): ?string
    {
        return DB::table('navigations')->where('id', $id)->value('uri');
    }
}
