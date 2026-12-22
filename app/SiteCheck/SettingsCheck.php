<?php

declare(strict_types=1);

namespace App\SiteCheck;

use App\Services\SnsSettingService;
use App\Support\MailFromAddress;
use App\Support\SnsSettingKey;
use Illuminate\Support\Facades\DB;
use Throwable;

/** The settings openpne:check and the admin dashboard both judge; reads configuration and the database only. */
final class SettingsCheck
{
    public const STALE_JOB_SECONDS = 600;

    /** What config/app.php and .env.example name a site nobody has named. */
    private const INITIAL_NAME = 'OpenPNE';

    public function __construct(private readonly SnsSettingService $settings) {}

    public function environment(): Finding
    {
        return config('app.env') === 'production'
            ? Finding::ok('app.env', 'app_env')
            : Finding::fail('app.env', 'app_env_other', ['value' => (string) config('app.env')]);
    }

    public function debug(): Finding
    {
        return config('app.debug')
            ? Finding::fail('app.debug', 'app_debug_on')
            : Finding::ok('app.debug', 'app_debug');
    }

    public function appUrl(): Finding
    {
        $url = (string) config('app.url');
        if (InstalledCheck::usableAppUrl(rtrim($url, '/'))) {
            return Finding::ok('app.url', 'app_url', ['url' => $url]);
        }

        return Finding::fail('app.url', InstalledCheck::subpathAppUrl(rtrim($url, '/')) ? 'app_url_subpath' : 'app_url_unusable', ['url' => InstalledCheck::shownUrl($url)]);
    }

    /** A stored name counts as chosen whatever it is, so a site may keep the initial one by saving it. */
    public function siteName(): Finding
    {
        return $this->settings->stored(SnsSettingKey::SnsName) === null && config('app.name') === self::INITIAL_NAME
            ? Finding::warn('site.name', 'site_name_initial', ['name' => self::INITIAL_NAME])
            : Finding::ok('site.name', 'site_name');
    }

    public function administratorAddress(): Finding
    {
        if (MailFromAddress::isConfigured((string) SnsSettingKey::AdminMailAddress->decode($this->settings->stored(SnsSettingKey::AdminMailAddress)))) {
            return Finding::ok('site.admin_mail', 'site_admin_mail');
        }

        return MailFromAddress::isConfigured((string) config('mail.from.address'))
            ? Finding::warn('site.admin_mail', 'site_admin_mail_placeholder')
            : Finding::warn('site.admin_mail', 'site_admin_mail_sender');
    }

    public function queue(): ?Finding
    {
        $name = (string) config('queue.default');
        $driver = (string) config("queue.connections.{$name}.driver");
        if ($driver !== 'database') {
            return Finding::ok('queue', 'queue_driver', ['driver' => $driver]);
        }

        try {
            $jobs = DB::connection(config("queue.connections.{$name}.connection"))
                ->table((string) config("queue.connections.{$name}.table", 'jobs'));
            $now = now()->getTimestamp();
            $stale = (clone $jobs)->whereNull('reserved_at')->where('available_at', '<=', $now - self::STALE_JOB_SECONDS)->count();
            // A worker marks the job it is on; a mark past retry_after is taken for that of a killed one, as the queue takes it.
            $worked = $stale > 0 && $jobs->where('reserved_at', '>', $now - (int) config("queue.connections.{$name}.retry_after", 90))->exists();
        } catch (Throwable) {
            return null;
        }

        return match (true) {
            $stale === 0 => Finding::ok('queue', 'queue_database'),
            $worked => Finding::ok('queue', 'queue_behind', ['count' => $stale]),
            default => Finding::fail('queue', 'queue_stale', ['count' => $stale]),
        };
    }

    public function mail(): Finding
    {
        $mailer = (string) config('mail.default');
        $transport = (string) config("mail.mailers.{$mailer}.transport");

        return match ($transport) {
            'log' => $this->logKeepsDebug((string) (config("mail.mailers.{$mailer}.channel") ?? config('logging.default')))
                ? Finding::warn('mail', 'mail_log')
                : Finding::warn('mail', 'mail_log_discarded'),
            'array' => Finding::warn('mail', 'mail_array'),
            default => Finding::ok('mail', 'mail', ['transport' => $transport]),
        };
    }

    /** The log transport writes at debug, so a channel set above it keeps nothing of a mail. */
    private function logKeepsDebug(string $channel, int $depth = 0): bool
    {
        $config = config("logging.channels.{$channel}");
        if (! is_array($config) || $depth > 3) {
            return true;
        }
        if (($config['driver'] ?? null) === 'stack') {
            foreach ((array) ($config['channels'] ?? []) as $inner) {
                if ($this->logKeepsDebug(trim((string) $inner), $depth + 1)) {
                    return true;
                }
            }

            return false;
        }

        return ($config['driver'] ?? null) !== 'null' && strtolower((string) ($config['level'] ?? 'debug')) === 'debug';
    }
}
