<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Mcp\McpAbilities;
use App\Models\Member;
use App\Models\Vendor\PersonalAccessToken;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CapturesSecurityLog;
use Tests\TestCase;

class McpTokenCommandTest extends TestCase
{
    use CapturesSecurityLog, RefreshDatabase;

    private function runCommand(array $parameters): array
    {
        $exitCode = Artisan::call('openpne:mcp:token', $parameters);

        return [$exitCode, Artisan::output()];
    }

    private function plainTextTokenIn(string $output): string
    {
        $this->assertSame(1, preg_match('/^\d+\|\S+$/m', $output, $matches), "no token line in output:\n{$output}");

        return $matches[0];
    }

    public function test_issues_a_read_write_token_and_prints_the_working_credential(): void
    {
        $member = Member::factory()->create(['email' => 'pilot@example.com']);

        [$exitCode, $output] = $this->runCommand(['email' => 'pilot@example.com']);

        $this->assertSame(0, $exitCode);
        $token = PersonalAccessToken::sole();
        $this->assertSame(McpAbilities::TOKEN_NAME, $token->name);
        $this->assertSame(['mcp:read', 'mcp:write', 'mcp:member', 'mcp:messages'], $token->abilities);
        $this->assertTrue($token->tokenable->is($member));

        $this->assertTrue(PersonalAccessToken::findToken($this->plainTextTokenIn($output))?->is($token));
    }

    public function test_read_only_issues_a_token_without_the_write_ability(): void
    {
        Member::factory()->create(['email' => 'pilot@example.com']);

        [$exitCode] = $this->runCommand(['email' => 'pilot@example.com', '--read-only' => true]);

        $this->assertSame(0, $exitCode);
        $this->assertSame(['mcp:read', 'mcp:member', 'mcp:messages'], PersonalAccessToken::sole()->abilities);
    }

    public function test_a_token_may_be_kept_from_the_direct_messages(): void
    {
        Member::factory()->create(['email' => 'pilot@example.com']);

        $this->runCommand(['email' => 'pilot@example.com', '--without-messages' => true]);

        $this->assertSame(['mcp:read', 'mcp:write', 'mcp:member'], PersonalAccessToken::sole()->abilities);
    }

    public function test_a_token_for_the_settings_alone_is_an_ai_accounts(): void
    {
        $aiAccount = Member::factory()->aiAccount()->create();
        Member::factory()->create(['email' => 'pilot@example.com']);

        $this->assertSame(1, $this->runCommand(['email' => 'pilot@example.com', '--settings-only' => true])[0]);
        $this->assertSame(1, $this->runCommand(['--id' => $aiAccount->getKey(), '--settings-only' => true, '--read-only' => true])[0]);
        $this->assertSame(0, PersonalAccessToken::count());

        $this->assertSame(0, $this->runCommand(['--id' => $aiAccount->getKey(), '--settings-only' => true])[0]);
        $this->assertSame(['mcp:settings', 'mcp:write'], PersonalAccessToken::sole()->abilities);
    }

    public function test_the_email_lookup_ignores_case_and_surrounding_space(): void
    {
        // Mixed-case on the STORED side: the app's own creation paths lowercase, but an upgraded
        // row is verbatim, and SQLite compares `=` case-sensitively — the lookup must lower both.
        $member = Member::factory()->create(['email' => 'Pilot@Example.com']);

        [$exitCode] = $this->runCommand(['email' => '  pilot@EXAMPLE.com ']);

        $this->assertSame(0, $exitCode);
        $this->assertTrue(PersonalAccessToken::sole()->tokenable->is($member));
    }

    /**
     * Commit a rename the moment the command's address lookup has run — the interleaving a racing
     * session produces, serialized so the result can be asserted.
     */
    private function renameOnceLookedUp(Member $member, string $email): void
    {
        $done = false;

        DB::listen(function (QueryExecuted $query) use (&$done, $member, $email): void {
            if (! $done && str_contains($query->sql, 'lower(email)')) {
                $done = true;
                DB::table('members')->where('id', $member->getKey())->update(['email' => $email]);
            }
        });
    }

