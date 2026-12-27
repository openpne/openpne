<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\AdminApp;
use App\Admin\ClassicAppearance;
use App\Admin\Items\ItemsScreen;
use App\Features\AdminOperations\AdminOperationType;
use App\Models\AdminOperation;
use App\Models\BannerImage;
use App\Models\Gadget;
use App\Models\GroupCategory;
use App\Models\Member;
use App\Models\Navigation;
use App\Models\Profile;
use App\Models\SiteReaction;
use App\Models\Sticker;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** What every {@see ItemsScreen} does, whatever its items are. */
class ItemsScreensTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        config(['openpne.surface_mode' => 'classic_default']);
        $this->actingAsAdmin();
    }

    /** @return array<string, array{string}> OpenPNE's own: a screen of a site's own has its tests beside it */
    public static function screens(): array
    {
        $own = array_keys(array_filter(AdminApp::items(), static fn (string $screen): bool => str_starts_with($screen, 'App\\Admin\\')));

        return array_map(static fn (string $slug): array => [$slug], array_combine($own, $own));
    }

    /** @return array<string, array{string}> */
    public static function orderedScreens(): array
    {
        return array_filter(self::screens(), static fn (array $case): bool => AdminApp::items()[$case[0]]::ORDERED);
    }

    /** @return list<Model> three in the order of the list */
    private function three(string $slug): array
    {
        AdminApp::items()[$slug]::model()::query()->delete();

        return array_map(static fn (int $n): Model => match ($slug) {
            'navigations' => Navigation::create(['type' => 'default', 'uri' => "/{$n}", 'sort_order' => $n * 10]),
            'gadgets' => Gadget::create(['context' => 'home', 'zone' => 'contents', 'name' => 'freeArea', 'sort_order' => $n * 10]),
            'banner-images' => BannerImage::factory()->create(),
            'profiles' => Profile::factory()->create(['sort_order' => $n * 10]),
            'group-categories' => GroupCategory::factory()->create(['sort_order' => $n * 10]),
            'site-reactions' => SiteReaction::factory()->create(['sort_order' => $n * 10]),
            'site-stickers' => Sticker::factory()->create(['sort_order' => $n * 10]),
        }, [1, 2, 3]);
    }

    /** @return list<int> as the list shows them */
    private function listed(string $slug): array
    {
        $ids = [];
        $this->get("/admin/{$slug}")->assertOk()->assertInertia(function (AssertableInertia $page) use (&$ids): void {
            $ids = array_column(array_merge(...array_column($page->toArray()['props']['groups'], 'items')), 'id');
        });

        return $ids;
    }

    #[DataProvider('screens')]
    public function test_the_list_and_both_forms_open(string $slug): void
    {
        [$first, $second, $third] = $this->three($slug);

        $this->assertSame([$first->id, $second->id, $third->id], $this->listed($slug));
        $this->get("/admin/{$slug}/create")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('isNew', true));
        $this->get("/admin/{$slug}/{$first->id}/edit")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('isNew', false)
            ->where('saveUrl', url("/admin/{$slug}/{$first->id}")));
        $this->get("/admin/{$slug}/999999/edit")->assertNotFound();
    }

    #[DataProvider('screens')]
    public function test_a_member_without_the_role_reaches_none_of_it(string $slug): void
    {
        $item = $this->three($slug)[0];
        $this->actingAs(Member::factory()->create(), 'member');

        $this->get("/admin/{$slug}")->assertForbidden();
        $this->get("/admin/{$slug}/create")->assertForbidden();
        $this->post("/admin/{$slug}")->assertForbidden();
        $this->post("/admin/{$slug}/{$item->id}")->assertForbidden();
        $this->put("/admin/{$slug}/order", ['ids' => [$item->id]])->assertForbidden();
        $this->put("/admin/{$slug}/{$item->id}/enabled", ['enabled' => false])->assertForbidden();
        $this->delete("/admin/{$slug}/{$item->id}")->assertForbidden();
        $this->assertModelExists($item);
    }

    #[DataProvider('orderedScreens')]
    public function test_an_order_is_kept_and_forgives_what_changed_since_the_list_was_drawn(string $slug): void
    {
        [$first, $second, $third] = $this->three($slug);

        $this->put("/admin/{$slug}/order", ['ids' => [$third->id, $first->id, $second->id]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([$third->id, $first->id, $second->id], $this->listed($slug));

        // Two of the three as another page still knew them, and one deleted since.
        $this->put("/admin/{$slug}/order", ['ids' => [$second->id, 999999, $third->id]])->assertRedirect();
        $this->assertSame([$second->id, $third->id, $first->id], $this->listed($slug));

        $this->put("/admin/{$slug}/order", ['ids' => [999999]])->assertRedirect();
        $this->assertSame([$second->id, $third->id, $first->id], $this->listed($slug));
        $this->put("/admin/{$slug}/order", ['ids' => 'x'])->assertSessionHasErrors('ids');
    }

    #[DataProvider('screens')]
    public function test_a_delete_is_recorded_once(string $slug): void
    {
        [$first] = $this->three($slug);
        AdminOperation::query()->delete();

        $this->delete("/admin/{$slug}/{$first->id}")->assertRedirect();
        $this->assertModelMissing($first);
        $this->assertSame([AdminOperationType::ItemDeleted], AdminOperation::query()->pluck('operation')->all());

        // By a second press, or from the list of another administrator.
        $this->delete("/admin/{$slug}/{$first->id}")->assertRedirect(url("/admin/{$slug}"));
        $this->assertDatabaseCount('admin_operations', 1);
    }

    #[DataProvider('screens')]
    public function test_a_classic_screen_is_closed_on_a_site_without_classic(string $slug): void
    {
        config(['openpne.surface_mode' => 'modern_only']);
        $item = $this->three($slug)[0];
        $isClassic = in_array(ClassicAppearance::class, class_uses(AdminApp::items()[$slug]), true);
        $status = $isClassic ? 403 : 200;

        $this->get("/admin/{$slug}")->assertStatus($status);
        $this->get("/admin/{$slug}/create")->assertStatus($status);
        $this->get("/admin/{$slug}/{$item->id}/edit")->assertStatus($status);
        if ($isClassic) {
            $this->delete("/admin/{$slug}/{$item->id}")->assertForbidden();
            $this->assertModelExists($item);
        }
        $this->get('/admin/diary-settings')->assertInertia(fn (AssertableInertia $page) => $this->assertSame(
            ! $isClassic,
            str_contains(json_encode($page->toArray()['props']['navigation'], JSON_UNESCAPED_SLASHES), '"'.url("/admin/{$slug}").'"'),
        ));
    }
}
