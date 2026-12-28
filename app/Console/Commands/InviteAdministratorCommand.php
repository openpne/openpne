<?php

namespace App\Console\Commands;

use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\Auth\Actions\IssueRegistrationToken;
use App\Features\Auth\Actions\IssueResult;
use App\Features\Auth\RegistrationTokenSource;
use App\Models\AdminRoleInvite;
use App\Models\RegistrationToken;
use App\Rules\NewEmailAddress;
use App\Rules\NewLoginId;
use App\Support\SecurityLog;
use App\Support\SiteMail;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Stdout carries only the link (or its JSON), written raw; every failure, and the note unless --json,
 * goes to stderr. Issued in every registration mode, closed included, since it is the way back in when
 * no one can sign in to the admin panel (docs/internals/administrators.md, "Inviting an administrator").
 */
class InviteAdministratorCommand extends Command
{
    protected $signature = 'openpne:admin:invite
        {email : The address of the member to be, or a login ID for one without an address}
        {--cancel : End the invite of this address or login ID instead, with its link}
        {--json : Print email, url and expires_at as one line of JSON instead of the bare URL}';

    protected $description = 'Print a registration link whose registration makes the new member an administrator';

    public function handle(IssueRegistrationToken $issue, ExceptionHandler $exceptions): int
    {
        try {
            return $this->invite($issue);
        } catch (Throwable $e) {
            // The console kernel would render it to stdout, also when report() throws because no log is writable.
            $exceptions->renderForConsole($this->getOutput()->getErrorStyle(), $e);
            try {
                $exceptions->report($e);
            } catch (Throwable) {
            }

            return self::FAILURE;
        }
    }

    private function invite(IssueRegistrationToken $issue): int
    {
        $stderr = $this->getOutput()->getErrorStyle();
        $email = Str::lower(Str::trim((string) $this->argument('email')));
        $shown = OutputFormatter::escape($email);

        $loginIds = SiteMail::optionalForMembers();
        if ($this->option('cancel')) {
            return $this->cancel($email, $shown);
        }

        $signIn = $loginIds && NewLoginId::accepts($email) ? 'login_id' : 'email';
        if ($signIn === 'email' && Validator::make(['email' => $email], ['email' => NewEmailAddress::rules()])->fails()) {
            $stderr->error($loginIds
                ? "[{$shown}] is neither an email address nor a login ID (3 to 32 lowercase letters, digits, and . _ -, beginning with a letter)."
                : "[{$shown}] is not an email address. A login ID is taken where the site sends no mail or lets people register without an address.");

            return self::FAILURE;
        }

        $expiresAt = null;
        $link = $issue->unmailedLink($email, RegistrationTokenSource::AdminRoleInvite, function (CarbonInterface $createdAt) use ($email, &$expiresAt): void {
            $expiresAt = $createdAt->copy()->addMinutes((int) config('openpne.registration.token_ttl_minutes'));
            AdminRoleInvite::upsert(
                [['email' => $email, 'expires_at' => $expiresAt->getTimestamp(), 'created_at' => $createdAt]],
                ['email'],
                ['expires_at', 'created_at'],
            );
        });

        if ($link instanceof IssueResult) {
            $stderr->error(match ($link) {
                IssueResult::AlreadyMember => "A member already uses [{$shown}]: make them an administrator with openpne:admin:grant.",
                IssueResult::CapacityFull => 'The site is at its member capacity (php artisan openpne:capacity).',
                IssueResult::Issued => 'No link was issued.',
            });

            return self::FAILURE;
        }

        $expires = $expiresAt->toIso8601ZuluString();
        app(RecordAdminOperation::class)(AdminOperationType::InvitationLinkPrinted, null, details: ['administrator' => true]);
        SecurityLog::event('registration.link_printed', [$signIn => $email, 'via' => 'cli', 'role' => 'admin', 'expires_at' => $expires]);

        $this->output->writeln($this->option('json')
            ? json_encode([$signIn => $email, 'url' => $link, 'expires_at' => $expires], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
            : $link, OutputInterface::OUTPUT_RAW);

        if (! $this->option('json')) {
            $stderr->writeln("Whoever registers as [{$shown}] until {$expires} becomes an administrator, through this link or a newer one for the same. The link works once and is built from APP_URL.");
        }

        return self::SUCCESS;
    }

    /** The registration link goes too, whichever source it has: it was made for an administrator to be. */
    private function cancel(string $email, string $shown): int
    {
        $cancelled = DB::transaction(static function () use ($email): bool {
            // A registration locks the link first and reads the invite after.
            RegistrationToken::where('email', $email)->lockForUpdate()->get();
            $held = AdminRoleInvite::whereKey($email)->delete() > 0;

            return $held && RegistrationToken::where('email', $email)->delete() >= 0;
        }, attempts: 3);
        if (! $cancelled) {
            $this->getOutput()->getErrorStyle()->error("There is no administrator invite for [{$shown}]. openpne:admin:list shows those there are.");

            return self::FAILURE;
        }

        app(RecordAdminOperation::class)(AdminOperationType::InvitationsRevoked, null, details: ['administrator' => true]);
        SecurityLog::event('registration.link_revoked', ['email' => $email, 'via' => 'cli', 'role' => 'admin']);
        $this->info("The administrator invite for [{$shown}] is over, and its link opens nothing.");

        return self::SUCCESS;
    }
}
