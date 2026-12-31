<?php

namespace App\Console\Commands;

use App\Auth\External\ExternalSignInOnly;
use App\Console\Commands\Concerns\FindsMemberArgument;
use App\Features\Member\Actions\ForceChangeMemberEmail;
use App\Features\Member\Actions\MemberEmailChange;
use App\Features\Member\Actions\MemberEmailResult;
use App\Rules\NewEmailAddress;
use App\Support\SiteMail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\Console\Formatter\OutputFormatter;

/** See docs/internals/security.md, "Lockout recovery". */
class ChangeMemberEmailCommand extends Command
{
    use FindsMemberArgument;

    protected $signature = 'openpne:member:change-email
        {member : The member\'s id, login ID or current email address}
        {email : The address to sign in with from now on, one the member reads}';

    protected $description = 'Change the email address of a member who can use neither their password nor their mailbox (lockout recovery)';

    public function handle(ForceChangeMemberEmail $change): int
    {
        $email = Str::lower(Str::trim((string) $this->argument('email')));
        $shownEmail = OutputFormatter::escape($email);
        $given = $this->shownMemberArgument();

        if (Validator::make(['email' => $email], ['email' => NewEmailAddress::rules()])->fails()) {
            return $this->refuse("[{$shownEmail}] is not an email address a member can take.");
        }

        $member = $this->memberArgument();
        $changed = $member === null ? new MemberEmailChange(MemberEmailResult::MemberGone) : $change($member, $email);
        $result = $changed->result;

        if ($result === MemberEmailResult::AlreadyTheirs) {
            $this->info("Member [{$given}] already has the address [{$shownEmail}]; nothing changed.");

            return self::SUCCESS;
        }
        if ($result !== MemberEmailResult::Changed) {
            return $this->refuse(match ($result) {
                MemberEmailResult::MemberGone => "Member [{$given}] not found.",
                MemberEmailResult::AiAccount => "Member [{$given}] is an AI account, which has no email address.",
                MemberEmailResult::Withdrawing => "Member [{$given}] is being withdrawn.",
                MemberEmailResult::AddressInUse => "Another member already uses [{$shownEmail}].",
            });
        }

        // Name, id and old address, so that a change made to the wrong member shows.
        $was = $changed->oldEmail === '' ? 'no address' : '['.OutputFormatter::escape($changed->oldEmail).']';
        $this->info(sprintf('The email address of %s (id %d) is now [%s]; it was %s. They are signed out everywhere.', OutputFormatter::escape($member->name), $member->getKey(), $shownEmail, $was));
        $this->line(match (true) {
            ExternalSignInOnly::inForce() => 'The member signs in with an external account. Where the service owns its addresses, one with the new address is connected at the next sign-in unless another is connected.',
            SiteMail::enabled() => 'The member now sets a new password with the new address at '.route('password.request').' and signs in with it.',
            default => 'This site sends no mail, so php artisan openpne:member:password-page '.$member->getKey().' prints the page where the member sets a new password.',
        });
        if ($member->holdsSecondFactor()) {
            $this->line('Two-factor authentication stays on. If they lost that too: php artisan openpne:member:disable-mfa '.OutputFormatter::escape(escapeshellarg($email)));
        }
        if ($member->is_login_rejected) {
            $this->line('Their login is rejected, so they cannot sign in until an administrator allows it in the member list.');
        }

        return self::SUCCESS;
    }

    private function refuse(string $message): int
    {
        $this->getOutput()->getErrorStyle()->error($message);

        return self::FAILURE;
    }
}
