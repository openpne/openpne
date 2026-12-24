<?php

declare(strict_types=1);

namespace Tests\Feature\AdminNext;

use App\Auth\AdminEntry;
use App\Features\Member\Actions\GrantAdministrator;
use App\Http\Middleware\LoadAdminRealmInFull;
use App\Models\AdminOperation;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MemberListTest extends TestCase
{
    use RefreshDatabase;

    private const VISIT = ['X-Inertia' => 'true', LoadAdminRealmInFull::ADMIN_APP => '1'];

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

    public function test_a_page_past_the_end_shows_the_last_one_and_the_queries_do_not_grow_with_the_rows(): void
    {
        $this->ids('');
        $count = $this->queriesOf(fn () => $this->ids(''));
        Member::factory()->count(30)->create();

        $this->assertSame($count, $this->queriesOf(fn () => $this->ids('')));
        $this->assertCount(7, $this->ids('page=9'));
    }

    public function test_the_primary_member_and_administrators_are_offered_neither_withdrawal_nor_rejection(): void
    {
        $member = Member::factory()->create();
        $other = $this->createAdmin();
        $offered = array_column($this->rows(''), 'operations', 'id');

        $this->assertSame(['grant-administrator'], $offered[1]);
        $this->assertSame([], $offered[$this->admin->id]);
        $this->assertSame(['revoke-administrator'], $offered[$other->id]);
        $this->assertSame(['grant-administrator', 'reject-login', 'withdraw'], $offered[$member->id]);

        // Nor does asking without being offered do it.
        foreach ([1, $other->id] as $id) {
            foreach (['reject-login', 'withdraw'] as $operation) {
                $this->operate($id, $operation)->assertSessionHas('error');
            }
        }
        $this->operate($this->admin->id, 'revoke-administrator')->assertSessionHas('error');
        $this->assertDatabaseCount('members', 4);
        $this->assertDatabaseMissing('members', ['is_login_rejected' => true]);
        $this->assertTrue($this->admin->fresh()->isAdministrator());
    }

    /** @return array<string, array{string}> */
    public static function operations(): array
    {
        return [
            'grant' => ['grant-administrator'],
            'reject' => ['reject-login'],
            'withdraw' => ['withdraw'],
        ];
    }

    #[DataProvider('operations')]
    public function test_an_operation_is_carried_out_and_recorded_once(string $operation): void
    {
        $member = Member::factory()->create();

        $this->operate($member->id, $operation)->assertSessionHas('status')->assertSessionMissing('error');

        $row = AdminOperation::query()->sole();
        $this->assertSame($member->id, (int) $row->member_id);
        $after = $member->fresh();
        match ($operation) {
            'grant-administrator' => $this->assertTrue($after->isAdministrator()),
            'reject-login' => $this->assertTrue((bool) $after->is_login_rejected),
            'withdraw' => $this->assertNull($after),
        };
    }

    public function test_a_second_factor_is_removed_after_a_recent_proof_only(): void
    {
        Notification::fake();
        $member = Member::factory()->create();
        app(EnableTwoFactorAuthentication::class)($member);
        $member->forceFill(['two_factor_confirmed_at' => now()])->save();

        $this->get('/admin/next/members')->assertInertia(fn (AssertableInertia $page) => $page->where('provenRecently', true));
        $this->travel(16)->minutes();
        $this->get('/admin/next/members')->assertInertia(fn (AssertableInertia $page) => $page->where('provenRecently', false));

        $entry = route('member.admin_entry', ['again' => 1]);
        foreach (['remove-second-factor', 'grant-administrator'] as $operation) {
            $this->post("/admin/next/members/{$member->id}/{$operation}", [], self::VISIT)->assertStatus(409)->assertHeader('X-Inertia-Location', $entry);
        }
        $this->assertSame(url('/admin/next/members'), session('url.intended'));
        $this->assertTrue($member->fresh()->holdsSecondFactor());
        $this->assertFalse($member->fresh()->isAdministrator());

        AdminEntry::stamp($this->app['session.store'], $this->admin);
        $this->operate($member->id, 'remove-second-factor')->assertSessionHas('status');
        $this->assertFalse($member->fresh()->holdsSecondFactor());
    }

    public function test_a_member_made_administrator_meanwhile_is_not_withdrawn(): void
    {
        $member = Member::factory()->create();
        app(GrantAdministrator::class)($member->fresh(), $this->admin);

        $this->operate($member->id, 'withdraw')->assertSessionHas('error');
        $this->assertModelExists($member);
    }

    private function operate(int $id, string $operation): TestResponse
    {
        session()->forget(['status', 'error']);

        return $this->from('/admin/next/members')->post("/admin/next/members/{$id}/{$operation}");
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
        $this->get('/admin/next/members?'.$query)->assertOk()->assertInertia(function (AssertableInertia $page) use (&$rows): void {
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
