<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\External\ExternalSignInOnly;
use App\Auth\External\Provider;
use App\Console\Commands\Concerns\FindsMemberArgument;
use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\Member\ExternalAccounts;
use App\Features\PasswordHelp\PasswordHelp;
use App\Models\PasswordPage;
use App\Support\SecurityLog;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

/** On the server only: whoever holds the page can set the member's password, so no screen gives it to an administrator. */
class MemberPasswordPageCommand extends Command
{
    use FindsMemberArgument;

    protected $signature = 'openpne:member:password-page {member : The member\'s id, login ID or email address}';

    protected $description = 'Print a page where a member who cannot sign in sets a new password (lockout recovery)';

    public function handle(): int
    {
        $member = $this->memberArgument();
        $problem = match (true) {
            ExternalSignInOnly::inForce() => 'Members of this site sign in with '.implode(', ', array_column(Provider::all(), 'name')).' only (OPENPNE_SIGN_IN_EXTERNAL_ONLY), so a password signs nobody in.'.(ExternalAccounts::issuersByAddress() === [] ? '' : ' An administrator disconnects an account they no longer have from the member list.'),
            $member === null => 'Member ['.$this->shownMemberArgument().'] not found.',
            $member->isAiAccount() => 'An AI account has no password.',
            $member->withdrawal_started_at !== null => 'This member is being withdrawn.',
            $member->email === null && $member->login_id === null => 'This member has neither an email address nor a login ID to sign in with. Give them an address first: php artisan openpne:member:change-email '.$member->getKey().' <address>',
            default => null,
        };
        if ($member === null || $problem !== null) {
            $this->getOutput()->getErrorStyle()->error((string) $problem);

            return self::FAILURE;
        }

        $url = route('password_help.show', ['token' => PasswordHelp::openPage($member)]);
        app(RecordAdminOperation::class)(AdminOperationType::PasswordPagePrinted, null, (int) $member->getKey());
        SecurityLog::event('password.page_printed', ['member_id' => (int) $member->getKey(), 'actor' => 'cli']);
        $this->line($url);
        // Name and id, so that a page made for the wrong member shows.
        $this->info(sprintf('It works once, within %d hours, for %s (id %d). Whoever opens it can take the account, so give it to nobody else.', PasswordPage::HOURS, OutputFormatter::escape($member->name), $member->getKey()));
        if ($member->holdsSecondFactor()) {
            $this->line('Two-factor authentication stays on. If they lost that too, or it is one they did not add: php artisan openpne:member:disable-mfa '.$member->getKey());
        }
        if ($member->is_login_rejected) {
            $this->line('Their login is rejected, so they cannot sign in until an administrator allows it in the member list.');
        }

        return self::SUCCESS;
    }
}
