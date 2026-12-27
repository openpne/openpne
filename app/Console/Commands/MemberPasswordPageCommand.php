<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\FindsMemberArgument;
use App\Features\PasswordHelp\PasswordHelp;
use App\Support\SecurityLog;
use Illuminate\Console\Command;

/** On the server only: whoever holds the page sets the member's password, so no screen gives it to an administrator. */
class MemberPasswordPageCommand extends Command
{
    use FindsMemberArgument;

    protected $signature = 'openpne:member:password-page {member : The member\'s id, login ID or email address}';

    protected $description = 'Print a page where a member no mail reaches sets a new password';

    public function handle(): int
    {
        $member = $this->memberArgument();
        if ($member === null || ! PasswordHelp::serves($member)) {
            $this->error($member === null ? 'No such member: '.$this->shownMemberArgument() : 'This member resets the password by email.');

            return self::FAILURE;
        }
        SecurityLog::event('password.page_printed', ['member_id' => (int) $member->getKey(), 'actor' => 'cli']);
        $this->line(route('password_help.show', ['token' => PasswordHelp::openByOperator($member)]));
        $this->info('It works once, for 24 hours. Give it only to '.$member->name.'.');

        return self::SUCCESS;
    }
}
