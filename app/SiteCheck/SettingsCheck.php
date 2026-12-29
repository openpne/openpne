<?php

declare(strict_types=1);

namespace App\SiteCheck;

use App\Auth\External\Provider;
use App\Auth\External\ProviderClient;
use App\Auth\ProxySignIn\ProxySignIn;
use App\Auth\SignedToken\PublishedKeys;
use App\Features\Auth\RegistrationMode;
use App\Models\ExternalAccount;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\MailFromAddress;
use App\Support\SiteMail;
use App\Support\SnsSettingKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/** The settings openpne:check and the admin dashboard both judge; reads configuration and the database only. */
final class SettingsCheck
{
    public const STALE_JOB_SECONDS = 600;

    private const FAILED_JOB_DAYS = 7;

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

    /** A browser drops a cookie of another domain, and nobody stays signed in. */
    public function sessionDomain(): ?Finding
    {
        $domain = strtolower(ltrim((string) config('session.domain'), '.'));
        $host = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        return $domain === '' || $host === '' || $host === $domain || str_ends_with($host, '.'.$domain)
            ? null
            : Finding::fail('session.domain', 'session_domain_other');
    }

    /** The framework goes on without a log of that name, and what goes wrong is written elsewhere or nowhere. */
    public function log(): ?Finding
    {
        $unknown = array_filter(self::unknownLogs((string) config('logging.default')), static fn (string $name): bool => $name !== '');

        return $unknown === [] ? null : Finding::warn('log', 'log_unknown', ['value' => implode(', ', $unknown)]);
    }

    /** @return list<string> */
    private static function unknownLogs(string $channel, int $depth = 0): array
    {
        $config = config("logging.channels.{$channel}");
        if (! is_array($config)) {
            return [$channel];
        }
        if (($config['driver'] ?? null) !== 'stack' || $depth > 3) {
            return [];
        }

        return array_values(array_unique(array_merge(...array_map(
            static fn (mixed $inner): array => self::unknownLogs(trim((string) $inner), $depth + 1),
            array_values((array) ($config['channels'] ?? [])),
        ))));
    }

    /** Named by the lines of .env that ask for it, as the failure itself comes up wherever a setting is first read. */
    public function redis(): ?Finding
    {
        $cache = (string) config('cache.default');
        $queue = (string) config('queue.default');
        $uses = array_filter([
            'CACHE_STORE' => config("cache.stores.{$cache}.driver") === 'redis' ? config("cache.stores.{$cache}.connection") : null,
            'QUEUE_CONNECTION' => config("queue.connections.{$queue}.driver") === 'redis' ? config("queue.connections.{$queue}.connection") : null,
            'SESSION_DRIVER' => config('session.driver') === 'redis' ? (config('session.connection') ?? 'default') : null,
        ]);
        if ($uses === []) {
            return null;
        }
        $list = ['list' => implode(', ', array_keys($uses))];
        if (config('database.redis.client') === 'phpredis' && ! extension_loaded('redis')) {
            return Finding::fail('redis', 'redis_extension', $list);
        }

        try {
            foreach (array_unique($uses) as $connection) {
                Redis::connection((string) $connection)->ping();
            }
        } catch (Throwable $e) {
            return Finding::fail('redis', 'redis_down', [...$list, 'reason' => InstalledCheck::firstLine($e->getMessage())]);
        }

        return Finding::ok('redis', 'redis');
    }

