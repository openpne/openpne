<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\EndEveryWayIn;
use App\Auth\PassportKeys;
use App\Console\Commands\Concerns\SpeaksShellLanguage;
use App\Files\ImageFastPath;
use App\Setup\EncryptedRows;
use App\Setup\EnvFile;
use App\Setup\SetupHost;
use App\Setup\SetupLock;
use App\SiteCheck\SiteLayout;
use App\Support\SecurityLog;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\Encrypter as EncrypterContract;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Laravel\Passport\Passport;
use RuntimeException;
use Throwable;

/**
 * For the day `.env`, a backup or the server got into other hands (docs/internals/security.md, "Replacing the site's keys").
 * The old APP_KEY stays in APP_PREVIOUS_KEYS until everything is written again, so a run that broke off is finished by running it again.
 */
class ReplaceKeysCommand extends Command
{
    use SpeaksShellLanguage;

    private const TEXTS = 'replace_keys';

    /** Passwords of other services: only there can they be changed. */
    private const ELSEWHERE = [
        'DB_PASSWORD', 'DB_URL', 'REDIS_PASSWORD', 'REDIS_URL', 'MEMCACHED_PASSWORD', 'MAIL_PASSWORD', 'MAIL_URL',
        'AWS_SECRET_ACCESS_KEY', 'POSTMARK_API_KEY', 'RESEND_API_KEY', 'SLACK_BOT_USER_OAUTH_TOKEN',
        // The sidecar and the site have to change together.
        'OPENPNE_IMGPROXY_KEY', 'OPENPNE_IMGPROXY_SALT',
        // Given as text, not as files this could write.
        'PASSPORT_PRIVATE_KEY',
    ];

    /** One for each identity provider, under the name the operator gave it. */
    private const PROVIDER_SECRET = '/^OPENPNE_SIGN_IN_\w+_CLIENT_SECRET$/D';

    /** What this writes to `.env`. */
    private const NAMES = [
        'APP_KEY', 'APP_PREVIOUS_KEYS', 'OPENPNE_VAPID_PUBLIC_KEY', 'OPENPNE_VAPID_PRIVATE_KEY', 'OPENPNE_LIVE_SECRET', 'OPENPNE_CAPTCHA_HMAC_KEY',
    ];

    protected $signature = 'openpne:replace-keys
        {--force : Do not ask first}
        {--json : Print what was done and what is left as one line of JSON; needs --force}';

    protected $description = 'Replace the site\'s keys and sign everyone out, after .env, a backup or the server got into other hands';

