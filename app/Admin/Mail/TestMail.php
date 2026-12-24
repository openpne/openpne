<?php

declare(strict_types=1);

namespace App\Admin\Mail;

use App\Console\Commands\CheckCommand;
use App\SiteCheck\Finding;
use App\SiteCheck\MailTest;
use App\SiteCheck\SettingsCheck;
use App\SiteCheck\Verdict;

/** Sends a test mail through every mailer of the site, and says how it went (docs/internals/runtime.md, "Test mail"). */
final readonly class TestMail
{
    public function __construct(private MailTest $test, private SettingsCheck $check) {}

    /** @return array{status: string}|array{error: string} the message for the next page, of several lines */
    public function send(string $address): array
    {
        $mailers = MailTest::mailers();
        if ($mailers === []) {
            return self::failed(__('The test mail could not be sent'), [__('Mail is not set up on this site, so none is sent. Set the lines that start with MAIL_ in .env.')]);
        }

        $failures = [];
        foreach ($mailers as $mailer) {
            $reason = $this->test->send($mailer, $address);
            if ($reason !== null) {
                $failures[] = count($mailers) > 1 ? "{$mailer}: {$reason}" : $reason;
            }
        }
        if ($failures !== []) {
            return self::failed(count($failures) < count($mailers) ? __('Part of the test mails could not be sent') : __('The test mail could not be sent'), $failures);
        }

        return ['status' => implode("\n", [
            __('The test mail was sent'),
            __('Check that it has arrived at :email. If it has not, look in the spam folder too.', ['email' => $address]),
            // The test itself skips the queue and may leave under an address nobody can answer: say so where the other mails would suffer.
            ...$this->unmet([$this->check->queue(), $this->check->administratorAddress()]),
        ])];
    }

    /**
     * @param  list<string>  $lines
     * @return array{error: string}
     */
    private static function failed(string $title, array $lines): array
    {
        return ['error' => implode("\n", [$title, ...$lines])];
    }

    /**
     * @param  list<Finding|null>  $findings
     * @return list<string>
     */
    private function unmet(array $findings): array
    {
        return array_values(array_map(
            static fn (Finding $finding): string => CheckCommand::translate('check.'.$finding->message, $finding->replace, app()->getLocale()),
            array_filter($findings, static fn (?Finding $finding): bool => $finding !== null && $finding->verdict !== Verdict::Ok),
        ));
    }
}
