<?php

declare(strict_types=1);

namespace Tests\Feature\Home;

use App\Models\File;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Support\Feature;
use App\Support\ModernHome;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** docs/internals/home-issues.md, "First steps". */
class HomeFirstStepsTest extends TestCase
{
    use RefreshDatabase;

    private Member $member;

    private Group $group;

    private Profile $field;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-08-28 12:00:00');
        config(['openpne.surface_mode' => 'modern_only']);

        $this->field = Profile::factory()->preset('self_introduction')->create(['form_type' => 'textarea', 'is_disp_config' => true]);
        $this->group = Group::factory()->create();
        $this->member = Member::factory()->create();
    }

    public function test_each_line_goes_once_it_is_done(): void
    {
        $this->assertSame(['picture', 'introduction', 'group'], $this->steps());

        $profile = MemberProfile::factory()->create(['member_id' => $this->member->getKey(), 'profile_id' => $this->field->getKey(), 'value' => '']);
        $this->assertSame(['picture', 'introduction', 'group'], $this->steps());
        $profile->update(['value' => 'Hello']);
        $this->assertSame(['picture', 'group'], $this->steps());

        $this->member->avatar()->create(['file_id' => File::factory()->create()->getKey()]);
        $this->assertSame(['group'], $this->steps());

        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->member->getKey()]);
        $this->assertSame([], $this->steps());
    }

    public function test_a_request_to_join_that_waits_is_the_step_taken(): void
    {
        DB::table('group_join_requests')->insert(['group_id' => $this->group->getKey(), 'member_id' => $this->member->getKey(), 'created_at' => now()]);

        $this->assertSame(['picture', 'introduction'], $this->steps());
    }

    public function test_a_line_there_is_nothing_to_do_with_is_left_out(): void
    {
        $this->field->update(['is_disp_config' => false]);
        $this->assertSame(['picture', 'group'], $this->steps());

        $this->field->update(['is_disp_config' => true, 'form_type' => 'select']);
        $this->assertSame(['picture', 'group'], $this->steps());

        $this->field->delete();
        $this->setSnsSetting(Feature::Group->settingKey(), false);
        $this->assertSame(['picture'], $this->steps());

        $this->setSnsSetting(Feature::Group->settingKey(), true);
        $this->group->delete();
        $this->assertSame(['picture'], $this->steps());
    }

    public function test_a_member_of_more_than_thirty_days_or_of_no_known_date_is_not_new(): void
    {
        Carbon::setTestNow('2026-09-27 12:00:00');
        $this->assertCount(3, $this->steps());
        Carbon::setTestNow('2026-09-27 12:00:01');
        $this->assertSame([], $this->steps());

        DB::table('members')->where('id', $this->member->getKey())->update(['created_at' => null]);
        $this->assertSame([], $this->steps());
    }

    public function test_dismissing_is_for_good_and_for_the_viewer_alone(): void
    {
        $other = Member::factory()->create();
        $this->post('/member/config/first-steps')->assertRedirect('/login');

        $this->actingAs($this->member)->postJson('/member/config/first-steps', ['member_id' => $other->getKey()])->assertNoContent();
        $this->actingAs($this->member)->postJson('/member/config/first-steps')->assertNoContent();

        $this->assertSame([], $this->steps());
        $this->assertSame(1, DB::table('member_preferences')->where('key', 'first_steps')->count());
        $this->member = $other;
        $this->assertCount(3, $this->steps());
    }

    /** The front page is the same for every member, whichever page is home. */
    public function test_the_front_page_never_carries_them(): void
    {
        $this->assertArrayNotHasKey('firstSteps', $this->actingAs($this->member)->get('/')->assertOk()->inertiaProps());

        $this->setSnsSetting(SnsSettingKey::ModernHome, ModernHome::WhatsNew);
        $this->assertCount(3, $this->steps('/'));
        $this->assertArrayNotHasKey('firstSteps', $this->get('/home/latest')->assertOk()->inertiaProps());
    }

    /** @return list<string> */
    private function steps(string $url = '/dashboard'): array
    {
        $props = $this->actingAs($this->member->fresh())->get($url)->assertOk()->inertiaProps();
        $this->assertArrayHasKey('firstSteps', $props);

        return $props['firstSteps'];
    }
}
