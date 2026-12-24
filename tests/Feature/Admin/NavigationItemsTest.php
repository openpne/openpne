<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Http\Middleware\SetLocale;
use App\Models\Navigation;
use App\Services\NavigationService;
use App\Support\Feature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class NavigationItemsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->actingAsAdmin();
        Navigation::query()->delete();
    }

    private function makeNav(string $type, string $uri, int $order = 0): Navigation
    {
        $nav = Navigation::create(['type' => $type, 'uri' => $uri, 'sort_order' => $order]);
        $nav->setTranslation('ja_JP', 'キャプション');

        return $nav;
    }

    /** @return array<string, list<array<string, mixed>>> rows by type */
    private function lists(): array
    {
        $groups = [];
        $this->get('/admin/navigations')->assertOk()->assertInertia(function (AssertableInertia $page) use (&$groups): void {
            $groups = $page->toArray()['props']['groups'];
        });

        return array_column($groups, 'items', 'key');
    }

    public function test_each_menu_has_a_list_of_its_own_and_an_unknown_one_is_still_shown(): void
    {
        $member = $this->makeNav('secure_global', '/member/search');
        $local = $this->makeNav('default', '/friend/list');
        $mobile = $this->makeNav('mobile_home', '/friend/list');

        $lists = $this->lists();

        $this->assertSame(['secure_global', 'insecure_global', 'default', 'friend', 'group', 'mobile_home'], array_keys($lists));
        $this->assertSame([$member->id], array_column($lists['secure_global'], 'id'));
        $this->assertSame([$local->id], array_column($lists['default'], 'id'));
        $this->assertSame([$mobile->id], array_column($lists['mobile_home'], 'id'));
    }

    public function test_a_row_is_named_as_members_read_it(): void
    {
        $this->makeNav('default', '/group/search')->setTranslation('ja_JP', '%community%検索');
        Navigation::create(['type' => 'default', 'uri' => '/friend/list', 'sort_order' => 1]);

        $this->withSession([SetLocale::ADMIN_SESSION_KEY => 'ja']);
        $this->assertSame(['グループ検索', '/friend/list'], array_column($this->lists()['default'], 'name'));
    }

    public function test_the_list_names_every_item_the_renderer_hides(): void
    {
        $this->setSnsSetting(Feature::Diary->settingKey(), false);
        $this->withSession([SetLocale::ADMIN_SESSION_KEY => 'en']);
        $broken = 'Not shown: fix the link';
        $off = 'Not shown: the feature is off';
        $expected = [
            'secure_global' => [
                '@homepage' => $broken,
                '/no-such-page' => $broken,
                '/no-such-page:80' => $broken,
                '/member\\search' => $broken,
                '/member/:id' => $broken,
                '/diary/list' => $off,
                '/member/search' => null,
                '/logout' => null,
                'https://example.com/no-such-page' => null,
            ],
            'friend' => ['/member/:id' => null, '/no-such-page/:id' => $broken],
            'group' => ['/groups/:id' => null],
        ];

        foreach ($expected as $type => $problems) {
            foreach ($problems as $uri => $problem) {
                $nav = $this->makeNav($type, $uri);
                $this->assertSame($problem, $this->lists()[$type][0]['problem'], "{$type} {$uri}");

                app(NavigationService::class)->clearCache();
                $shown = app(NavigationService::class)->visibleEntries($type, 'en', in_array($type, ['friend', 'group'], true) ? 7 : null);
                $this->assertCount($problem === null ? 1 : 0, $shown, "{$type} {$uri}");
                $nav->delete();
            }
        }
    }

    public function test_an_item_is_added_at_the_end_and_shows_at_once(): void
    {
        $this->makeNav('secure_global', '/friend/list', 30);
        $this->assertCount(1, app(NavigationService::class)->visibleEntries('secure_global', 'ja'));

        $this->post('/admin/navigations', ['type' => 'secure_global', 'uri' => '/member/search', 'caption_ja' => 'メンバー検索', 'caption_en' => 'Search Members'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(url('/admin/navigations'));

        $nav = Navigation::query()->where('uri', '/member/search')->firstOrFail();
        $this->assertSame('メンバー検索', $nav->getCaption('ja_JP'));
        $this->assertSame('Search Members', $nav->getCaption('en'));
        $this->assertSame('メンバー検索', app(NavigationService::class)->visibleEntries('secure_global', 'ja')[1]['label']);
    }

    public function test_a_link_the_site_would_not_draw_is_refused(): void
    {
        foreach (['@homepage', 'diary/index', '//example.com', 'ftp://example.com', '/member\\search', '', str_repeat('/a', 1100)] as $bad) {
            $this->post('/admin/navigations', ['type' => 'secure_global', 'uri' => $bad, 'caption_ja' => 'x'])->assertSessionHasErrors('uri');
        }
        $this->post('/admin/navigations', ['type' => 'nowhere', 'uri' => '/member/search'])->assertSessionHasErrors(['type', 'caption_ja']);
        $this->assertDatabaseCount('navigations', 0);
    }

    public function test_the_id_placeholder_is_for_the_menus_of_a_member_and_a_group(): void
    {
        $this->post('/admin/navigations', ['type' => 'secure_global', 'uri' => '/member/:id', 'caption_ja' => 'x'])->assertSessionHasErrors('uri');
        $this->post('/admin/navigations', ['type' => 'friend', 'uri' => '/member/:id', 'caption_ja' => 'x'])->assertSessionHasNoErrors();

        // Moving one is checked against the menu it moves to.
        $nav = Navigation::query()->firstOrFail();
        $this->post("/admin/navigations/{$nav->id}", ['type' => 'default'])->assertSessionHasErrors('uri');
        $this->assertSame('friend', $nav->refresh()->type);
    }

    public function test_an_edit_changes_what_was_sent_and_a_move_goes_last(): void
    {
        $nav = $this->makeNav('default', '/friend/list', 1);
        $nav->setTranslation('en', 'Friends');
        $this->makeNav('secure_global', '/member/search', 5);

        $this->post("/admin/navigations/{$nav->id}", ['caption_ja' => '更新後'])->assertSessionHasNoErrors();
        $nav = $nav->fresh();
        $this->assertSame(['更新後', 'Friends', '/friend/list', 1], [$nav->getCaption('ja_JP'), $nav->getCaption('en'), $nav->uri, $nav->sort_order]);

        $this->post("/admin/navigations/{$nav->id}", ['type' => 'secure_global'])->assertSessionHasNoErrors();
        $this->assertSame($nav->id, $this->lists()['secure_global'][1]['id']);
    }

    public function test_a_deleted_item_takes_its_captions_with_it(): void
    {
        $nav = $this->makeNav('default', '/friend/list');

        $this->delete("/admin/navigations/{$nav->id}")->assertRedirect(url('/admin/navigations'));

        $this->assertModelMissing($nav);
        $this->assertDatabaseMissing('navigation_translations', ['id' => $nav->id]);
        $this->assertSame([], app(NavigationService::class)->visibleEntries('default', 'ja'));
    }

    public function test_the_english_caption_can_be_emptied(): void
    {
        $item = Navigation::create(['type' => 'default', 'uri' => '/search', 'sort_order' => 1]);
        $item->setTranslation('ja_JP', '検索');
        $item->setTranslation('en', 'Search');

        $this->post("/admin/navigations/{$item->id}", ['caption_en' => ''])->assertSessionHasNoErrors();

        $this->assertSame('', $item->fresh()->getCaption('en'));
        $this->assertSame('検索', $item->fresh()->getCaption('ja_JP'));
    }
}
