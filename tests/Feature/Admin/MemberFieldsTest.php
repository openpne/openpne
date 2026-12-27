<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\AdminOperation;
use App\Models\Member;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MemberFieldsTest extends TestCase
{
    use RefreshDatabase;

    private Member $member;

    private Profile $open;

    private Profile $closed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->actingAsAdmin();
        $this->member = Member::factory()->create(['name' => 'Hanako']);
        $this->open = Profile::factory()->create(['form_type' => 'input', 'is_admin_editable' => true, 'is_edit_public_flag' => true, 'default_visibility' => Visibility::Members]);
        $this->closed = Profile::factory()->create(['form_type' => 'input', 'is_edit_public_flag' => true]);
        foreach ([$this->open, $this->closed] as $profile) {
            MemberProfile::factory()->create(['member_id' => $this->member->id, 'profile_id' => $profile->id, 'value' => 'before', 'visibility' => Visibility::Private]);
        }
    }

    private function valueOf(Member $member, Profile $profile): ?string
    {
        return $member->memberProfiles()->where('profile_id', $profile->id)->value('value');
    }

    public function test_the_form_holds_only_the_items_open_to_administrators(): void
    {
        $this->get("/admin/members/{$this->member->id}/edit")->assertInertia(fn (Assert $page) => $page
            ->component('member-fields', false)->has('fields', 1)->where('fields.0.id', $this->open->id)->where('values.field_'.$this->open->id, 'before'));
    }

    public function test_an_edit_keeps_the_audience_tells_the_member_and_is_recorded_without_the_value(): void
    {
        $this->post("/admin/members/{$this->member->id}/fields", ['field_'.$this->open->id => 'after'])->assertSessionHasNoErrors();

        $row = $this->member->memberProfiles()->where('profile_id', $this->open->id)->sole();
        $this->assertSame(['after', Visibility::Private], [$row->value, $row->visibility]);
        $this->assertSame([$this->open->id], $this->member->notifications()->sole()->data['profile_ids']);
        $record = AdminOperation::query()->sole();
        $this->assertSame($this->member->id, $record->member_id);
        $this->assertStringNotContainsString('after', json_encode($record->details));
    }

    public function test_an_item_not_open_to_administrators_is_left_as_it_is(): void
    {
        $this->post("/admin/members/{$this->member->id}/fields", ['field_'.$this->closed->id => 'after']);

        $this->assertSame('before', $this->valueOf($this->member, $this->closed));
        $this->assertSame(0, $this->member->notifications()->count());
    }

    public function test_a_save_that_changes_nothing_tells_nobody(): void
    {
        $this->post("/admin/members/{$this->member->id}/fields", ['field_'.$this->open->id => 'before']);

        $this->assertSame(0, $this->member->notifications()->count());
        $this->assertSame(0, AdminOperation::query()->count());
    }

    public function test_one_value_is_given_to_the_members_chosen_and_to_nobody_else(): void
    {
        [$other, $left] = Member::factory()->count(2)->create()->all();

        $this->post('/admin/members/fields', ['ids' => [$this->member->id, $other->id], 'field_'.$this->open->id => 'Sales'])->assertSessionHasNoErrors();

        $this->assertSame(['Sales', 'Sales', null], [$this->valueOf($this->member, $this->open), $this->valueOf($other, $this->open), $this->valueOf($left, $this->open)]);
        $this->assertSame(2, AdminOperation::query()->sole()->details['count']);
        $this->post('/admin/members/fields', ['ids' => [$left->id], 'field_'.$this->closed->id => 'x'])->assertStatus(422);
    }
}