    /** What the worker gave up on, a mail above all, which nobody hears of otherwise. */
    public function failedJobs(string $php): ?Finding
    {
        if (! str_starts_with((string) config('queue.failed.driver'), 'database')) {
            return null;
        }
        try {
            $count = DB::connection(config('queue.failed.database'))
                ->table((string) config('queue.failed.table'))
                ->where('failed_at', '>=', now()->subDays(self::FAILED_JOB_DAYS))
                ->count();
        } catch (Throwable) {
            return null;
        }

        return $count === 0 ? null : Finding::warn('queue.failed', 'queue_failed', ['count' => $count, 'days' => self::FAILED_JOB_DAYS, 'php' => $php]);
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
        if (! SiteMail::enabled()) {
            return Finding::ok('site.admin_mail', 'site_admin_mail_unused');
        }
        if (MailFromAddress::isConfigured((string) SnsSettingKey::AdminMailAddress->decode($this->settings->stored(SnsSettingKey::AdminMailAddress)))) {
            return Finding::ok('site.admin_mail', 'site_admin_mail');
        }

        return MailFromAddress::isConfigured((string) config('mail.from.address'))
            ? Finding::warn('site.admin_mail', 'site_admin_mail_placeholder')
            : Finding::warn('site.admin_mail', 'site_admin_mail_sender');
    }

    /** Null while none of it is set. */
    public function proxySignIn(): ?Finding
    {
        if (! ProxySignIn::enabled()) {
            return ProxySignIn::setting('issuer') === '' && ProxySignIn::setting('audience') === ''
                ? null
                : Finding::fail('proxy_sign_in', 'proxy_sign_in_half');
        }

        try {
            PublishedKeys::at(ProxySignIn::keysUrl())->read();
        } catch (Throwable $e) {
            return Finding::fail('proxy_sign_in', 'proxy_sign_in_keys', ['url' => ProxySignIn::keysUrl(), 'reason' => InstalledCheck::firstLine($e->getMessage())]);
        }

        return Finding::ok('proxy_sign_in', 'proxy_sign_in', ['issuer' => ProxySignIn::setting('issuer')]);
    }

    /** @return list<Finding> one for each provider named in `.env` */
    public function signInProviders(): array
    {
        return array_map(static function (string $key): Finding {
            $provider = Provider::from($key);
            $lacks = $provider->lacks();
            if ($lacks !== []) {
                return $lacks === ['PROVIDERS']
                    ? Finding::fail('sign_in_provider', 'sign_in_provider_key', ['provider' => $key])
                    : Finding::fail('sign_in_provider', 'sign_in_provider_lacks', ['provider' => $key, 'settings' => implode(', ', $lacks)]);
            }

            try {
                app(ProviderClient::class)->metadata($provider, fresh: true);
            } catch (Throwable $e) {
                return Finding::fail('sign_in_provider', 'sign_in_provider_unread', ['provider' => $provider->name, 'issuer' => $provider->issuer, 'reason' => InstalledCheck::firstLine($e->getMessage())]);
            }

            return Finding::ok('sign_in_provider', 'sign_in_provider', ['provider' => $provider->name, 'url' => $provider->callbackUrl()]);
        }, Provider::keys());
    }

    /** @return list<Finding> one for each provider that is to register people */
    public function registeringProviders(): array
    {
        return array_values(array_filter(array_map(static function (Provider $provider): ?Finding {
            if ($provider->registers === []) {
                return null;
            }
            $setting = 'OPENPNE_SIGN_IN_'.strtoupper($provider->key);
            $about = ['provider' => $provider->name, 'registers' => $setting.'_REGISTERS', 'owns' => $setting.'_OWNS_ADDRESSES', 'domains' => implode(', ', $provider->registers)];
            $wrong = $provider->registersWrongly();

            if ($wrong !== null) {
                return Finding::fail('sign_in_registers', 'sign_in_registers_'.$wrong, $about);
            }
            if (RegistrationMode::current() === RegistrationMode::Closed) {
                return Finding::warn('sign_in_registers', 'sign_in_registers_closed', $about);
            }
            $unknown = self::unknownTo($provider);

            return $unknown === 0 ? Finding::ok('sign_in_registers', 'sign_in_registers', $about) : Finding::warn('sign_in_registers', 'sign_in_registers_unknown', $about + ['count' => $unknown]);
        }, Provider::all())));
    }

