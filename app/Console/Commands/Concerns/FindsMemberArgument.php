<?php

namespace App\Console\Commands\Concerns;

use App\Features\Member\Actions\AdministratorRoleResult;
use App\Models\Member;
use Illuminate\Support\Str;
use Symfony\Component\Console\Formatter\OutputFormatter;

/** For a command whose `member` argument is a member's id, email address or login ID. */
trait FindsMemberArgument
{
    private function memberArgument(): ?Member
    {
        $given = Str::trim((string) $this->argument('member'));

        if (preg_match('/\A[1-9][0-9]*\z/', $given) === 1) {
            return Member::find($given);
        }
        $name = Str::lower($given);

        // An address imported from OpenPNE 3 may have no "@".
        return (str_contains($name, '@') ? null : Member::where('login_id', $name)->first()) ?? Member::where('email', $name)->first();
    }

    private function shownMemberArgument(): string
    {
        return OutputFormatter::escape(Str::trim((string) $this->argument('member')));
    }

    /** Exit 0 only when the role is now as asked; a refusal goes to stderr. */
    private function answer(AdministratorRoleResult $result, string $message): int
    {
        if ($result->succeeded()) {
            $this->info($message);

            return self::SUCCESS;
        }

        $this->getOutput()->getErrorStyle()->error($message);

        return self::FAILURE;
    }
}
