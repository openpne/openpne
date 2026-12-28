<?php

declare(strict_types=1);

namespace Tests\Feature\Group;

use App\Features\AiAccount\OwnerDisclosure;
use App\Features\Group\GroupRole;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Member\Actions\WithdrawMember;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** docs/internals/group-boards.md, "AI accounts leave with their owner". */
class AiAccountsLeaveWithOwnerTest extends TestCase
{
    use RefreshDatabase;

    private Group $group;

    private Member $admin;

    private Member $owner;

    private Member $ai;

    protected function setUp(): void
    {
        parent::setUp();

        $this->group = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        [$this->admin, $this->owner] = Member::factory()->count(2)->create()->all();
        $this->ai = Member::factory()->aiAccount($this->owner)->create(['name' => 'Helper']);
        $this->seat($this->admin, 'admin');
        $this->seat($this->owner);
    }

    /** @return array<string, array{string}> */
    public static function ways(): array
    {
        return ['leaving' => ['quit'], 'being dropped' => ['drop']];
    }

    #[DataProvider('ways')]
    public function test_they_leave_a_members_only_group_and_others_stay(string $way): void
    {
        $this->seat($this->ai, 'subAdmin');
        $others = Member::factory()->aiAccount($this->admin)->create();
        $this->seat($others);
        $elsewhere = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        GroupMember::factory()->create(['group_id' => $elsewhere->getKey(), 'member_id' => $this->ai->getKey()]);
        $this->group->forceFill(['pending_admin_member_id' => $this->ai->getKey(), 'pending_admin_note' => 'Please'])->save();

        $this->take($way);

        $this->assertSame([$this->admin->getKey(), $others->getKey()], $this->seated());
        $this->assertSame([null, null], [$this->group->fresh()->pending_admin_member_id, $this->group->fresh()->pending_admin_note]);
        $this->assertTrue($elsewhere->members()->where('member_id', $this->ai->getKey())->exists());
    }

    #[DataProvider('ways')]
    public function test_they_stay_where_every_member_reads(string $way): void
    {
        $this->seat($this->ai);
        $this->group->update(['topic_read_access' => TopicReadAccess::Everyone]);
        $this->assertNamed([]);

        $this->take($way);

        $this->assertSame([$this->admin->getKey(), $this->ai->getKey()], $this->seated());
    }

    public function test_one_that_is_the_admin_stays(): void
    {
        $this->group->members()->where('member_id', $this->admin->getKey())->delete();
        $this->seat($this->ai, 'admin');

        $this->take('quit');

        $this->assertSame([$this->ai->getKey()], $this->seated());
    }

    public function test_a_person_succeeds_an_admin_who_withdraws_before_an_older_ai_account(): void
    {
        $this->group->members()->delete();
        $this->seat($admin = Member::factory()->create(), 'admin');
        $this->seat($this->ai);
        $this->seat($this->owner);

        app(WithdrawMember::class)($admin);

        $this->assertSame([$this->owner->getKey()], $this->group->members()->where('role', GroupRole::Admin)->pluck('member_id')->all());
    }

    public function test_one_leaving_alone_leaves_its_owner_in(): void
    {
        $this->seat($this->ai);

        $this->actingAs($this->owner)->post("/member/config/ai/{$this->ai->getKey()}/groups/{$this->group->getKey()}/quit")->assertSessionHas('status');

        $this->assertSame([$this->admin->getKey(), $this->owner->getKey()], $this->seated());
    }

    public function test_the_question_names_them_on_both_surfaces(): void
    {
        $this->seat($this->ai);
        $this->assertNamed(['Helper']);

        config(['openpne.surface_mode' => 'classic_only']);
        $this->actingAs($this->owner)->get(route('group.quit.show', ['group' => $this->group]))->assertSee('Your AI accounts leave with you: Helper');
        $drop = route('group.members.drop.show', ['group' => $this->group, 'member_id' => $this->owner->getKey()]);
        $this->actingAs($this->admin)->get($drop)->assertSee('Their AI accounts are dropped too: Helper');
        $this->actingAs($this->admin)->get(route('group.members.drop.show', ['group' => $this->group, 'member_id' => $this->ai->getKey()]))->assertOk()->assertDontSee('AI accounts are');

        // Whose account it is does not come out here before profiles say it.
        DB::table('sns_settings')->insert(['key' => OwnerDisclosure::SHOWN_FROM_KEY, 'value' => now()->addDay()->toIso8601String()]);
        $this->actingAs($this->admin)->get($drop)->assertOk()->assertDontSee('AI accounts are');
    }

    public function test_closing_a_group_names_those_whose_owner_is_not_in_it(): void
    {
        $this->group->update(['topic_read_access' => TopicReadAccess::Everyone]);
        $this->seat($this->ai);
        $this->seat(Member::factory()->aiAccount($this->admin)->create(['name' => 'Beside its owner']));

        $this->assertSame('Group settings saved.', $this->saveAs(TopicReadAccess::MembersOnly));

        $this->group->refresh()->update(['topic_read_access' => TopicReadAccess::Everyone]);
        $this->take('drop');
        $this->assertSame('Group settings saved.', $this->saveAs(TopicReadAccess::Everyone));
        $said = $this->saveAs(TopicReadAccess::MembersOnly);
        $this->assertStringContainsString('go on reading it: Helper. If', $said);
        // It is in the group all the same, and saving once more is not closing it.
        $this->assertContains($this->ai->getKey(), $this->seated());
        $this->assertSame('Group settings saved.', $this->saveAs(TopicReadAccess::MembersOnly));
    }

    private function saveAs(TopicReadAccess $access): string
    {
        $this->actingAs($this->admin)->post('/groups/edit?id='.$this->group->getKey(), [
            'name' => $this->group->name, 'description' => 'About', 'register_policy' => 'open', 'topic_read_access' => $access->slug(), 'topic_post_authority' => 'members',
        ])->assertSessionHasNoErrors()->assertSessionHas('status');

        return (string) session('status');
    }

    /** @param  list<string>  $names  as Modern's two pages have them */
    private function assertNamed(array $names): void
    {
        config(['openpne.surface_mode' => 'modern_only']);
        $this->actingAs($this->owner)->get("/groups/{$this->group->getKey()}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('leavingAiAccounts', $names));
        $this->actingAs($this->admin)->get("/groups/{$this->group->getKey()}/members/manage")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('leavingAiAccounts', $names === [] ? [] : [$this->owner->getKey() => $names]));
    }

    private function take(string $way): void
    {
        [$by, $fields] = $way === 'quit' ? [$this->owner, []] : [$this->admin, ['member_id' => $this->owner->getKey()]];
        $this->actingAs($by)->post("/groups/{$this->group->getKey()}/".($way === 'quit' ? 'quit' : 'members/drop'), $fields)->assertSessionHas('status');
    }

    private function seat(Member $member, ?string $role = null): void
    {
        $factory = GroupMember::factory();
        ($role === null ? $factory : $factory->{$role}())->create(['group_id' => $this->group->getKey(), 'member_id' => $member->getKey()]);
    }

    /** @return list<int> */
    private function seated(): array
    {
        return $this->group->members()->orderBy('id')->pluck('member_id')->map(intval(...))->all();
    }
}
