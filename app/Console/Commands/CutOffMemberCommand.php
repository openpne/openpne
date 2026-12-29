<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\FindsMemberArgument;
use App\Console\Commands\Concerns\SpeaksShellLanguage;
use App\Features\Auth\RegistrationTokenSource;
use App\Features\Member\Actions\AdministratorRoleResult;
use App\Features\Member\Actions\CutOffMember;
use App\Models\AdminRoleInvite;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Services\SnsSettingService;
use App\Support\OperatorContent;
use App\Support\OperatorTextFormat;
use App\Support\SnsSettingKey;
use Illuminate\Console\Command;

/** See docs/internals/administrators.md, "When someone leaves". */
class CutOffMemberCommand extends Command
{
    use FindsMemberArgument;
    use SpeaksShellLanguage;

    private const TEXTS = 'cut_off';

    private const INVITATIONS_SHOWN = 20;

    protected $signature = 'openpne:member:cut-off
        {member : The member\'s id, email address or login ID}
        {--force : Do not ask first}';

    protected $description = 'End every way a member has into the site, the administrator role included, and keep their posts (for someone who left)';

    public function handle(CutOffMember $cutOff, SnsSettingService $settings): int
    {
        $member = $this->memberArgument();
        if ($member === null) {
            return $this->refuse('gone', ['member' => trim((string) $this->argument('member'))]);
        }
        $who = ['name' => $member->name, 'id' => (int) $member->getKey()];
        if ($member->isAiAccount()) {
            return $this->refuse('ai_account', $who + ['owner' => (int) $member->owner_member_id]);
        }

        if (! $this->option('force')) {
            $this->say('plan', $who);
            if (! $this->input->isInteractive()) {
                return $this->refuse('needs_force');
            }
            if (! $this->confirm($this->text('ask'))) {
                return self::FAILURE;
            }
        }

        $ended = $cutOff($member);
        if ($ended->refused()) {
            return $this->refuse(match ($ended->role) {
                AdministratorRoleResult::LastAdministrator => 'last_administrator',
                AdministratorRoleResult::MemberGone => 'gone',
                default => 'changed_meanwhile',
            }, $who + ['member' => $who['id']]);
        }

        $this->say('done', $who, 'info');
        $this->say($ended->role === AdministratorRoleResult::Revoked ? 'done_role' : 'done_no_role');
        $this->say('done_entry', ['tokens' => $ended->tokens]);
        $this->say('done_invites', ['links' => $ended->inviteLinks, 'invitations' => $ended->invitations]);
        if ($ended->aiDestinations > 0) {
            $this->say('done_ai', ['count' => $ended->aiDestinations]);
        }
        $this->line('');
        $this->whatNobodyCanTell($settings);

        return self::SUCCESS;
    }

    /** Whose these are is not recorded, so they are shown and not touched. */
    private function whatNobodyCanTell(SnsSettingService $settings): void
    {
        $this->say('look', style: 'comment');
        foreach (Member::query()->whereNotNull('admin_granted_at')->orderBy('id')->get() as $admin) {
            $this->say('look_admin', ['name' => $admin->name, 'id' => (int) $admin->getKey(), 'address' => (string) ($admin->email ?? $admin->login_id)]);
        }
        foreach (AdminRoleInvite::where('expires_at', '>', now()->getTimestamp())->orderBy('expires_at')->get() as $invite) {
            $this->say('look_invite', ['address' => $invite->email]);
        }
        $invited = RegistrationToken::query()->live()->where('source', RegistrationTokenSource::AdminInvite)->orderByDesc('created_at')->orderByDesc('id');
        $more = $invited->count() - self::INVITATIONS_SHOWN;
        foreach ($invited->limit(self::INVITATIONS_SHOWN)->get() as $token) {
            $this->say('look_invitation', ['address' => $token->email]);
        }
        if ($more > 0) {
            $this->say('look_invitations_more', ['count' => $more]);
        }
        if (OperatorContent::rawHtml()) {
            foreach (ClearHtmlCommand::HTML as $key) {
                if ((string) $settings->stored($key) !== '') {
                    $this->say('look_html', ['item' => $key->value]);
                }
            }
            foreach ([SnsSettingKey::HomeNotice, SnsSettingKey::LoginMessage, SnsSettingKey::UserAgreement, SnsSettingKey::PrivacyPolicy] as $key) {
                $format = $key->formatKey();
                if ($format?->decode($settings->stored($format)) === OperatorTextFormat::Html && (string) $settings->stored($key) !== '') {
                    $this->say("look_{$key->value}");
                }
            }
        }
        $this->say('look_server');
    }
}
