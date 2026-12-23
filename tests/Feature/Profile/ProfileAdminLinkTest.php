<?php

declare(strict_types=1);

namespace Tests\Feature\Profile;

use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\Members\Pages\ListMembers;
use App\Models\Member;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** See docs/internals/administrators.md, "Links between the realms". */
class ProfileAdminLinkTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function surfaces(): array
    {
        return ['Classic' => ['classic_default'], 'Modern' => ['modern_default']];
    }

    #[DataProvider('surfaces')]
    public function test_only_an_administrator_viewing_another_member_is_linked_to_the_panel(string $mode): void
    {
        config(['openpne.surface_mode' => $mode]);
        $owner = Member::factory()->create();
        $admin = Member::factory()->administrator()->create();

        $this->actingAs($admin, 'member');
        $this->assertLink($mode, $owner, MemberResource::urlFor($owner));
        $this->assertLink($mode, $admin, null);

        foreach ([[], ['admin_granted_at' => now(), 'is_login_rejected' => true]] as $state) {
            $this->actingAs(Member::factory()->create($state), 'member');
            $this->assertLink($mode, $owner, null);
        }
    }

    private function assertLink(string $mode, Member $owner, ?string $url): void
    {
        $page = $this->get("/member/{$owner->getKey()}")->assertOk();
        if ($mode === 'modern_default') {
            $page->assertInertia(fn (AssertableInertia $inertia) => $inertia->component('member/show')->where('profile.adminUrl', $url)->etc());
        } elseif ($url === null) {
            $page->assertDontSee('memberAdminLink', false);
        } else {
            $page->assertSee('<a href="'.e($url).'">'.e(__('Open in the admin panel')).'</a>', false);
        }
    }

    public function test_the_link_lists_that_member_alone_and_the_filter_can_be_cleared(): void
    {
        $owner = Member::factory()->create();
        // Matched by a search for the owner's id, which is why the link filters instead.
        $namesake = Member::factory()->create(['name' => 'No. '.$owner->getKey()]);
        $this->actingAsAdmin();
        Filament::setCurrentPanel('admin');
        parse_str((string) parse_url(MemberResource::urlFor($owner), PHP_URL_QUERY), $query);

        Livewire::withQueryParams($query)->test(ListMembers::class)
            ->assertCanSeeTableRecords([$owner])
            ->assertCountTableRecords(1)
            ->assertSee('ID: '.$owner->getKey())
            ->call('removeTableFilters')
            ->assertCanSeeTableRecords([$owner, $namesake]);
    }

    public function test_a_malformed_filter_breaks_nothing(): void
    {
        $member = Member::factory()->create();
        $this->actingAsAdmin();
        Filament::setCurrentPanel('admin');

        Livewire::withQueryParams(['filters' => ['member' => ['id' => 'x1']]])->test(ListMembers::class)->assertCountTableRecords(0);
        Livewire::withQueryParams(['filters' => ['member' => ['id' => ['1']]]])->test(ListMembers::class)->assertCanSeeTableRecords([$member]);
        Livewire::withQueryParams(['filters' => ['member' => 'x']])->test(ListMembers::class)->assertSuccessful();
    }

    public function test_the_link_survives_the_panels_entry(): void
    {
        $admin = Member::factory()->administrator()->create();
        $url = MemberResource::urlFor(Member::factory()->create());

        $this->actingAs($admin, 'member')->get($url)->assertRedirect(route('member.admin_entry'));

        $this->assertSame(urldecode($url), urldecode((string) session('url.intended')));
    }
}
