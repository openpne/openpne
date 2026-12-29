<?php

declare(strict_types=1);

namespace Tests\Feature\AiProposals;

use App\Admin\AiProposals\ProposalsScreen;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\AiProposals\ProposableSetting;
use App\Features\AiProposals\ProposalLeave;
use App\Features\AiProposals\ProposalState;
use App\Models\AiProposal;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\OperatorTextFormat;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\Mcp\McpTestCase;

/** docs/internals/ai-proposals.md, "Settings". */
class SettingProposalsTest extends McpTestCase
{
    private Member $admin;

    private Member $ai;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->admin = $this->createAdmin();
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'invite');
        $this->ai = Member::factory()->aiAccount()->create(['name' => 'Patrol']);
        $this->ai->forceFill(['proposes_settings_since' => now()])->save();
    }

    /** @return array<string, mixed> the answer, or its refusal under `refused` */
    private function ask(string $tool, array $arguments = []): array
    {
        $this->freshRequestState();
        $answer = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments]], ['Authorization' => 'Bearer '.$this->token($this->ai->fresh())]);

        return $answer->json('result.isError') === false
            ? $answer->json('result.structuredContent')
            : ['refused' => $answer->json('result.content.0.text') ?? $answer->json('error.message')];
    }

    /** @return array<string, mixed> */
    private function propose(SnsSettingKey|string $key, string $value): array
    {
        return $this->ask('propose-setting-change', ['key' => $key instanceof SnsSettingKey ? $key->value : $key, 'value' => $value, 'explanation' => 'The person asked for it.']);
    }

    /** @return array<string, mixed> */
    private function page(): array
    {
        $this->freshRequestState();
        $props = [];
        $this->actingAsAdmin($this->admin)->get(ProposalsScreen::getUrl())->assertOk()->assertInertia(function (AssertableInertia $page) use (&$props): void {
            $props = $page->toArray()['props'];
        });

        return $props;
    }

    private function approve(AiProposal $proposal, ?string $shown = null): TestResponse
    {
        $shown ??= $this->page()['proposals'][0]['shown'];

        return $this->post("/admin/proposals/{$proposal->id}/approve", ['shown' => $shown]);
    }

    public function test_the_list_holds_what_may_be_proposed_and_nothing_else(): void
    {
        $this->setSnsSetting(SnsSettingKey::UserAgreement, $terms = str_repeat('規約', 200));
        $settings = $this->ask('list-settings')['settings'];
        $keys = array_column($settings, 'value', 'key');

        $this->assertSame('invite', $keys['registration_mode']);
        $this->assertSame('on', $keys['feature_diary_enabled']);
        $this->assertNull($keys['user_agreement']);
        foreach (['admin_mail_address', 'captcha_enabled', 'feature_mcp_enabled', 'ai_accounts_enabled', 'ai_account_limit', 'member_capacity', 'customizing_css', 'pc_html_head', 'footer_before', 'brand_color', 'surface_mode'] as $kept) {
            $this->assertArrayNotHasKey($kept, $keys);
            $this->assertStringContainsString('No such setting', $this->propose($kept, 'on')['refused'] ?? '');
            $this->assertStringContainsString('No such setting', $this->ask('list-settings', ['key' => $kept])['refused'] ?? '');
        }
        $this->assertSame($terms, $this->ask('list-settings', ['key' => 'user_agreement'])['settings'][0]['value']);
    }

    public function test_every_setting_that_may_be_proposed_is_drawn_and_read(): void
    {
        $this->assertGreaterThan(35, count(ProposableSetting::all()));
        foreach (ProposableSetting::all() as $setting) {
            $now = $setting->read($setting->current());
            $this->assertSame($now, $setting->read($setting->accept($now === '' ? 'Text' : $now)) === 'Text' ? '' : $now, $setting->key->value);
            $this->assertNotSame('', $setting->label());
        }
    }

    public function test_only_an_account_with_this_leave_reads_or_proposes(): void
    {
        $this->ai->forceFill(['proposes_settings_since' => null, 'proposes_since' => now()])->save();
        $this->assertArrayHasKey('refused', $this->ask('list-settings'));
        $this->assertArrayHasKey('refused', $this->propose(SnsSettingKey::SnsTitle, 'New'));
        $this->assertSame([], $this->ask('list-proposals')['proposals']);

        $this->actingAsAdmin($this->admin)->post("/admin/members/{$this->ai->id}/let-propose-settings")->assertSessionHas('status');
        $this->assertTrue($this->ai->fresh()->mayPropose(ProposalLeave::Settings));
        $this->assertDatabaseHas('admin_operations', ['operation' => AdminOperationType::ProposingSettingsAllowed->value, 'member_id' => $this->ai->id]);
        $this->assertArrayHasKey('proposalId', $this->propose(SnsSettingKey::SnsTitle, 'New'));

        $this->actingAsAdmin($this->admin)->post("/admin/members/{$this->ai->id}/stop-proposing-settings")->assertSessionHas('status');
        $this->assertFalse($this->ai->fresh()->mayPropose(ProposalLeave::Settings));
        $this->assertTrue($this->ai->fresh()->mayPropose(ProposalLeave::Posts));
        $this->assertArrayHasKey('refused', $this->propose(SnsSettingKey::SnsName, 'New'));
    }

    public function test_approving_changes_the_setting_and_keeps_what_it_was(): void
    {
        $this->assertArrayHasKey('proposalId', $this->propose(SnsSettingKey::RegistrationMode, 'closed'));
        $proposal = AiProposal::sole();
        $this->assertSame('invite', app(SnsSettingService::class)->get(SnsSettingKey::RegistrationMode));

        [$card] = $this->page()['proposals'];
        $this->assertSame(['Invite only', 'Registration closed'], [$card['change']['now']['value'], $card['change']['after']['value']]);
        $this->assertNotNull($card['change']['after']['meaning']);
        $this->assertNull($card['obstacle']);
        $this->assertNull($card['category']);

        $this->approve($proposal, $card['shown'])->assertRedirect(ProposalsScreen::getUrl())->assertSessionHas('status');
        $this->assertSame('closed', app(SnsSettingService::class)->get(SnsSettingKey::RegistrationMode));
        $operation = $this->app['db']->table('admin_operations')->where('operation', AdminOperationType::SettingsChanged->value)->sole();
        $details = json_decode((string) $operation->details, true);
        $this->assertSame(['registration_mode'], $details['items']);
        $this->assertSame([$proposal->id, $this->ai->id, 'RegistrationSettings'], [$details['proposal'], $details['ai'], $details['screen']]);
        $page = $this->page();
        $this->assertSame([], $page['proposals']);
        $this->assertSame(['isText' => false, 'before' => 'Invite only', 'after' => 'Registration closed'], $page['recent'][0]['change']);
        $this->assertNull($proposal->fresh()->explanation);
        $this->approve($proposal, $card['shown'])->assertSessionHas('error');
    }

    public function test_a_long_text_is_shown_and_stored_whole(): void
    {
        $this->setSnsSetting(SnsSettingKey::PrivacyPolicy, "One\r\nTwo");
        $this->assertStringContainsString('already', $this->propose(SnsSettingKey::PrivacyPolicy, "One\nTwo")['refused'] ?? '');
        $this->assertArrayHasKey('proposalId', $this->propose(SnsSettingKey::PrivacyPolicy, "One\nThree\n"));
        [$card] = $this->page()['proposals'];
        $this->assertSame([true, "One\nTwo", "One\nThree\n"], [$card['change']['isText'], $card['change']['now']['value'], $card['change']['after']['value']]);
        $this->approve(AiProposal::sole(), $card['shown'])->assertSessionHas('status');
        $this->assertSame("One\nThree\n", app(SnsSettingService::class)->get(SnsSettingKey::PrivacyPolicy));

        $this->assertArrayHasKey('proposalId', $this->propose(SnsSettingKey::HomeNotice, 'Closed on Monday'));
        $this->approve(AiProposal::query()->latest('id')->first())->assertSessionHas('status');
        $this->assertSame('Closed on Monday', app(SnsSettingService::class)->get(SnsSettingKey::HomeNotice));
    }

    public function test_a_value_the_screen_would_refuse_or_that_hides_something_is_refused(): void
    {
        foreach ([
            [SnsSettingKey::RegistrationMode, 'everyone'],
            [SnsSettingKey::TimelinePostingEnabled, '1'],
            [SnsSettingKey::DiarySearchPeriodDays, '-1'],
            [SnsSettingKey::DiarySearchPeriodDays, 'ten'],
            [SnsSettingKey::SnsName, ''],
            [SnsSettingKey::SnsName, str_repeat('a', 256)],
            [SnsSettingKey::StickerLooks, 'plain,none'],
            [SnsSettingKey::UserAgreement, str_repeat('a', ProposableSetting::MAX_TEXT + 1)],
            [SnsSettingKey::LoginMessage, "Pay \u{202E}ereh"],
            [SnsSettingKey::LoginMessage, "a\u{E0041}b"],
            [SnsSettingKey::LoginMessage, "a\u{200B}b"],
            [SnsSettingKey::SnsName, "Open\nPNE"],
            ...array_map(static fn (string $unseen): array => [SnsSettingKey::SnsName, "OpenPNE{$unseen}"], ["\u{034F}", "\u{17B4}", "\u{180B}", "\u{200D}", "\u{FE00}", "\u{FE0F}", "\u{E0100}"]),
            [SnsSettingKey::RegistrationMode, 'invite'],
        ] as [$key, $value]) {
            $this->assertArrayHasKey('refused', $this->propose($key, $value));
        }
        $this->assertDatabaseCount('ai_proposals', 0);
        $this->assertArrayHasKey('proposalId', $this->propose(SnsSettingKey::LoginMessage, "Family 👨‍👩‍👧\n\t❤️ 1️⃣ 👩🏽‍💻 ↔️"));
    }

    /** What an AI wrote would otherwise run on the pages that draw it, from a proposal made while it was only text too. */
    #[TestWith([SnsSettingKey::HomeNotice])]
    #[TestWith([SnsSettingKey::LoginMessage])]
    #[TestWith([SnsSettingKey::UserAgreement])]
    #[TestWith([SnsSettingKey::PrivacyPolicy])]
    public function test_a_text_written_as_html_is_out_of_reach(SnsSettingKey $key): void
    {
        $format = $key->formatKey();
        $this->assertArrayHasKey('proposalId', $this->propose($key, '<img src="x" onerror="x()">'));
        $shown = $this->page()['proposals'][0]['shown'];
        $this->setSnsSetting($format, OperatorTextFormat::Html);

        // The administrator still sees which setting it is about.
        $this->assertStringContainsString('written as HTML', (string) json_encode($this->page()['proposals'][0]));
        $this->assertSame('', $this->page()['proposals'][0]['change']['now']['value']);
        $this->approve(AiProposal::sole(), $shown)->assertSessionHas('error');
        // The format may change once the proposal was found to stand.
        $this->assertFalse(DB::transaction(static fn (): bool => ProposableSetting::find($key->value)->change('', 'x')));
        $this->assertSame('', app(SnsSettingService::class)->get($key));
        $this->assertArrayHasKey('refused', $this->propose($key, 'Closed on Monday'));
        $this->assertArrayHasKey('refused', $this->propose($format, 'markdown'));
    }

    public function test_a_text_of_the_modern_pages_is_out_of_reach_where_there_are_none(): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, SurfaceMode::ClassicOnly);
        $this->assertArrayHasKey('refused', $this->propose(SnsSettingKey::HomeNotice, 'Closed on Monday'));
        $this->assertArrayHasKey('refused', $this->propose(SnsSettingKey::LoginMessage, 'Closed on Monday'));
    }

    public function test_a_page_drawn_as_the_change_commits_does_not_bring_the_old_value_back(): void
    {
        $this->propose(SnsSettingKey::SnsName, 'New name');
        $before = app(SnsSettingService::class)->get(SnsSettingKey::SnsName);
        $this->assertNotSame('New name', $before);
        $drawn = false;
        // Another visitor read the row from before, and caches it once the transaction has cleared the cache.
        Event::listen(TransactionCommitted::class, static function () use (&$drawn): void {
            if (! $drawn && DB::table('sns_settings')->where('key', 'sns_name')->value('value') === 'New name') {
                $drawn = true;
                Cache::memo()->put('sns_settings', [], 3600);
            }
        });
        $this->approve(AiProposal::sole())->assertSessionHas('status');

        $this->assertTrue($drawn);
        $this->assertSame('New name', app(SnsSettingService::class)->get(SnsSettingKey::SnsName));
    }

    public function test_a_setting_changed_since_is_not_changed_by_the_proposal(): void
    {
        $this->assertArrayHasKey('proposalId', $this->propose(SnsSettingKey::SnsTitle, 'Mine'));
        $proposal = AiProposal::sole();
        $shown = $this->page()['proposals'][0]['shown'];
        $this->setSnsSetting(SnsSettingKey::SnsTitle, 'Theirs');

        $this->approve($proposal, $shown)->assertSessionHas('error');
        $this->assertSame('Theirs', app(SnsSettingService::class)->get(SnsSettingKey::SnsTitle));
        [$card] = $this->page()['proposals'];
        $this->assertNotNull($card['obstacle']);
        $this->approve($proposal, $card['shown'])->assertSessionHas('error');

        // The one left behind does not keep a new one out.
        $this->assertArrayHasKey('proposalId', $this->propose(SnsSettingKey::SnsTitle, 'Mine'));
        $this->assertDatabaseCount('ai_proposals', 1);
        $this->assertStringContainsString('proposed already', $this->propose(SnsSettingKey::SnsTitle, 'Another')['refused'] ?? '');
        $this->approve(AiProposal::sole())->assertSessionHas('status');
        $this->assertSame('Mine', app(SnsSettingService::class)->get(SnsSettingKey::SnsTitle));
    }

    public function test_a_declined_change_is_not_taken_again_while_the_setting_stands(): void
    {
        $this->assertArrayHasKey('proposalId', $this->propose(SnsSettingKey::SnsTitle, 'Mine'));
        $this->actingAsAdmin($this->admin)->post('/admin/proposals/'.AiProposal::sole()->id.'/decline')->assertSessionHas('status');
        $this->assertSame(ProposalState::Declined, AiProposal::sole()->state);

        $this->assertStringContainsString('declined', $this->propose(SnsSettingKey::SnsTitle, 'Mine')['refused'] ?? '');
        $this->assertArrayHasKey('proposalId', $this->propose(SnsSettingKey::SnsTitle, 'Other'));
        $this->assertSame(['change-setting', 'change-setting'], array_column($this->ask('list-proposals')['proposals'], 'action'));
    }

    public function test_the_ai_is_told_where_and_until_when_its_proposals_wait(): void
    {
        $made = $this->propose(SnsSettingKey::SnsName, 'Hill club');

        $listed = $this->ask('list-proposals');

        $this->assertSame(ProposalsScreen::getUrl(), $listed['reviewUrl']);
        $this->assertSame($made['expiresAt'], $listed['proposals'][0]['expiresAt']);
    }

    public function test_the_empty_screen_gives_words_to_ask_with_for_what_an_ai_may_propose(): void
    {
        $this->assertSame(['Look over the settings of the site, and propose the changes you think are better.'], $this->page()['examples']);

        $this->ai->forceFill(['proposes_settings_since' => null, 'proposes_since' => now()])->save();
        $this->assertSame(['Look through the recent posts. If any is an advertisement or a nuisance, propose deleting it.'], $this->page()['examples']);
    }
}
