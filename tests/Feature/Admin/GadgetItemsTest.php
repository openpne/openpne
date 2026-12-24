<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Gadgets\GadgetKindRegistry;
use App\Http\Middleware\SetLocale;
use App\Models\Gadget;
use App\Models\GadgetConfig;
use App\Models\Member;
use App\Services\GadgetService;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class GadgetItemsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->actingAsAdmin();
        config(['openpne.surface_mode' => 'classic_default']);
        $this->withSession([SetLocale::ADMIN_SESSION_KEY => 'en']);
        app()->setLocale('en');
        Gadget::query()->delete();
    }

    /** @param  array<string, string>  $config */
    private function gadget(string $name, string $context = 'home', string $zone = 'contents', ?int $order = 0, array $config = []): Gadget
    {
        $gadget = Gadget::create(['context' => $context, 'zone' => $zone, 'name' => $name, 'sort_order' => $order]);
        foreach ($config as $key => $value) {
            GadgetConfig::create(['gadget_id' => $gadget->id, 'name' => $key, 'value' => $value]);
        }

        return $gadget;
    }

    /** @return array<string, mixed> */
    private function props(string $url): array
    {
        $props = [];
        $this->get($url)->assertOk()->assertInertia(function (AssertableInertia $page) use (&$props): void {
            $props = $page->toArray()['props'];
        });

        return $props;
    }

    private function config(Gadget $gadget, string $name): ?string
    {
        return GadgetConfig::where(['gadget_id' => $gadget->id, 'name' => $name])->value('value');
    }

    /** @return array<string, mixed> what the renderer has of the first gadget of a zone */
    private function drawn(string $zone = 'contents', string $context = 'home'): array
    {
        return app(GadgetService::class)->zones($context, null, Member::first())[$zone][0];
    }

    public function test_a_tab_lists_a_page_by_its_zones(): void
    {
        $this->setSnsSetting(SnsSettingKey::GadgetHomeLayout, 'layoutC');
        $last = $this->gadget('freeArea', order: null, config: ['title' => 'Our rules']);
        $first = $this->gadget('informationBox', order: 5);
        $unknown = $this->gadget('rssBox', zone: 'attic');
        $profile = $this->gadget('profileListBox', context: 'profile', zone: 'sideMenu');

        $home = array_column($this->props('/admin/gadgets')['groups'], null, 'key');
        $this->assertSame(['top', 'sideMenu', 'contents', 'bottom', 'attic'], array_keys($home));
        $this->assertSame([$first->id, $last->id], array_column($home['contents']['items'], 'id'));
        $this->assertSame(['Our rules', __('A free area for a custom title and HTML/text.')], $home['contents']['items'][1]['lines']);
        $this->assertSame(__('Not shown in the current layout.'), $home['top']['note']);
        $this->assertNull($home['contents']['note']);
        $this->assertSame([['rssBox', __('Unsupported')]], array_map(fn (array $row): array => [$row['name'], $row['problem']], $home['attic']['items']));

        $other = array_column($this->props('/admin/gadgets?tab=profile')['groups'], null, 'key');
        $this->assertSame([$profile->id], array_column($other['sideMenu']['items'], 'id'));
        $this->assertSame([], $other['contents']['items']);
        $this->assertStringEndsWith('/create?tab=profile', $this->props('/admin/gadgets?tab=profile')['createUrl']);
    }

    /** The zones rank within one context, so an order sent for one leaves the others alone. */
    public function test_an_order_is_of_one_zone(): void
    {
        $top = $this->gadget('freeArea', zone: 'top', order: 7);
        $a = $this->gadget('freeArea', order: 1);
        $b = $this->gadget('informationBox', order: 8);

        $this->put('/admin/gadgets/order', ['ids' => [$b->id, $top->id, $a->id]])->assertRedirect();

        $this->assertSame([7, 2, 1], [$top->refresh()->sort_order, $a->refresh()->sort_order, $b->refresh()->sort_order]);
        $this->assertSame('informationBox', $this->drawn()['name']);
    }

    public function test_the_form_offers_the_kinds_and_zones_of_each_page(): void
    {
        $this->setSnsSetting(SnsSettingKey::GadgetHomeLayout, 'layoutC');
        $this->gadget('informationBox');
        $this->gadget('rssBox', order: 1);

        $form = $this->props('/admin/gadgets/create?tab=home');
        $pages = array_column($form['pages'], null, 'value');
        $kinds = array_column($pages['home']['kinds'], null, 'value');
        $zones = array_column($pages['home']['zones'], null, 'value');

        $this->assertSame('home', $form['values']['context']);
        $this->assertArrayNotHasKey('loginForm', $kinds);
        $this->assertContains('loginForm', array_column($pages['login']['kinds'], 'value'));
        $this->assertSame(__('A search box for members or %communities%.'), $kinds['searchBox']['description']);
        $this->assertSame('3', array_column($kinds['friendListBox']['fields'], 'default', 'name')['config_row']);
        $this->assertSame('5', array_column($kinds['activityBox']['fields'], 'default', 'name')['config_row']);
        $this->assertSame([__('Information Box'), 'rssBox'], $zones['contents']['placed']);
        $this->assertSame([false, true], [$zones['top']['shown'], $zones['contents']['shown']]);
        $this->assertSame(['contents'], array_column($pages['sidebanner']['zones'], 'value'));
    }

    public function test_a_gadget_is_added_with_its_config_and_drawn_at_once(): void
    {
        $this->post('/admin/gadgets', ['context' => 'home', 'name' => 'freeArea', 'zone' => 'contents', 'config_title' => 'Notice', 'config_value_markdown' => "    code\n"])
            ->assertSessionHasNoErrors()
            ->assertRedirect(url('/admin/gadgets?tab=home'));

        $gadget = Gadget::query()->sole();
        $this->assertSame(['Notice', "    code\n", null], [$this->config($gadget, 'title'), $this->config($gadget, 'value_markdown'), $this->config($gadget, 'value')]);
        $this->assertSame('Notice', $this->drawn()['config']['title']);

        config(['openpne.security.operator_raw_html' => true]);
        $this->post('/admin/gadgets', ['context' => 'home', 'name' => 'freeArea', 'zone' => 'top', 'config_value' => '<b>Hello</b>'])->assertSessionHasNoErrors();
        $this->assertSame('<b>Hello</b>', $this->drawn('top')['config']['value']);
    }

    public function test_a_kind_starts_from_its_own_defaults(): void
    {
        $this->post('/admin/gadgets', ['context' => 'home', 'name' => 'activityBox', 'zone' => 'contents'])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('gadget_configs', ['name' => 'row', 'value' => '5']);
    }

    public function test_what_the_page_could_not_draw_is_refused(): void
    {
        $free = ['context' => 'home', 'name' => 'freeArea', 'zone' => 'contents'];

        $this->post('/admin/gadgets', ['name' => 'loginForm'] + $free)->assertSessionHasErrors('name');
        $this->post('/admin/gadgets', ['zone' => 'bogus'] + $free)->assertSessionHasErrors('zone');
        $this->post('/admin/gadgets', ['zone' => 'top', 'context' => 'sidebanner'] + $free)->assertSessionHasErrors('zone');
        $this->post('/admin/gadgets', ['context' => 'nowhere'] + $free)->assertSessionHasErrors(['context', 'zone', 'name']);
        $this->post('/admin/gadgets', ['context' => ['home'], 'name' => ['freeArea'], 'zone' => ['contents']])->assertSessionHasErrors(['context', 'zone', 'name']);
        $this->post('/admin/gadgets')->assertSessionHasErrors(['context', 'zone', 'name']);
        $links = ['name' => 'linkListBox', 'config_text1' => 'Link'] + $free;
        $this->post('/admin/gadgets', $links + ['config_url1' => 'javascript:alert(1)'])->assertSessionHasErrors('config_url1');
        $this->assertDatabaseCount('gadgets', 0);

        $this->post('/admin/gadgets', $links + ['config_url1' => 'mailto:info@example.test'])->assertSessionHasNoErrors();
    }

    /** In bytes, as the column counts them. */
    public function test_every_free_text_is_held_to_its_column(): void
    {
        $atCap = str_repeat('😀', 16383).'abc';
        $links = ['context' => 'home', 'name' => 'linkListBox', 'zone' => 'contents'];

        $this->post('/admin/gadgets', $links + ['config_title' => $atCap])->assertSessionHasNoErrors();
        $this->post('/admin/gadgets', $links + ['config_title' => $atCap.'a', 'config_url1' => 'https://example.test/'.str_repeat('a', 65536)])->assertSessionHasErrors(['config_title', 'config_url1']);
        $this->post('/admin/gadgets', ['name' => 'freeArea', 'config_value_markdown' => str_repeat('a', 65536)] + $links)->assertSessionHasErrors('config_value_markdown');
        config(['openpne.security.operator_raw_html' => true]);
        $this->post('/admin/gadgets', ['name' => 'freeArea', 'config_value' => str_repeat('a', 65536)] + $links)->assertSessionHasErrors('config_value');
    }

    public function test_an_edit_writes_what_was_sent_and_the_page_and_kind_stay(): void
    {
        $gadget = $this->gadget('freeArea', config: ['title' => 'Old']);

        $this->post("/admin/gadgets/{$gadget->id}", ['config_title' => 'New', 'context' => 'login', 'name' => 'loginForm'])->assertSessionHasNoErrors();

        $this->assertSame(['home', 'freeArea'], [$gadget->refresh()->context, $gadget->name]);
        $this->assertSame('New', $this->drawn()['config']['title']);
        $this->assertSame(1, $gadget->configs()->count());
    }

    public function test_a_gadget_without_stored_config_opens_on_what_the_site_draws_and_can_be_moved(): void
    {
        $gadget = $this->gadget('diaryList');
        $this->gadget('freeArea', zone: 'bottom', order: 4);
        $drawn = $this->drawn()['config'];

        $this->assertSame((string) $drawn['max'], $this->props("/admin/gadgets/{$gadget->id}/edit")['values']['config_max']);
        $this->post("/admin/gadgets/{$gadget->id}", ['zone' => 'bottom'])->assertSessionHasNoErrors();

        $moved = app(GadgetService::class)->zones('home', null, Member::first())['bottom'];
        $this->assertSame(['freeArea', 'diaryList'], array_column($moved, 'name'));
        $this->assertSame($drawn, $moved[1]['config']);
    }

    public function test_every_choice_of_every_kind_can_be_saved(): void
    {
        $saved = 0;
        foreach (GadgetKindRegistry::all() as $name => $kind) {
            foreach ($kind->contexts() as $context) {
                $gadget = $this->gadget($name, $context);
                foreach ($kind->configFields($context) as $field) {
                    foreach (array_keys($field->choices) as $choice) {
                        $this->post("/admin/gadgets/{$gadget->id}", ["config_{$field->name}" => (string) $choice])->assertSessionHasNoErrors();
                        $this->assertSame((string) $choice, $this->config($gadget, $field->name));
                        $saved++;
                    }
                }
            }
        }

        $this->assertGreaterThan(50, $saved);
    }

    public function test_the_edit_form_has_the_stored_values_and_the_one_kind(): void
    {
        $gadget = $this->gadget('diaryList', config: ['max' => '10']);

        $form = $this->props("/admin/gadgets/{$gadget->id}/edit");

        $this->assertSame('10', $form['values']['config_max']);
        $this->assertSame([['home'], ['diaryList']], [array_column($form['pages'], 'value'), array_column($form['pages'][0]['kinds'], 'value')]);
    }

    /** Nothing in the table keeps a name to one row; the site draws the last. */
    public function test_the_form_shows_the_config_the_site_draws_when_a_name_is_stored_twice(): void
    {
        $gadget = $this->gadget('diaryList', config: ['max' => '3']);
        $gadget->configs()->create(['name' => 'max', 'value' => '7']);

        $this->assertSame('7', $this->props("/admin/gadgets/{$gadget->id}/edit")['values']['config_max']);
    }

    /** One brought from OpenPNE 3 that no kind here draws can still be moved out of the way. */
    public function test_an_unsupported_gadget_opens_and_moves(): void
    {
        $gadget = $this->gadget('rssBox', config: ['url' => 'https://example.test/feed']);

        $this->assertSame('rssBox', $this->props("/admin/gadgets/{$gadget->id}/edit")['kindLabel']);
        $this->post("/admin/gadgets/{$gadget->id}", ['zone' => 'bottom'])->assertSessionHasNoErrors();

        $this->assertSame('bottom', $gadget->refresh()->zone);
        $this->assertSame('https://example.test/feed', $this->config($gadget, 'url'));
    }

    public function test_stored_html_is_shown_apart_and_left_alone(): void
    {
        $gadget = $this->gadget('informationBox', config: ['value' => '<b>old</b>', 'value_markdown' => 'old']);

        $form = $this->props("/admin/gadgets/{$gadget->id}/edit");
        $this->assertSame('<b>old</b>', $form['previousHtml']);
        $this->assertArrayNotHasKey('config_value', $form['values']);
        $this->post("/admin/gadgets/{$gadget->id}", ['config_value_markdown' => 'new', 'config_value' => 'tampered'])->assertSessionHasNoErrors();
        $this->assertSame(['new', '<b>old</b>'], [$this->config($gadget, 'value_markdown'), $this->config($gadget, 'value')]);

        config(['openpne.security.operator_raw_html' => true]);
        $form = $this->props("/admin/gadgets/{$gadget->id}/edit");
        $this->assertSame([null, '<b>old</b>'], [$form['previousHtml'], $form['values']['config_value']]);
    }

    /** A save must not mark a body nobody wrote as converted, nor replace what the conversion wrote while the form was open. */
    public function test_the_conversion_of_old_html_is_neither_stopped_nor_undone(): void
    {
        $free = $this->gadget('freeArea', config: ['title' => 'Notice', 'value' => '<b>free</b>']);
        $emptied = $this->gadget('informationBox', config: ['value' => '<b>emptied</b>', 'value_markdown' => 'old']);

        $this->post("/admin/gadgets/{$free->id}", ['config_title' => 'News'])->assertSessionHasNoErrors();
        $this->post("/admin/gadgets/{$emptied->id}", ['config_value_markdown' => ''])->assertSessionHasNoErrors();
        $this->post('/admin/gadgets', ['context' => 'home', 'name' => 'freeArea', 'zone' => 'contents', 'config_value_markdown' => ''])->assertSessionHasNoErrors();
        $this->assertSame(1, GadgetConfig::where('name', 'value_markdown')->count());

        $this->artisan('openpne:convert-operator-html')->assertSuccessful();
        $this->post("/admin/gadgets/{$free->id}", ['zone' => 'bottom'])->assertSessionHasNoErrors();

        $this->assertSame('**free**', $this->config($free, 'value_markdown'));
        $this->assertSame('', (string) $this->config($emptied, 'value_markdown'));
    }

    public function test_the_body_points_at_the_modern_text_where_there_is_one(): void
    {
        $modernHome = __('The Modern home shows a notice of its own, edited under Settings > Home & notice settings.');
        $modernLogin = __('The Modern login screen shows a message of its own, edited under Settings > Login page settings.');
        $expected = [[$this->gadget('informationBox'), $modernHome], [$this->gadget('freeArea'), null], [$this->gadget('informationBox', 'sidebanner'), null], [$this->gadget('freeArea', 'login'), $modernLogin]];

        foreach ([[false, 'config_value_markdown', __('Markdown is available.')], [true, 'config_value', null]] as [$raw, $body, $base]) {
            foreach (['classic_default', 'classic_only'] as $mode) {
                config(['openpne.security.operator_raw_html' => $raw, 'openpne.surface_mode' => $mode]);
                foreach ($expected as [$gadget, $pointer]) {
                    $help = array_column($this->props("/admin/gadgets/{$gadget->id}/edit")['pages'][0]['kinds'][0]['fields'], 'help', 'name')[$body];
                    $this->assertSame(implode(' ', array_filter([$base, $mode === 'classic_default' ? $pointer : null])) ?: null, $help);
                }
            }
        }
    }

    public function test_the_layout_decides_which_zones_are_drawn(): void
    {
        $this->gadget('informationBox', zone: 'top');
        $this->assertArrayHasKey('top', app(GadgetService::class)->zones('home', null, Member::first()));

        $this->put('/admin/gadget-layout-settings', ['gadget_home_layout' => 'layoutC'])->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('top', app(GadgetService::class)->zones('home', null, Member::first()));

        // The side banner's, which no page may pick.
        $this->put('/admin/gadget-layout-settings', ['gadget_home_layout' => 'layoutD'])->assertSessionHasErrors('gadget_home_layout');
    }

    public function test_the_layouts_name_their_zones_in_the_words_of_the_reader(): void
    {
        $this->withSession([SetLocale::ADMIN_SESSION_KEY => 'ja']);

        $option = $this->props('/admin/gadget-layout-settings')['sections'][0]['fields'][0]['options'][0];
        $this->assertSame(['layoutA', 'レイアウトA', '上部, サイドメニュー, メイン, 下部'], [$option['value'], $option['label'], $option['description']]);
    }

    /** A row planted out of its page, by hand or by an upgrade, is not drawn. */
    public function test_the_renderer_skips_a_kind_of_another_page(): void
    {
        $this->gadget('loginForm');

        $this->assertSame([], app(GadgetService::class)->zones('home', null, Member::first())['contents']);
    }
}
