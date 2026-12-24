<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\Members\InviteMembers;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\Auth\Actions\RevokeRegistrationLink;
use App\Features\Auth\MemberCapacity;
use App\Features\Auth\RegistrationTokenSource;
use App\Models\AdminOperation;
use App\Models\AdminRoleInvite;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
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

        $response = $this->get(InviteMembers::getUrl())->assertOk()->assertDontSee($member->token)->assertInertia(fn (AssertableInertia $page) => $page
            ->component('invite-members', false)
            ->where('list.rows', fn ($rows): bool => $rows->pluck('id')->sort()->values()->all() === [$self->getKey(), $member->getKey(), $admin->getKey()])
            ->where('list.rows.0.expiresAt', $admin->created_at->copy()->addMinutes($this->ttl())->format('Y-m-d H:i')));
        $this->assertSame('Inviting Member', $response->inertiaProps('list.rows.1.inviter'));
        $this->assertTrue($response->inertiaProps('list.rows.1.byMember'));
    }

    public function test_revoking_a_row_removes_the_link_frees_its_seat_and_logs_it(): void
    {
        $link = $this->link('a@example.com', RegistrationTokenSource::AdminInvite);
        $this->assertSame(1, app(MemberCapacity::class)->pending());

        $this->revoke($link)->assertRedirect(InviteMembers::getUrl())->assertSessionHas('status', __('The link was revoked'));

        $this->assertModelMissing($link);
        $this->assertSame(0, app(MemberCapacity::class)->pending());
        $records = $this->securityRecords('registration.link_revoked');
        $this->assertCount(1, $records);
        $this->assertSame(['token_id' => (string) $link->getKey(), 'actor' => (string) $this->admin->getKey()], array_intersect_key($records[0]['context'], ['token_id' => 0, 'actor' => 0]));
        $this->assertStringNotContainsString('a@example.com', json_encode($records[0]['context'], JSON_THROW_ON_ERROR));
    }

    public function test_a_link_gone_meanwhile_is_not_reported_as_revoked(): void
    {
        $link = $this->link('a@example.com', RegistrationTokenSource::AdminInvite);
        $link->delete(); // registered meanwhile

        $this->revoke($link)->assertSessionHas('error', __('The link could not be revoked: it was used, expired or changed meanwhile.'));

        $this->assertSame([], $this->revokedLog());
        $this->assertDatabaseCount('admin_operations', 0);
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
        // Re-issuing upserts on the address, so the row (and its id) stays while the token changes.
        RegistrationToken::whereKey($link->getKey())->update(['token' => hash('sha256', 'newer'), 'created_at' => now()]);

        $this->revoke($link);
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
        $c->delete(); // registered meanwhile

        $this->revoke($a, $b, $c)->assertSessionHas('error', $this->tally(2, 1));

        $this->assertModelMissing($a);
        $this->assertModelMissing($b);
        $this->assertModelExists($unticked);
        $this->assertCount(2, $this->revokedLog());
        $this->assertSame(['count' => 2], AdminOperation::query()->where('operation', AdminOperationType::InvitationsRevoked->value)->sole()->details);
    }

    public function test_a_bulk_revoke_that_removes_nothing_does_not_say_revoked(): void
    {
        $a = $this->link('a@example.com', RegistrationTokenSource::AdminInvite);
        $b = $this->link('b@example.com', RegistrationTokenSource::AdminInvite);
        $a->delete();
        $b->delete();

        $this->revoke($a, $b)->assertSessionHas('error', $this->tally(0, 2))->assertSessionMissing('status');
    }

    public function test_the_bulk_revoke_skips_an_address_marked_for_administrator_meanwhile(): void
    {
        $a = $this->link('a@example.com', RegistrationTokenSource::AdminInvite);
        $b = $this->link('b@example.com', RegistrationTokenSource::AdminInvite);
        $this->roleInvite('b@example.com');

        $this->revoke($a, $b)->assertSessionHas('error', $this->tally(1, 1));

        $this->assertModelMissing($a);
        $this->assertModelExists($b);
    }

    public function test_the_list_stays_when_the_site_is_at_capacity(): void
    {
        $link = $this->link('a@example.com', RegistrationTokenSource::AdminInvite);
        $this->setSnsSetting(SnsSettingKey::MemberCapacity, Member::query()->whereNull('owner_member_id')->count() + 1);
        $this->assertTrue(app(MemberCapacity::class)->isFull());

        $this->get(InviteMembers::getUrl())->assertInertia(fn (AssertableInertia $page) => $page->where('full', true)->where('list.rows.0.id', $link->getKey()));

        $this->revoke($link);

        $this->get(InviteMembers::getUrl())->assertInertia(fn (AssertableInertia $page) => $page->where('full', false)->has('list.rows', 0));

        $this->assertModelMissing($link);
        $this->assertFalse(app(MemberCapacity::class)->isFull());
    }

    public function test_a_page_left_open_cannot_revoke_once_registration_is_closed(): void
    {
        $link = $this->link('a@example.com', RegistrationTokenSource::AdminInvite);
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'closed');

        $this->revoke($link)->assertForbidden();

        $this->assertModelExists($link);
    }

    public function test_the_newest_is_first_and_an_address_can_be_searched(): void
    {
        $again = $this->link('again@example.com', RegistrationTokenSource::AdminInvite, createdAt: now()->subHour());
        $this->link('older@example.com', RegistrationTokenSource::AdminInvite, createdAt: now()->subMinutes(30));
        RegistrationToken::whereKey($again->getKey())->update(['created_at' => now()]); // invited again

        $this->assertSame(['again@example.com', 'older@example.com'], array_column($this->get(InviteMembers::getUrl())->inertiaProps('list.rows'), 'email'));
        $this->assertSame(['older@example.com'], array_column($this->get(InviteMembers::getUrl().'?q=older')->inertiaProps('list.rows'), 'email'));
        $this->assertSame(['older@example.com', 'again@example.com'], array_column($this->get(InviteMembers::getUrl().'?sort=created_at')->inertiaProps('list.rows'), 'email'));
    }

    private function revoke(RegistrationToken ...$links): TestResponse
    {
        return $this->post(InviteMembers::getUrl().'/revoke', ['ids' => array_map(static fn (RegistrationToken $link): int => (int) $link->getKey(), $links)]);
    }

    private function tally(int $revoked, int $missed): string
    {
        return __(':revoked revoked, :missed not revoked: used, expired or changed meanwhile.', ['revoked' => $revoked, 'missed' => $missed]);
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
