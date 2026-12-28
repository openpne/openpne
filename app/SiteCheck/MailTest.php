<?php

declare(strict_types=1);

namespace App\SiteCheck;

use App\Support\MailFromAddress;
use Illuminate\Mail\Mailer;
use Illuminate\Mail\Message;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Address;
use Throwable;

/** Sends one mail at once, past the queue, and says why it could not (docs/internals/runtime.md, "Test mail"). */
final class MailTest
{
    /** For each answer of the server; PHP's 60 s is longer than many web servers let a request take. */
    private const TIMEOUT_SECONDS = 20;

    /**
     * The mailers that take mail out of the site. The ones behind a failover are tried one by one: as a
     * whole it succeeds when its last resort is the log, and hides which of them is broken.
     *
     * @return list<string>
     */
    public static function mailers(): array
    {
        return self::sending((string) config('mail.default'));
    }

    /**
     * @param  list<string>  $seen
     * @return list<string>
     */
    private static function sending(string $mailer, array $seen = []): array
    {
        $settings = self::settings($mailer);

        return match (true) {
            in_array($mailer, $seen, true), in_array($settings['transport'] ?? null, ['log', 'array'], true) => [],
            in_array($settings['transport'] ?? null, ['failover', 'roundrobin'], true) => array_values(array_unique(array_merge(
                ...array_map(fn (mixed $name): array => self::sending((string) $name, [...$seen, $mailer]), array_values((array) ($settings['mailers'] ?? []))),
            ))),
            default => [$mailer],
        };
    }

    /** @return string|null why the mailer did not take the mail; null when it did */
    public function send(string $mailer, string $address): ?string
    {
        try {
            $sent = $this->mailer($mailer)->raw(
                __('An administrator of :site sent this mail from the admin panel to check that the site can send mail.', ['site' => sns_name()]),
                fn (Message $message) => $message
                    ->from(MailFromAddress::sender(), sns_name())
                    ->to($address)
                    ->subject(__('Test mail from :site', ['site' => sns_name()])),
            );
        } catch (Throwable $e) {
            report($e);

            return trim($this->advice($mailer, $e)."\n".$this->withoutSettings($mailer, $e->getMessage()));
        }

        return $sent === null ? __('Something on this site stopped the mail before it was sent.') : null;
    }

    /**
     * Signs in to the mail server and names the sender, without a mail: null where it takes both, and for a mailer that
     * is not SMTP.
     */
    public function refusal(string $mailer): ?string
    {
        try {
            $sender = (new Address(MailFromAddress::sender()))->getEncodedAddress();
        } catch (Throwable) {
            // It can be a setting in the database, which then does not answer: no fault of the mail server.
            $sender = null;
        }
        try {
            $transport = $this->mailer($mailer)->getSymfonyTransport();
            if (! $transport instanceof SmtpTransport) {
                return null;
            }
            $transport->start();
            try {
                if ($sender !== null) {
                    $transport->executeCommand("MAIL FROM:<{$sender}>\r\n", [250]);
                    $transport->executeCommand("RSET\r\n", [250]);
                }
            } finally {
                $transport->stop();
            }
        } catch (Throwable $e) {
            return $this->withoutSettings($mailer, $e->getMessage());
        }

        return null;
    }

    private function mailer(string $name): Mailer
    {
        $mailer = Mail::mailer($name);
        $transport = $mailer->getSymfonyTransport();
        if ($transport instanceof SmtpTransport && ($stream = $transport->getStream()) instanceof SocketStream) {
            $timeout = $stream->getTimeout();
            $stream->setTimeout($timeout > 0 ? min($timeout, self::TIMEOUT_SECONDS) : self::TIMEOUT_SECONDS);
        }

        return $mailer;
    }

    private function advice(string $mailer, Throwable $e): string
    {
        if (! $e instanceof TransportExceptionInterface) {
            return __('A mail setting in .env is missing or wrong. Check the lines that start with MAIL_.');
        }

        $settings = self::settings($mailer);
        if (($settings['transport'] ?? null) !== 'smtp') {
            return '';
        }

        // MAIL_URL wins over the separate lines.
        $lines = fn (string ...$names): array => ['settings' => implode(', ', filled($settings['url'] ?? null) ? ['MAIL_URL'] : $names)];
        $message = $e->getMessage();

        return match (true) {
            Str::startsWith($message, ['Failed to authenticate', 'Failed to find an authenticator']) => __('Could not log in to the mail server. Check :settings in .env.', $lines('MAIL_USERNAME', 'MAIL_PASSWORD')),
            // Its reply can mean anything, a relay refused for want of a login included, so it is left to speak for itself.
            $e instanceof UnexpectedResponseException => __('The mail server refused the mail, for the reason in its reply below. Often it is the login or the sender’s address: :settings in .env.', ['settings' => implode(', ', array_unique([...$lines('MAIL_USERNAME', 'MAIL_PASSWORD'), 'MAIL_FROM_ADDRESS']))]),
            Str::startsWith($message, 'Connection to ') && Str::contains($message, 'timed out') => __('The mail server was too slow to answer this test. Other mails wait longer and may still go out.'),
            default => __('Could not connect to the mail server. Check :settings in .env.', $lines('MAIL_HOST', 'MAIL_PORT', 'MAIL_SCHEME')),
        };
    }

    /**
     * The library and the server both quote what they were given, the user name above all. Each value of
     * the mailer's settings is replaced with the name of the setting, and so is its base64, in which SMTP
     * sends a login. A piece of base64 is taken out whatever it holds: a server may cut the login it quotes.
     */
    private function withoutSettings(string $mailer, string $message): string
    {
        $settings = self::settings($mailer);
        $names = [];
        // Laravel's ses-v2 reads the credentials of ses.
        foreach ([$settings, (array) config('services.'.Str::before((string) ($settings['transport'] ?? ''), '-'))] as $values) {
            array_walk_recursive($values, function (mixed $value, string|int $key) use (&$names): void {
                // MAIL_URL's parser turns digits into a number.
                $value = is_int($value) || is_string($value) ? (string) $value : '';
                if (strlen($value) > 2 && $key !== 'transport' && $key !== 'scheme') {
                    $names[$value] ??= "[{$key}]";
                    $names[base64_encode($value)] ??= "[{$key}]";
                }
            });
        }

        // A type error of the framework ends with the path of the file that made the call.
        $message = mb_scrub(Str::before($message, ', called in '), 'UTF-8');
        // strtr() takes the longest match first, so a host inside a user name does not cut it short.
        $message = strtr($message, $names);
        $message = (string) preg_replace('~(?=[a-z0-9+/]*[A-Z])(?=[A-Z0-9+/]*[a-z])(?=[A-Za-z+/]*[0-9])[A-Za-z0-9+/]{8,}={0,2}~', '[…]', $message);

        return Str::limit(trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $message)), 500);
    }

    /** @return array<string, mixed> as Laravel's mail manager reads them, MAIL_URL taken apart; as written where it cannot be */
    private static function settings(string $mailer): array
    {
        $config = (array) config("mail.mailers.{$mailer}");
        if (filled($config['url'] ?? null)) {
            $parsed = rescue(fn (): array => (new ConfigurationUrlParser)->parseConfiguration($config), [], false);
            if ($parsed !== []) {
                return [...$parsed, 'url' => $config['url'], 'transport' => $parsed['driver'] ?? null];
            }
        }

        return $config;
    }
}
