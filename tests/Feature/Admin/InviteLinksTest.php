<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\Members\InviteMembers;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\Auth\Actions\CreateInviteLink;
use App\Features\Auth\Actions\IssueRegistrationToken;
use App\Features\Auth\RegistrationTokenSource;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\CapturesSecurityLog;
use Tests\TestCase;

class InviteLinksTest extends TestCase
{
    use CapturesSecurityLog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin($this->createAdmin());
        $this->captureSecurityLog();
    }

    public function test_the_invite_page_lists_the_links_members_have_made(): void
    {
        $this->assertSame([], $this->listed());

        $maker = Member::factory()->create();
        $link = app(CreateInviteLink::class)($maker, 7, null);

        $listed = $this->listed();
        $this->assertCount(1, $listed);
        $this->assertSame([$link->getKey(), $maker->name, 0, null], [$listed[0]['id'], $listed[0]['member'], $listed[0]['uses'], $listed[0]['maxUses']]);
    }

    public function test_links_that_answer_404_are_not_listed(): void
    {
        app(CreateInviteLink::class)(Member::factory()->create(), 7, null);
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'admin_only');

        $this->assertSame([], $this->listed());
    }

    public function test_the_page_gives_the_form_back_when_a_stop_frees_a_seat(): void
    {
        $this->setSnsSetting(SnsSettingKey::MemberCapacity, Member::count() + 2);
        $maker = Member::factory()->create();
        $link = app(CreateInviteLink::class)($maker, 7, null);
        app(IssueRegistrationToken::class)('pending@example.com', RegistrationTokenSource::InviteLink, $maker, link: $link);
        $this->get(InviteMembers::getUrl())->assertInertia(fn (AssertableInertia $page) => $page->where('full', true)->where('list.rows.0.email', 'pending@example.com'));

        $this->stop((int) $link->getKey());

        $this->get(InviteMembers::getUrl())->assertInertia(fn (AssertableInertia $page) => $page->where('full', false)->has('list.rows', 0));
    }

    public function test_an_administrator_stops_a_members_link_and_the_operation_is_recorded(): void
    {
        $maker = Member::factory()->create();
        $link = app(CreateInviteLink::class)($maker, 7, 10);

        $this->stop((int) $link->getKey())->assertRedirect(InviteMembers::getUrl())->assertSessionHas('status', __('The invite link was stopped.'));

        $this->assertModelMissing($link);
        $this->assertDatabaseHas('admin_operations', ['operation' => AdminOperationType::InviteLinkStopped->value, 'member_id' => $maker->id]);
    }

    public function test_a_link_stopped_meanwhile_is_said_to_be(): void
    {
        $this->stop(999)->assertRedirect(InviteMembers::getUrl())->assertSessionHas('error', __('The link had already been stopped'));

        $this->assertDatabaseCount('admin_operations', 0);
    }

    public function test_no_link_is_stopped_once_registration_is_closed(): void
    {
        $link = app(CreateInviteLink::class)(Member::factory()->create(), 7, null);
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'closed');

        $this->stop((int) $link->getKey())->assertForbidden();

        $this->assertModelExists($link);
    }

    private function stop(int $id): TestResponse
    {
        return $this->post(InviteMembers::getUrl()."/links/{$id}/stop");
    }

    /** @return list<array<string, mixed>> */
    private function listed(): array
    {
        return $this->get(InviteMembers::getUrl())->assertOk()->inertiaProps('inviteLinks');
    }
}