    /** @return list<Finding> one for each provider that is to be asked after its accounts */
    public function watchedProviders(): array
    {
        return array_values(array_filter(array_map(static function (Provider $provider): ?Finding {
            if (! filter_var(config("openpne.sign_in_providers.{$provider->key}.signs_out_stopped"), FILTER_VALIDATE_BOOL)) {
                return null;
            }
            $about = ['provider' => $provider->name];
            if (($why = Provider::cannotBeAsked($provider->key)) !== null) {
                return Finding::warn('sign_in_stopped', 'sign_in_stopped_'.$why, $about + ['setting' => 'OPENPNE_SIGN_IN_'.strtoupper($provider->key).'_SIGNS_OUT_STOPPED']);
            }
            // One found stopped is not counted: its member is logged out.
            $unasked = ExternalAccount::where('issuer_hash', hash('sha256', $provider->issuer))->whereNotNull('asked_at')->whereNull('refresh_token')->whereNull('stopped_at')->count();

            return $unasked === 0 ? Finding::ok('sign_in_stopped', 'sign_in_stopped', $about) : Finding::warn('sign_in_stopped', 'sign_in_stopped_unasked', $about + ['count' => $unasked]);
        }, Provider::all())));
    }

    /** The members whom neither an account nor their address tells the provider's from a newcomer, and who would register again. */
    private static function unknownTo(Provider $provider): int
    {
        return Member::query()->whereNull('owner_member_id')
            ->whereNotIn('id', ExternalAccount::where('issuer_hash', hash('sha256', $provider->issuer))->select('member_id'))
            ->where(static fn (Builder $address): Builder => $address->whereNull('email')->when($provider->registers !== ['*'], static fn (Builder $elsewhere): Builder => $elsewhere->orWhereNot(static function (Builder $theirs) use ($provider): void {
                foreach ($provider->registers as $domain) {
                    $theirs->orWhereRaw('lower(email) like ?', ['%@'.$domain]);
                }
            })))
            ->count();
    }

    /** Null while passwords are used. */
    public function externalSignInOnly(): ?Finding
    {
        if (! filter_var(config('openpne.external_sign_in_only'), FILTER_VALIDATE_BOOL)) {
            return null;
        }
        $providers = Provider::all();
        if ($providers === []) {
            return Finding::fail('external_sign_in_only', 'external_sign_in_only_ignored');
        }

        $byAddress = array_any($providers, static fn (Provider $provider): bool => $provider->ownsAddresses);
        $shutOut = Member::query()->whereNull('owner_member_id')->where('is_login_rejected', false)
            ->when($byAddress, static fn (Builder $others): Builder => $others->whereNull('email'))
            ->whereNotIn('id', ExternalAccount::whereIn('issuer_hash', array_values(array_map(static fn (Provider $provider): string => hash('sha256', $provider->issuer), $providers)))->select('member_id'))
            ->count();
        $names = ['providers' => implode(', ', array_column($providers, 'name'))];

        return $shutOut === 0
            ? Finding::ok('external_sign_in_only', 'external_sign_in_only', $names)
            : Finding::warn('external_sign_in_only', 'external_sign_in_only_shut_out', $names + ['count' => $shutOut]);
    }

    public function queue(): ?Finding
    {
        $name = (string) config('queue.default');
        $driver = (string) config("queue.connections.{$name}.driver");
        if ($driver !== 'database') {
            return Finding::ok('queue', 'queue_driver', ['driver' => $driver]);
        }

        try {
            $stale = DB::connection(config("queue.connections.{$name}.connection"))
                ->table((string) config("queue.connections.{$name}.table", 'jobs'))
                ->whereNull('reserved_at')
                ->where('available_at', '<=', now()->getTimestamp() - self::STALE_JOB_SECONDS)
                ->count();
        } catch (Throwable) {
            return null;
        }

        return $stale === 0
            ? Finding::ok('queue', 'queue_database')
            : Finding::fail('queue', 'queue_stale', ['count' => $stale]);
    }

    public function mail(): Finding
    {
        if (! SiteMail::enabled()) {
            return Finding::ok('mail', 'mail_off');
        }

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
