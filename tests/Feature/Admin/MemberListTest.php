<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\Items\Profiles;
use App\Admin\Settings\Screens\RegistrationSettings;
use App\Features\Block\Actions\BlockMember;
use App\Features\Member\Export\MemberCsv;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Tests\TestCase;

class MemberListTest extends TestCase
{
    use RefreshDatabase;

    private Member $primary;

    private Member $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->primary = Member::factory()->create(['id' => 1, 'name' => 'Primary', 'email' => 'primary@example.test']);
        $this->admin = Member::factory()->administrator()->create(['name' => 'Admin', 'email' => 'admin@example.test']);
        $this->freezeSecond();
        $this->actingAsAdmin($this->admin);
    }

    public function test_search_matches_every_word_in_id_name_or_address(): void
    {
        $hanako = Member::factory()->create(['name' => '山田 花子', 'email' => 'hanako@example.test']);
        $taro = Member::factory()->create(['name' => '山田 太郎', 'email' => 'taro@example.test']);

        $this->assertSame([$taro->id, $hanako->id], $this->ids('q=山田'));
        $this->assertSame([$hanako->id], $this->ids('q=山田　hanako@'));
        $this->assertSame([$taro->id], $this->ids('q='.$taro->id));
        $this->assertSame([], $this->ids('q=%25'));

        $john = Member::factory()->create(['name' => 'John Smith', 'email' => 'john@example.test']);
        $smith = Member::factory()->create(['name' => 'Smith John', 'email' => 'smith@example.test']);
        $this->assertSame([$smith->id, $john->id], $this->ids('q=John Smith'));
        $this->assertSame([$john->id], $this->ids('q="John Smith" john@'));
        $this->assertSame([], $this->ids('q="John'));
    }

    public function test_filters_and_sorts_and_ignores_what_it_does_not_know(): void
    {
        $rejected = Member::factory()->create(['name' => 'Zed', 'is_login_rejected' => true]);

        $this->assertSame([$this->admin->id], $this->ids('administrator=1'));
        $this->assertSame([$rejected->id, 1], $this->ids('administrator=0'));
        $this->assertSame([$rejected->id], $this->ids('login_rejected=1'));
        $this->assertSame([1], $this->ids('member=1'));
        $this->assertSame([1, $this->admin->id, $rejected->id], $this->ids('sort=id'));
        $this->assertSame([$rejected->id, 1, $this->admin->id], $this->ids('sort=-name'));
        $this->assertSame([$rejected->id, $this->admin->id, 1], $this->ids('sort=password&administrator=maybe&q[]=x'));
    }

    public function test_a_row_leads_to_the_profile_unless_that_member_blocks_the_administrator(): void
    {
        app(BlockMember::class)($this->primary, $this->admin);

        $this->get('/admin/members')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('list.rows.0.profileUrl', route('member.profile.show', $this->admin))
            ->where('list.rows.1.profileUrl', null));
        $this->get(route('member.profile.show', $this->primary))->assertNotFound();
    }

    public function test_ai_accounts_are_narrowed_to_and_name_their_owner(): void
    {
        $ai = Member::factory()->aiAccount($this->primary)->create();

        $this->assertSame([$ai->id], $this->ids('ai_account=1'));
        $this->assertSame([$this->admin->id, 1], $this->ids('ai_account=0'));
        $this->get('/admin/members')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('list.rows.0.aiOwner', 'Primary (ID: 1)')
            ->where('list.rows.1.aiOwner', null));
    }

    public function test_a_page_past_the_end_shows_the_last_one_and_the_queries_do_not_grow_with_the_rows(): void
    {
        $this->ids('');
        $count = $this->queriesOf(fn () => $this->ids(''));
        Member::factory()->count(30)->create();

        $this->assertSame($count, $this->queriesOf(fn () => $this->ids('')));
        $this->assertCount(7, $this->ids('page=9'));
    }

    public function test_the_primary_member_is_not_offered_withdrawal_nor_an_administrator_either_that_or_rejection(): void
    {
        $member = Member::factory()->create();
        $other = $this->createAdmin();
        $offered = array_column($this->rows(''), 'operations', 'id');

        $this->assertSame(['grant-administrator', 'reject-login'], $offered[1]);
        $this->assertSame([], $offered[$this->admin->id]);
        $this->assertSame(['revoke-administrator'], $offered[$other->id]);
        $this->assertSame(['grant-administrator', 'reject-login', 'withdraw'], $offered[$member->id]);
    }

    public function test_the_role_is_offered_only_to_a_member_who_can_hold_it(): void
    {
        $rejected = Member::factory()->create(['is_login_rejected' => true]);
        $ai = Member::factory()->aiAccount($rejected)->create();
        $offered = array_column($this->rows(''), 'operations', 'id');

        $this->assertSame(['allow-login', 'withdraw'], $offered[$rejected->id]);
        $this->assertNotContains('grant-administrator', $offered[$ai->id]);
    }

    public function test_a_second_factor_shows_and_can_be_removed_whoever_holds_it_but_the_actor(): void
    {
        $pending = Member::factory()->create();
        app(EnableTwoFactorAuthentication::class)($pending, force: true); // secret written, never confirmed
        $keyed = Member::factory()->create(['is_login_rejected' => true]);
        $keyed->passkeys()->create(['name' => 'phone', 'credential_id' => 'AbC', 'credential' => []]);
        $other = Member::factory()->administrator()->create();
        foreach ([$this->primary, $this->admin, $other] as $member) {
            app(EnableTwoFactorAuthentication::class)($member, force: true);
            $member->forceFill(['two_factor_confirmed_at' => now()])->save();
        }

        $rows = array_column($this->rows(''), null, 'id');
        foreach ([[$pending, false, false], [$keyed, true, true], [$other, true, true], [$this->primary, true, true], [$this->admin, true, false]] as [$member, $held, $offered]) {
            $this->assertSame($held, $rows[$member->id]['hasTwoFactor']);
            $this->assertSame($offered, in_array('remove-second-factor', $rows[$member->id]['operations'], true));
        }
    }

    public function test_a_row_tells_when_a_member_came_in_and_who_invited_them(): void
    {
        $inviter = Member::factory()->create(['name' => 'Ivy']);
        $member = Member::factory()->create(['last_login_at' => '2036-08-10 09:05:30', 'inviter_id' => $inviter->id, 'email' => null]);

        $rows = $this->rows('sort=-last_login_at');
        $row = $rows[0];

        $this->assertSame([$member->id, null, 'Ivy (ID: '.$inviter->id.')'], [$row['id'], $row['email'], $row['inviter']]);
        $this->assertSame('2036-08-10 09:05', $row['lastLoginAt']);
        $this->assertNull(array_column($rows, 'lastLoginAt', 'id')[$inviter->id]);
        $this->assertSame([$member->id], array_slice($this->ids('sort=last_login_at'), -1));
    }

    /** The search box and the address of a page take anything. */
    public function test_odd_values_in_the_address_break_nothing(): void
    {
        foreach (['q=%FF', 'q=a%00b', 'q=99999999999999999999999', 'member=x1', 'member=99999999999999999999999'] as $query) {
            $this->assertSame([], $this->ids($query), $query);
        }
        foreach (['q=%00', 'member[]=1', 'administrator[]=1', 'sort[]=id', 'page=-1', 'page=x', 'page[]=2'] as $query) {
            $this->assertCount(2, $this->ids($query), $query);
        }
    }

    public function test_the_head_leads_to_the_screens_that_decide_who_joins_and_what_is_asked(): void
    {
        $this->get('/admin/members')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('members', false)
            ->where('title', __('Member list'))
            ->where('links.0.url', RegistrationSettings::getUrl())
            ->where('links.0.inApp', true)
            ->where('links.1.url', Profiles::getUrl())
            ->where('links.1.inApp', true)
            ->where('export', ['url' => route('admin.members.export'), 'maxSelected' => MemberCsv::MAX_SELECTED])
            ->etc());
    }

    /** @return list<int> */
    private function ids(string $query): array
    {
        return array_column($this->rows($query), 'id');
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $query): array
    {
        $rows = [];
        $this->get('/admin/members?'.$query)->assertOk()->assertInertia(function (AssertableInertia $page) use (&$rows): void {
            $rows = $page->toArray()['props']['list']['rows'];
        });

        return $rows;
    }

    private function queriesOf(callable $run): int
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $run();

        return count(DB::getQueryLog());
    }
}