    public function test_an_address_that_moves_after_the_lookup_issues_nothing(): void
    {
        $member = Member::factory()->create(['email' => 'pilot@example.com']);
        $this->renameOnceLookedUp($member, 'renamed@example.com');

        [$exitCode, $output] = $this->runCommand(['email' => 'pilot@example.com']);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('no longer there', $output);
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_an_address_that_moves_after_the_lookup_revokes_nothing(): void
    {
        $member = Member::factory()->create(['email' => 'pilot@example.com']);
        $this->runCommand(['email' => 'pilot@example.com']);
        $this->renameOnceLookedUp($member, 'renamed@example.com');

        [$exitCode, $output] = $this->runCommand(['email' => 'pilot@example.com', '--revoke' => true]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('no longer there', $output);
        // Reported as refused, not as "revoked 0": the token is still there.
        $this->assertSame(1, PersonalAccessToken::count());
    }

    public function test_revoke_deletes_only_the_tokens_this_command_issued(): void
    {
        $member = Member::factory()->create(['email' => 'pilot@example.com']);
        // Explicit narrow ability: omitting it would mint Sanctum's wildcard ['*'] token, which
        // could pass ability gates and so wouldn't stand for "a PAT of some other purpose".
        $other = $member->createToken('other', ['reporting'])->accessToken;
        $this->runCommand(['email' => 'pilot@example.com']);

        [$exitCode, $output] = $this->runCommand(['email' => 'pilot@example.com', '--revoke' => true]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Revoked 1', $output);
        $this->assertSame([$other->getKey()], PersonalAccessToken::pluck('id')->all());
    }

    public function test_revoke_reports_zero_when_the_member_holds_no_mcp_token(): void
    {
        Member::factory()->create(['email' => 'pilot@example.com']);

        [$exitCode, $output] = $this->runCommand(['email' => 'pilot@example.com', '--revoke' => true]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Revoked 0', $output);
    }

    public function test_revoke_leaves_another_members_mcp_token_alone(): void
    {
        $member = Member::factory()->create(['email' => 'pilot@example.com']);
        $bystander = Member::factory()->create(['email' => 'other@example.com']);
        $this->runCommand(['email' => 'pilot@example.com']);
        $this->runCommand(['email' => 'other@example.com']);

        $this->runCommand(['email' => 'pilot@example.com', '--revoke' => true]);

        $survivor = PersonalAccessToken::sole();
        $this->assertTrue($survivor->tokenable->is($bystander));
        $this->assertSame(0, $member->tokens()->count());
    }

    public function test_refuses_to_issue_to_a_frozen_member(): void
    {
        Member::factory()->create(['email' => 'banned@example.com', 'is_login_rejected' => true]);

        [$exitCode, $output] = $this->runCommand(['email' => 'banned@example.com']);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('login rejected', $output);
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_refuses_an_unknown_email(): void
    {
        [$exitCode, $output] = $this->runCommand(['email' => 'nobody@example.com']);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('not found', $output);
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_the_id_option_reaches_an_account_that_has_no_email_address(): void
    {
        $aiAccount = Member::factory()->aiAccount()->create();

        [$exitCode, $output] = $this->runCommand(['--id' => (string) $aiAccount->getKey()]);

        $this->assertSame(0, $exitCode);
        $this->assertTrue(PersonalAccessToken::sole()->tokenable->is($aiAccount));
        $this->assertStringContainsString("#{$aiAccount->getKey()}", $output);
        $this->assertTrue(PersonalAccessToken::findToken($this->plainTextTokenIn($output))?->tokenable->is($aiAccount));
    }

    public function test_the_id_option_revokes_too(): void
    {
        $aiAccount = Member::factory()->aiAccount()->create();
        $this->runCommand(['--id' => (string) $aiAccount->getKey()]);

        [$exitCode, $output] = $this->runCommand(['--id' => (string) $aiAccount->getKey(), '--revoke' => true]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('Revoked 1', $output);
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_refuses_to_issue_to_an_ai_account_whose_owner_is_frozen(): void
    {
        $owner = Member::factory()->create(['is_login_rejected' => true]);
        $aiAccount = Member::factory()->aiAccount($owner)->create();

        [$exitCode, $output] = $this->runCommand(['--id' => (string) $aiAccount->getKey()]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('login rejected', $output);
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_naming_the_member_twice_or_not_at_all_is_refused(): void
    {
        $member = Member::factory()->create(['email' => 'pilot@example.com']);

        foreach ([[], ['email' => 'pilot@example.com', '--id' => (string) $member->getKey()]] as $parameters) {
            [$exitCode, $output] = $this->runCommand($parameters);

            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString('not both and not neither', $output);
        }

        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_refuses_an_unknown_id(): void
    {
        [$exitCode, $output] = $this->runCommand(['--id' => '9999']);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('not found', $output);
        $this->assertSame(0, PersonalAccessToken::count());
    }

    public function test_logs_the_issue_and_revoke_events_without_the_credential(): void
    {
        $member = Member::factory()->create(['email' => 'pilot@example.com']);
        $this->captureSecurityLog();

        [, $output] = $this->runCommand(['email' => 'pilot@example.com']);
        $plainTextToken = $this->plainTextTokenIn($output);
        $this->runCommand(['email' => 'pilot@example.com', '--revoke' => true]);

        $issued = $this->assertOneSecurityEvent('token.issued');
        $this->assertSame((string) $member->getKey(), $issued['member_id']);
        $this->assertSame('mcp:read mcp:write mcp:member mcp:messages', $issued['abilities']);
        $this->assertSame('1', $this->assertOneSecurityEvent('token.revoked')['count']);

        $this->assertStringNotContainsString(
            $plainTextToken,
            json_encode($this->securityRecords(), JSON_THROW_ON_ERROR),
        );
    }
}
