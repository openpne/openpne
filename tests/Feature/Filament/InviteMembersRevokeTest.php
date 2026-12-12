<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Features\Auth\Actions\RevokeRegistrationLink;
use App\Features\Auth\MemberCapacity;
use App\Features\Auth\RegistrationTokenSource;
use App\Filament\Pages\InviteMembers;
use App\Models\AdminRoleInvite;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Support\SnsSettingKey;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CapturesSecurityLog;
use Tests\TestCase;

class InviteMembersRevokeTest extends TestCase
{
    use CapturesSecurityLog;
    use RefreshDatabase;

    private Member $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $this->admin = $this->createAdmin();
        $this->actingAsAdmin($this->admin);
        $this->captureSecurityLog();
    }

    public function test_the_list_shows_live_links_of_every_kind_but_administrator_invites(): void
    {
        $inviter = Member::factory()->create(['name' => 'Inviting Member']);
        $self = $this->link('self@example.com', RegistrationTokenSource::Selfservice);
        $member = $this->link('member@example.com', RegistrationTokenSource::MemberInvite, $inviter);
        $admin = $this->link('admin@example.com', RegistrationTokenSource::AdminInvite);
        $role = $this->link('role@example.com', RegistrationTokenSource::AdminRoleInvite);
        $expired = $this->link('old@example.com', RegistrationTokenSource::AdminInvite, createdAt: now()->subMinutes($this->ttl() + 1));
        // The grant is keyed by address, so a plain re-invite of a role-invited address stays off the list too.
        $marked = $this->link('marked@example.com', RegistrationTokenSource::AdminInvite);
        $this->roleInvite('marked@example.com');

        Livewire::test(InviteMembers::class)
            ->assertCanSeeTableRecords([$self, $member, $admin])
            ->assertCanNotSeeTableRecords([$role, $expired, $marked])
            ->assertSee('Inviting Member')
            ->assertSee(__('Expires :time', ['time' => $admin->created_at->copy()->addMinutes($this->ttl())->format('Y-m-d H:i')]))
            ->assertDontSee($member->token);
    }

    public function test_revoking_a_row_removes_the_link_frees_its_seat_and_logs_it(): void
    {
        $link = $this->link('a@example.com', RegistrationTokenSource::AdminInvite);
        $this->assertSame(1, app(MemberCapacity::class)->pending());

        Livewire::test(InviteMembers::class)
            ->callAction(TestAction::make('revoke')->table($link))
            ->assertNotified(__('The link was revoked'));

        $this->assertModelMissing($link);
        $this->assertSame(0, app(MemberCapacity::class)->pending());
        $records = $this->securityRecords('registration.link_revoked');
        $this->assertCount(1, $records);
        $this->assertSame(['token_id' => (string) $link->getKey(), 'actor' => (string) $this->admin->getKey()], array_intersect_key($records[0]['context'], ['token_id' => 0, 'actor' => 0]));
        $this->assertStringNotContainsString('a@example.com', json_encode($records[0]['context'], JSON_THROW_ON_ERROR));
    }

    /** A click on a row that left the list since it was drawn opens nothing; the redraw drops the row. */
    public function test_a_row_gone_before_the_click_is_not_reported_as_revoked(): void
    {
        $link = $this->link('a@example.com', RegistrationTokenSource::AdminInvite);
        $page = Livewire::test(InviteMembers::class);
        $link->delete(); // registered meanwhile

        $page->call('mountAction', 'revoke', [], ['table' => true, 'recordKey' => (string) $link->getKey()])
            ->assertHasNoErrors()
            ->assertCanNotSeeTableRecords([$link]);
        $this->assertSame([], $page->instance()->mountedActions);
    }

    public function test_a_row_gone_while_the_confirmation_is_open_is_not_reported_as_revoked(): void
    {
        $link = $this->link('a@example.com', RegistrationTokenSource::AdminInvite);
        $page = Livewire::test(InviteMembers::class)
            ->call('mountAction', 'revoke', [], ['table' => true, 'recordKey' => (string) $link->getKey()]);
        $link->delete();

        $page->call('callMountedAction')
            ->assertNotNotified(__('The link was revoked'));
        $this->assertSame([], $this->revokedLog());
    }

    public function test_a_row_out_of_reach_by_the_time_the_revoke_runs_asks_for_a_refresh(): void
    {
        $link = $this->link('a@example.com', RegistrationTokenSource::AdminInvite);
        $page = Livewire::test(InviteMembers::class);
        // Filament still resolves the row the moment the action runs, the delete misses it a moment later.
        $this->app->bind(RevokeRegistrationLink::class, fn () => new class extends RevokeRegistrationLink
        {
            public function __invoke(int $tokenId, Member $actor): bool
            {
                RegistrationToken::whereKey($tokenId)->delete();

                return parent::__invoke($tokenId, $actor);
            }
        });

        $page->callAction(TestAction::make('revoke')->table($link))
            ->assertNotified(__('The link could not be revoked'));
        $this->assertSame([], $this->revokedLog());
    }

    public function test_the_revoke_refuses_used_expired_and_administrator_rows(): void
    {
        $revoke = app(RevokeRegistrationLink::class);
        $expired = $this->link('old@example.com', RegistrationTokenSource::AdminInvite, createdAt: now()->subMinutes($this->ttl() + 1));
        $role = $this->link('role@example.com', RegistrationTokenSource::AdminRoleInvite);
        $marked = $this->link('marked@example.com', RegistrationTokenSource::AdminInvite);
        $this->roleInvite('marked@example.com'); // marked after the row was offered
        $lapsed = $this->link('lapsed@example.com', RegistrationTokenSource::AdminInvite);
        $this->roleInvite('lapsed@example.com', expiresAt: now()->subMinute()->getTimestamp());

        $this->assertFalse($revoke(999999, $this->admin));
        $this->assertFalse($revoke((int) $expired->getKey(), $this->admin));
        $this->assertFalse($revoke((int) $role->getKey(), $this->admin));
        $this->assertFalse($revoke((int) $marked->getKey(), $this->admin));
        $this->assertTrue($revoke((int) $lapsed->getKey(), $this->admin), 'a lapsed administrator invite no longer guards the address');

        $this->assertModelExists($expired);
        $this->assertModelExists($role);
        $this->assertModelExists($marked);
        $this->assertModelMissing($lapsed);
    }

    public function test_a_link_mailed_again_to_the_same_row_is_revoked_but_a_reissued_row_is_not(): void
    {
        $link = $this->link('a@example.com', RegistrationTokenSource::AdminInvite);
        $page = Livewire::test(InviteMembers::class);
        // Re-issuing upserts on the address, so the row (and its id) stays while the token changes.
        RegistrationToken::whereKey($link->getKey())->update(['token' => hash('sha256', 'newer'), 'created_at' => now()]);

        $page->callAction(TestAction::make('revoke')->table($link));
        $this->assertModelMissing($link);

        $other = $this->link('b@example.com', RegistrationTokenSource::AdminInvite);
        $other->delete();
        $reissued = $this->link('b@example.com', RegistrationTokenSource::AdminInvite);
        $this->assertNotEquals($other->getKey(), $reissued->getKey());

        $this->assertFalse(app(RevokeRegistrationLink::class)((int) $other->getKey(), $this->admin));
        $this->assertModelExists($reissued);
    }

    public function test_the_bulk_revoke_counts_against_the_ticked_rows(): void
    {
        $a = $this->link('a@example.com', RegistrationTokenSource::AdminInvite);
        $b = $this->link('b@example.com', RegistrationTokenSource::MemberInvite, Member::factory()->create());
        $c = $this->link('c@example.com', RegistrationTokenSource::Selfservice);
        $unticked = $this->link('d@example.com', RegistrationTokenSource::Selfservice);
        $page = Livewire::test(InviteMembers::class)->selectTableRecords([$a->getKey(), $b->getKey(), $c->getKey()]);
        $c->delete(); // registered meanwhile

        $page->callAction(TestAction::make('revokeSelected')->table()->bulk())
            ->assertNotified(Notification::make()->warning()->title(__('Links revoked'))
                ->body(__(':revoked revoked, :missed not revoked: used, expired or changed meanwhile.', ['revoked' => 2, 'missed' => 1])));

        $this->assertModelMissing($a);
        $this->assertModelMissing($b);
        $this->assertModelExists($unticked);
        $this->assertCount(2, $this->revokedLog());
    }

    public function test_a_bulk_revoke_that_removes_nothing_does_not_say_revoked(): void
    {
        $a = $this->link('a@example.com', RegistrationTokenSource::AdminInvite);
        $page = Livewire::test(InviteMembers::class)->selectTableRecords([$a->getKey()]);
        $a->delete();

        $page->callAction(TestAction::make('revokeSelected')->table()->bulk())
            ->assertNotified(Notification::make()->warning()->title(__('The links could not be revoked'))
                ->body(__(':revoked revoked, :missed not revoked: used, expired or changed meanwhile.', ['revoked' => 0, 'missed' => 1])));
    }

    public function test_select_all_ticks_only_the_rows_on_the_page(): void
    {
        foreach (range(1, 30) as $i) {
            $this->link("u{$i}@example.com", RegistrationTokenSource::AdminInvite, createdAt: now()->subSeconds($i));
        }

        $page = Livewire::test(InviteMembers::class)->instance();

        $this->assertCount($page->getTableRecordsPerPage(), $page->getAllSelectableTableRecordKeys());
    }

    public function test_the_bulk_revoke_skips_an_address_marked_for_administrator_meanwhile(): void
    {
        $a = $this->link('a@example.com', RegistrationTokenSource::AdminInvite);
        $b = $this->link('b@example.com', RegistrationTokenSource::AdminInvite);
        $page = Livewire::test(InviteMembers::class)->selectTableRecords([$a->getKey(), $b->getKey()]);
        $this->roleInvite('b@example.com');

        $page->callAction(TestAction::make('revokeSelected')->table()->bulk())
            ->assertNotified(Notification::make()->warning()->title(__('Links revoked'))
                ->body(__(':revoked revoked, :missed not revoked: used, expired or changed meanwhile.', ['revoked' => 1, 'missed' => 1])));

        $this->assertModelMissing($a);
        $this->assertModelExists($b);
    }

    public function test_the_list_stays_when_the_site_is_at_capacity(): void
    {
        $link = $this->link('a@example.com', RegistrationTokenSource::AdminInvite);
        $this->setSnsSetting(SnsSettingKey::MemberCapacity, Member::query()->whereNull('owner_member_id')->count() + 1);
        $this->assertTrue(app(MemberCapacity::class)->isFull());

        Livewire::test(InviteMembers::class)
            ->assertSee(__('The site is at its member capacity, so no one can be invited.'))
            ->assertCanSeeTableRecords([$link])
            ->callAction(TestAction::make('revoke')->table($link))
            // The same response, not the next one, gives the form back.
            ->assertSee(__('Send invitations'))
            ->assertDontSee(__('The site is at its member capacity, so no one can be invited.'));

        $this->assertModelMissing($link);
        $this->assertFalse(app(MemberCapacity::class)->isFull());
    }

    public function test_a_bulk_revoke_at_capacity_gives_the_form_back_at_once(): void
    {
        $link = $this->link('a@example.com', RegistrationTokenSource::AdminInvite);
        $this->setSnsSetting(SnsSettingKey::MemberCapacity, Member::query()->whereNull('owner_member_id')->count() + 1);

        Livewire::test(InviteMembers::class)
            ->selectTableRecords([$link->getKey()])
            ->callAction(TestAction::make('revokeSelected')->table()->bulk())
            ->assertSee(__('Send invitations'));
    }

    public function test_a_page_left_open_cannot_revoke_once_registration_is_closed(): void
    {
        $link = $this->link('a@example.com', RegistrationTokenSource::AdminInvite);
        $page = Livewire::test(InviteMembers::class);
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'closed');

        $page->call('mountAction', 'revoke', [], ['table' => true, 'recordKey' => (string) $link->getKey()])->assertForbidden();
        $this->assertModelExists($link);
    }

    private function link(string $email, RegistrationTokenSource $source, ?Member $inviter = null, mixed $createdAt = null): RegistrationToken
    {
        return RegistrationToken::create([
            'email' => $email,
            'token' => hash('sha256', $email.'-raw'),
            'source' => $source,
            'inviter_id' => $inviter?->getKey(),
            'created_at' => $createdAt ?? now(),
        ]);
    }

    private function roleInvite(string $email, ?int $expiresAt = null): void
    {
        AdminRoleInvite::create(['email' => $email, 'expires_at' => $expiresAt ?? now()->addDay()->getTimestamp(), 'created_at' => now()]);
    }

    private function ttl(): int
    {
        return (int) config('openpne.registration.token_ttl_minutes');
    }

    /** @return list<mixed> */
    private function revokedLog(): array
    {
        return $this->securityRecords('registration.link_revoked');
    }
}
