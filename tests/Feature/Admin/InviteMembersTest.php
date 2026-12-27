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
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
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

        $this->assertSame(implode("\n", [
            __('Invitations sent: :count', ['count' => 2]),
            __('Already members, so not sent: :emails', ['emails' => 'taken@example.com']),
            __('Not an email address, so not sent: :lines', ['lines' => 'not-an-email']),
            __('What can be put right is left in the box.'),
        ]), session('error'));
        $this->withoutVite()->get(InviteMembers::getUrl())->assertInertia(fn (AssertableInertia $page) => $page->where('unsent', ['not-an-email']));
        $this->get(InviteMembers::getUrl())->assertInertia(fn (AssertableInertia $page) => $page->where('unsent', []));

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

    public function test_a_send_that_left_nothing_to_put_right_is_no_error_and_a_long_list_of_names_is_cut(): void
    {
        Notification::fake();
        Member::factory()->create(['email' => 'taken@example.com']);

        $this->post(InviteMembers::getUrl(), ['emails' => "alice@example.com\ntaken@example.com"]);
        $this->assertStringContainsString('taken@example.com', session('status'));
        $this->assertNull(session('error'));

        $this->post(InviteMembers::getUrl(), ['emails' => implode("\n", array_map(static fn (int $i): string => "line{$i}", range(1, 7)))]);
        $this->assertStringContainsString(__(':names and :count more', ['names' => 'line1, line2, line3, line4, line5', 'count' => 2]), session('error'));
        $this->assertStringContainsString(__('No invitation was sent.'), session('error'));
    }

    public function test_a_list_pasted_from_a_mail_program_is_read_and_what_is_no_address_is_named(): void
    {
        Notification::fake();

        $this->post(InviteMembers::getUrl(), ['emails' => "花子 <hanako@example.com>, \"Yamada, Taro\" <Taro@example.com>; ken@example.com\n<mio@example.com>\n'rei@example.com' <Rei@example.com>\nemi@example.com、jun@example.com\nSato <sato at example>, 高橋"]);

        $this->assertSame(
            ['emi@example.com', 'hanako@example.com', 'jun@example.com', 'ken@example.com', 'mio@example.com', 'rei@example.com', 'taro@example.com'],
            DB::table('registration_tokens')->orderBy('email')->pluck('email')->all(),
        );
        $this->withoutVite()->get(InviteMembers::getUrl())->assertInertia(fn (AssertableInertia $page) => $page->where('unsent', ['Sato <sato at example>', '高橋']));
    }

    /** @return array<string, array{string}> */
    public static function linesWithMoreThanAName(): array
    {
        return [
            'a stray quote before the last entry' => ['a@example.com, b@example.com, 5" Ken <ken@example.com>'],
            'no comma between two entries' => ['Hanako <hanako@example.com> Taro <taro@example.com>'],
            'no comma after an address' => ['hanako@example.com Taro <taro@example.com>'],
            'a quote left open' => ['jiro@example.com, "Yamada <yamada@example.com>'],
        ];
    }

    #[DataProvider('linesWithMoreThanAName')]
    public function test_an_address_that_cannot_be_told_apart_is_named_and_not_dropped(string $line): void
    {
        Notification::fake();

        $this->post(InviteMembers::getUrl(), ['emails' => $line]);

        $this->assertSame(0, DB::table('registration_tokens')->count());
        $this->withoutVite()->get(InviteMembers::getUrl())->assertInertia(fn (AssertableInertia $page) => $page->where('unsent', [$line]));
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

    public function test_it_tells_whether_mail_leaves_the_server_and_how_long_a_link_works(): void
    {
        config(['openpne.registration.token_ttl_minutes' => 2880]);
        foreach (['log' => false, 'smtp' => true] as $mailer => $sent) {
            config(['mail.default' => $mailer]);
            $this->withoutVite()->get(InviteMembers::getUrl())->assertInertia(fn (AssertableInertia $page) => $page->where('mailIsSent', $sent)->where('linkHours', 48)->etc());
        }
    }

    public function test_an_empty_form_is_refused(): void
    {
        $this->from(InviteMembers::getUrl())->post(InviteMembers::getUrl(), ['emails' => " \n"])->assertRedirect(InviteMembers::getUrl())->assertSessionHasErrors('emails');
    }
}