    public function handle(SetupHost $host): int
    {
        $layout = $this->laravel->bound(SiteLayout::class) ? $this->laravel->make(SiteLayout::class) : SiteLayout::of($this->laravel);
        $path = $layout->envFile;

        $refusal = $this->refusal($path);
        if ($refusal === null) {
            // Held while the question waits too: two runs would each write rows under a key the other then throws away.
            try {
                $lock = SetupLock::take($layout->storage.'/framework/'.SetupLock::FILE);
            } catch (RuntimeException $e) {
                return $this->refuse('env_unwritten', ['reason' => $e->getMessage()]);
            }
            // Asked again, as another run may have ended in between.
            $refusal = $lock === null ? ['running'] : $this->refusal($path);
        }
        if ($refusal !== null) {
            return $this->refuse(...$refusal);
        }
        if (! $this->option('force')) {
            $this->say('plan');
            if ($this->option('json') || ! $this->input->isInteractive()) {
                return $this->refuse('needs_force');
            }
            if (! $this->confirm($this->text('ask'))) {
                return self::FAILURE;
            }
        }

        $values = $this->newValues($host);
        $wasDown = $this->laravel->isDownForMaintenance();
        if (! $wasDown) {
            $this->callSilently('down', ['--retry' => 60]);
        }

        try {
            $unread = EnvFile::setAll($path, $values, keepsGroup: true);
            $refusal = $unread === null ? null : ['env_line', ['path' => $path, 'name' => $unread]];
        } catch (Throwable $e) {
            $refusal = ['env_unwritten', ['reason' => $e->getMessage()]];
        }
        if ($refusal !== null) {
            // Nothing has changed yet.
            if (! $wasDown) {
                $this->callSilently('up');
            }

            return $this->refuse(...$refusal);
        }

        try {
            $done = $this->replace($path, $values);
        } catch (Throwable $e) {
            report($e);

            // Left in maintenance: the next run finishes it.
            return $this->refuse('broke_off', ['reason' => $e->getMessage()]);
        }

        // A worker holds the old key until it starts again.
        $this->callSilently('queue:restart');
        if (! $wasDown) {
            $this->callSilently('up');
        }
        SecurityLog::event('site.keys_replaced', ['via' => 'cli', 'connections' => $done['connections'], 'unreadable' => $done['unreadable']]);

        $this->option('json') ? $this->line((string) json_encode($done, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) : $this->tell($done, $wasDown);

        return self::SUCCESS;
    }

    /** @return array{string, array<string, string>}|null */
    private function refusal(string $path): ?array
    {
        if (! is_file($path) || ! is_readable($path)) {
            return ['no_env', ['path' => $path]];
        }
        // Each is replaced by a new file, which would belong to whoever runs this and be closed to the site.
        foreach ([$path, Passport::keyPath('oauth-private.key'), Passport::keyPath('oauth-public.key')] as $file) {
            if (function_exists('posix_geteuid') && is_file($file) && fileowner($file) !== posix_geteuid()) {
                return ['other_user', ['path' => $file, 'user' => posix_getpwuid((int) fileowner($file))['name'] ?? (string) fileowner($file)]];
            }
        }
        $directory = dirname(realpath($path) ?: $path);
        if (! is_writable($directory)) {
            return ['unwritable', ['path' => $directory]];
        }
        $given = array_values(array_filter(self::NAMES, self::givenByTheEnvironment(...)));
        if ($given !== []) {
            return ['key_elsewhere', ['path' => $path, 'names' => implode(', ', $given)]];
        }
        $key = EnvFile::asEnv(EnvFile::read(File::get($path))['APP_KEY'] ?? null);

        return $key === '' || $key !== config('app.key') ? ['key_changed', ['path' => $path]] : null;
    }

    /** Whether a variable of the process has the name, which wins over `.env` whatever is written there. */
    private static function givenByTheEnvironment(string $name): bool
    {
        $variables = Env::getRepository();

        // It writes over what it read from the file itself, and over nothing else.
        return $variables->has($name) && ! $variables->set($name, (string) $variables->get($name));
    }

    /** @return array<string, string> */
    private function newValues(SetupHost $host): array
    {
        $values = [
            // With the new key in one write, so that a run killed at any point leaves a site that reads everything.
            'APP_PREVIOUS_KEYS' => implode(',', array_unique([(string) config('app.key'), ...config('app.previous_keys')])),
            'APP_KEY' => 'base64:'.base64_encode(Encrypter::generateKey((string) config('app.cipher'))),
        ];
        if (filled(config('webpush.vapid.private_key'))) {
            $pair = $host->pushKeys();
            $values += ['OPENPNE_VAPID_PUBLIC_KEY' => $pair['publicKey'], 'OPENPNE_VAPID_PRIVATE_KEY' => $pair['privateKey']];
        }
        foreach (['OPENPNE_LIVE_SECRET' => 'openpne.live.secret', 'OPENPNE_CAPTCHA_HMAC_KEY' => 'openpne.captcha.hmac_key'] as $name => $setting) {
            if (filled(config($setting))) {
                $values[$name] = bin2hex(random_bytes(32));
            }
        }

        return $values;
    }

    /**
     * @param  array<string, string>  $values  as `.env` has them by now
     * @return array{sessions: int, connections: int, invitations: int, rewritten: int, unreadable: int, authenticators: int, ai_destinations: int, replaced: list<string>, elsewhere: list<string>, queue: string|null, live: bool}
     */
    private function replace(string $path, array $values): array
    {
        $cipher = (string) config('app.cipher');
        $old = [(string) config('app.key'), ...config('app.previous_keys')];
        $new = $values['APP_KEY'];
        $replaced = array_values(array_diff(array_keys($values), ['APP_PREVIOUS_KEYS']));

        $reader = (new Encrypter(self::bytes($new), $cipher))->previousKeys(array_map(self::bytes(...), array_unique($old)));
        $writer = new Encrypter(self::bytes($new), $cipher);
        config(['app.key' => $new, 'app.previous_keys' => []]);
        $this->laravel->instance('encrypter', $writer);
        $this->laravel->forgetInstance(EncrypterContract::class);
        Crypt::clearResolvedInstance('encrypter');

        if (PassportKeys::present() && ! config('passport.private_key')) {
            $files = [Passport::keyPath('oauth-private.key'), Passport::keyPath('oauth-public.key')];
            $modes = array_map(static fn (string $file): int => fileperms($file) & 0o777, $files);
            if ($this->callSilently('passport:keys', ['--force' => true]) !== self::SUCCESS) {
                throw new RuntimeException('storage/oauth-private.key could not be replaced.');
            }
            // Passport closes them to the group, through which the web server may read them.
            array_map(chmod(...), $files, $modes);
            $replaced[] = 'storage/oauth-*.key';
        }

        $ended = EndEveryWayIn::now();
        // Last, so that a request still running when the site went down has written what it was about to.
        [$rewritten, $unreadable] = EncryptedRows::rewrite($reader, $writer);
        ImageFastPath::sync();
        if (EnvFile::set($path, 'APP_PREVIOUS_KEYS', '') !== null) {
            throw new RuntimeException("APP_PREVIOUS_KEYS could not be written to {$path}.");
        }

        $env = EnvFile::read(File::get($path));

        return $ended + [
            'rewritten' => $rewritten,
            'unreadable' => $unreadable,
            'authenticators' => DB::table('members')->whereNotNull('two_factor_confirmed_at')->orWhereNotNull('two_factor_recovery_codes')->count(),
            'ai_destinations' => DB::table('ai_call_destinations')->count(),
            'replaced' => $replaced,
            'elsewhere' => array_values(array_filter([...self::ELSEWHERE, ...preg_grep(self::PROVIDER_SECRET, array_keys($env)) ?: []], static fn (string $name): bool => EnvFile::asEnv($env[$name] ?? null) !== '')),
            'queue' => self::unreachableQueue(),
            'live' => isset($values['OPENPNE_LIVE_SECRET']),
        ];
    }

    /** @param  array<string, mixed>  $done */
    private function tell(array $done, bool $wasDown): void
    {
        $this->say('done', style: 'info');
        $this->say('done_keys', ['list' => implode(', ', $done['replaced'])]);
        $this->say('done_ended', ['sessions' => $done['sessions'], 'connections' => $done['connections'], 'invitations' => $done['invitations']]);
        $this->say('done_rewritten', ['count' => $done['rewritten']]);
        $this->line('');
        $this->say('left', style: 'comment');
        foreach ($done['elsewhere'] as $name) {
            $this->say('left_elsewhere', ['name' => $name]);
        }
        if ($done['live']) {
            $this->say('left_live');
        }
        if ($done['queue'] !== null) {
            $this->say('left_queue', ['name' => $done['queue']]);
        }
        if ($done['unreadable'] > 0) {
            $this->say('left_unreadable', ['count' => $done['unreadable']]);
        }
        $this->say('left_backup');
        if ($wasDown) {
            $this->say('left_down');
        }
        $this->line('');
        $this->say('ask_members', style: 'comment');
        $this->say('ask_passwords');
        if ($done['authenticators'] > 0) {
            $this->say('ask_authenticators', ['count' => $done['authenticators']]);
        }
        if ($done['ai_destinations'] > 0) {
            $this->say('ask_destinations', ['count' => $done['ai_destinations']]);
        }
        $this->say('ask_reconnect');
    }

    /** The queue in use, where work waits that is not in the database and was perhaps encrypted under the old key. */
    private static function unreachableQueue(): ?string
    {
        $default = (string) config('queue.default');
        $names = config("queue.connections.{$default}.driver") === 'failover' ? (array) config("queue.connections.{$default}.connections") : [$default];
        foreach ($names as $name) {
            if (! in_array(config("queue.connections.{$name}.driver"), ['sync', 'deferred', 'background', 'null', 'database'], true)
                && rescue(static fn (): bool => Queue::connection($name)->size() > 0, true)) {
                return $name;
            }
        }

        return null;
    }

    private static function bytes(string $key): string
    {
        return str_starts_with($key, 'base64:') ? (string) base64_decode(substr($key, 7)) : $key;
    }
}
