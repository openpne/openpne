<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\Members\InviteMembers;
use App\Features\Auth\RegistrationTokenSource;
use App\Models\Member;
use App\Notifications\Auth\RegistrationLinkNotification;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class InviteMembersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsAdmin();
    }

    public function test_it_issues_admin_invite_tokens_for_valid_new_addresses(): void
    {
        Notification::fake();
        Member::factory()->create(['email' => 'taken@example.com']);

        $this->post(InviteMembers::getUrl(), ['emails' => "alice@example.com\nBob@example.com\ntaken@example.com\nnot-an-email"])->assertRedirect(InviteMembers::getUrl())->assertSessionHasNoErrors();

        $this->assertSame(__(':sent sent, :skipped already registered, :invalid invalid.', ['sent' => 2, 'skipped' => 1, 'invalid' => 1]), session('status'));

        // alice + bob issued, taken skipped (already a member), the garbage line ignored.
        $this->assertDatabaseCount('registration_tokens', 2);
        $this->assertDatabaseHas('registration_tokens', [
            'email' => 'alice@example.com',
            'source' => RegistrationTokenSource::AdminInvite->value,
            'inviter_id' => null,
        ]);
        $this->assertDatabaseHas('registration_tokens', ['email' => 'bob@example.com']);
        $this->assertDatabaseMissing('registration_tokens', ['email' => 'taken@example.com']);

        Notification::assertSentOnDemand(
            RegistrationLinkNotification::class,
            fn (RegistrationLinkNotification $n): bool => $n->source === RegistrationTokenSource::AdminInvite
        );
    }

    public function test_duplicate_lines_issue_a_single_token(): void
    {
        Notification::fake();

        $this->post(InviteMembers::getUrl(), ['emails' => "dup@example.com\nDUP@example.com"])->assertRedirect(InviteMembers::getUrl())->assertSessionHasNoErrors();

        $this->assertDatabaseCount('registration_tokens', 1);
    }

    public function test_a_unicode_space_around_a_pasted_address_is_trimmed(): void
    {
        Notification::fake();

        $this->post(InviteMembers::getUrl(), ['emails' => "pasted@example.com\u{3000}\n\u{00A0}nbsp@example.com"])->assertRedirect(InviteMembers::getUrl())->assertSessionHasNoErrors();

        $this->assertSame(['nbsp@example.com', 'pasted@example.com'], DB::table('registration_tokens')->orderBy('email')->pluck('email')->all());
    }

    public function test_the_page_is_available_in_admin_only_mode_but_not_when_closed(): void
    {
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'admin_only');
        $this->get(InviteMembers::getUrl())->assertOk();

        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'closed');
        $this->get(InviteMembers::getUrl())->assertForbidden();
        $this->post(InviteMembers::getUrl(), ['emails' => 'late@example.com'])->assertForbidden();
        $this->assertDatabaseCount('registration_tokens', 0);
    }

    public function test_an_empty_form_is_refused(): void
    {
        $this->from(InviteMembers::getUrl())->post(InviteMembers::getUrl(), ['emails' => " \n"])->assertRedirect(InviteMembers::getUrl())->assertSessionHasErrors('emails');
    }
}
