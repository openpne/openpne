<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\GroupCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GroupCategoryItemsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->actingAsAdmin();
    }

    public function test_adds_one_after_the_others_and_changes_it(): void
    {
        GroupCategory::factory()->create(['sort_order' => 5000]);

        $this->post('/admin/group-categories', ['name' => 'Sports', 'is_allow_member_group' => false])->assertSessionHasNoErrors()->assertRedirect(url('/admin/group-categories'));
        $category = GroupCategory::where('name', 'Sports')->sole();
        $this->assertFalse($category->is_allow_member_group);
        $this->assertSame(5010, $category->sort_order);

        // The name as another administrator has set it since stays.
        $category->update(['name' => 'Music']);
        $this->post("/admin/group-categories/{$category->id}", ['is_allow_member_group' => true])->assertSessionHasNoErrors();
        $this->assertSame(['Music', true], [$category->refresh()->name, $category->is_allow_member_group]);
        $this->assertSame(['item.created', 'item.updated'], DB::table('admin_operations')->where('subject', 'group_category')->orderBy('id')->pluck('operation')->all());
    }

    public function test_refuses_no_name_and_one_too_long(): void
    {
        $this->post('/admin/group-categories', ['name' => ' '])->assertSessionHasErrors('name');
        $this->post('/admin/group-categories', ['name' => str_repeat('あ', 65)])->assertSessionHasErrors('name');
        $this->post('/admin/group-categories', ['name' => ['x']])->assertSessionHasErrors('name');
    }
}
