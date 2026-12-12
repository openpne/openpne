<?php

declare(strict_types=1);

namespace Tests\Feature\Gadget;

use App\Models\Gadget;
use App\Models\Member;
use App\Services\GadgetService;
use App\Support\Feature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SearchBoxGadgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_gadget_offers_members_and_groups_and_posts_to_the_dispatcher(): void
    {
        Gadget::create(['context' => 'home', 'zone' => 'contents', 'name' => 'searchBox', 'sort_order' => 0]);
        app(GadgetService::class)->clearCache();
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/')->assertOk()
            ->assertSee('action="'.route('search.dispatch').'"', false)
            ->assertSee('name="search_query"', false)
            ->assertSee('<option value="member">', false)
            ->assertSee('<option value="community">', false);

        $this->setSnsSetting(Feature::Group->settingKey(), false);
        app(GadgetService::class)->clearCache();

        $this->actingAs($member)->get('/')->assertOk()
            ->assertDontSee('<option value="community">', false)
            ->assertSee('<input type="hidden" name="search_module" value="member">', false);
    }

    public function test_the_dispatcher_forwards_to_the_chosen_search_with_its_own_keyword(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/search?search_module=member&search_query=Kaoru')
            ->assertRedirect(route('member.search', ['name' => 'Kaoru']));
        $this->actingAs($member)->get('/search?search_module=community&search_query=Kaoru')
            ->assertRedirect(route('group.search', ['search_query' => 'Kaoru']));
        $this->actingAs($member)->get('/search?search_module=member')
            ->assertRedirect(route('member.search'));
    }

    public function test_the_keyword_arrives_intact(): void
    {
        $member = Member::factory()->create();

        // "0" is falsy in PHP; the OpenPNE 3 form also sent search=action, which is dropped.
        foreach (['0', '田中+佐藤 & #1'] as $word) {
            foreach (['member' => ['member.search', 'name'], 'community' => ['group.search', 'search_query']] as $module => [$route, $key]) {
                $location = $this->actingAs($member)
                    ->get('/search?'.http_build_query(['search' => 'action', 'search_query' => $word, 'search_module' => $module]))
                    ->assertRedirect()
                    ->headers->get('Location');
                parse_str((string) parse_url((string) $location, PHP_URL_QUERY), $query);

                $this->assertSame(route($route), strtok((string) $location, '?'));
                $this->assertSame([$key => $word], $query);
            }
        }

        $this->actingAs($member)->get('/search?search_module=member&search_query[]=x')
            ->assertRedirect(route('member.search'));
    }

    public function test_the_dispatcher_only_knows_its_two_searches(): void
    {
        $member = Member::factory()->create();

        $this->actingAs($member)->get('/search?search_module=diary&search_query=x')->assertNotFound();
        $this->actingAs($member)->get('/search?search_module[]=member')->assertNotFound();
        $this->actingAs($member)->get('/search?search_query=x')->assertNotFound();

        $this->setSnsSetting(Feature::Group->settingKey(), false);
        $this->actingAs($member)->get('/search?search_module=community&search_query=x')->assertNotFound();
    }

    public function test_a_guest_is_sent_to_log_in(): void
    {
        $this->get('/search?search_module=member&search_query=x')->assertRedirect(route('login'));
    }
}
