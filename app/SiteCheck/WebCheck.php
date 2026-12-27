<?php

declare(strict_types=1);

namespace App\SiteCheck;

use App\Files\AttachmentLimit;
use App\Files\ImageSourceLimit;
use App\Files\PostImages;
use App\Files\UploadLimit;
use App\Live\LiveHub;
use App\Support\SiteMail;
use Dotenv\Dotenv;
use Illuminate\Contracts\Filesystem\LockTimeoutException;
use Illuminate\Filesystem\LockableFile;
use Illuminate\Support\Facades\File;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

/** The site as the web serves it, judged from files it writes into the site for a few seconds. */
final class WebCheck
{
    public const HEADER = 'X-OpenPNE-Check';

    public const LEFTOVER_SECONDS = 600;

    public const NAME_PATTERN = '/^openpne-check-[0-9a-f]{32}\.(?:txt|php|owner)$/';

    public const LOCK_FILE = 'openpne-check.lock';

    private const CERTIFICATE_DAYS = 14;

    private ?LockableFile $lock = null;

    /** @var list<string> */
    private array $written = [];

    /** @var array<string, string> */
    private array $tokens = [];

    public function __construct(
        private readonly SiteLayout $layout,
        private readonly SiteFetcher $fetcher,
        private readonly PhpCommand $phpCommand,
    ) {}

    /** @return list<Finding> */
    public function run(?string $parentUrl = null): array
    {
        $url = rtrim((string) config('app.url'), '/');
        if (! InstalledCheck::usableAppUrl($url)) {
            return [Finding::unknown('web', InstalledCheck::subpathAppUrl($url) ? 'web_app_url_subpath' : 'web_no_app_url')];
        }
        if ($parentUrl !== null && ! in_array(parse_url($parentUrl, PHP_URL_SCHEME), ['http', 'https'], true)) {
            return [Finding::unknown('web', 'web_parent_url_unusable')];
        }

        $lockFile = $this->layout->storage.'/framework/'.self::LOCK_FILE;
        try {
            $lock = new LockableFile($lockFile, 'c');
        } catch (Throwable) {
            return [Finding::unknown('web', 'web_cannot_write', ['path' => $lockFile])];
        }
        try {
            $lock->getExclusiveLock();
        } catch (LockTimeoutException) {
            $lock->close();

            return [Finding::unknown('web', 'web_busy')];
        }
        $this->lock = $lock;

        try {
            $this->removeLeftovers();

            return $this->probe($url, $parentUrl === null ? null : rtrim($parentUrl, '/'));
        } finally {
            $this->cleanUp();
        }
    }

    /** Safe to call again, and from a signal handler at any point of a run or of this call. */
    public function cleanUp(): void
    {
        foreach ($this->written as $path) {
            @unlink($path);
        }
        $this->written = [];
        $this->tokens = [];
        $lock = $this->lock;
        $this->lock = null;
        $lock?->releaseLock();
        $lock?->close();
    }

    public static function probeSource(string $token, string $ownerFile): string
    {
        return strtr(File::get(__DIR__.'/web-probe.stub'), [
            "'{{token}}'" => var_export($token, true),
            "'{{ownerFile}}'" => var_export($ownerFile, true),
        ]);
    }

    /** @return list<Finding> */
    private function probe(string $url, ?string $parentUrl): array
    {
        $name = 'openpne-check-'.bin2hex(random_bytes(16));
        $public = $this->write($this->layout->public, $name.'.txt');
        if ($public === null) {
            return [Finding::unknown('web', 'web_cannot_write', ['path' => $this->layout->public])];
        }
        $top = $this->write($this->layout->base, $name.'.txt');
        $storage = $this->layout->storageInTree() ? $this->write($this->layout->storage, $name.'.txt') : null;

        $page = $this->fetcher->get("{$url}/{$name}.txt");
        $root = $this->root($page, $url, $name, $public, $top);

        $served = [];
        if ($top !== null && $page->answered($top)) {
            $served[] = $this->layout->base;
        }
        if ($storage !== null && $this->fetcher->get("{$url}/storage/{$name}.txt")->answered($storage)) {
            $served[] = $this->layout->storage;
        }
        $findings = [
            $root,
            ...$this->certificate($page),
            match (true) {
                $served !== [] => Finding::fail('web.tree', 'web_tree_served', ['list' => implode(', ', $served), 'public' => $this->layout->public]),
                // Only a fetch that reached public/ shows where the rest of the site sits from APP_URL.
                $root->verdict === Verdict::Ok => Finding::ok('web.tree', 'web_tree'),
                default => Finding::unknown('web.tree', 'web_tree_unchecked'),
            },
        ];

        if ($root->verdict === Verdict::Ok) {
            $up = $this->up($url);
            // What stops /up stops every page.
            array_push($findings, $up, ...$up->verdict === Verdict::Ok ? $this->screen($url) : [], ...$this->php($url, $name));
            if (config('openpne.live.url') !== '') {
                $findings[] = $this->live($url);
            }
        } else {
            $findings[] = Finding::unknown('web.php', 'web_php_unchecked');
        }

        if ($parentUrl !== null) {
            $findings[] = $this->parent($parentUrl, $name);
        }

        return $findings;
    }

    private function root(FetchedPage $page, string $url, string $name, string $public, ?string $top): Finding
    {
        $replace = ['url' => $url, 'public' => $this->layout->public, 'base' => $this->layout->base];

        if ($page->answered($public)) {
            return Finding::ok('web.root', 'web_root', $replace);
        }
        if ($top !== null && $page->answered($top)) {
            return Finding::fail('web.root', 'web_root_release', $replace);
        }
        if ($page->status === null) {
            return Finding::fail('web.root', match (true) {
                $page->failedWith(7) => 'web_refused',
                $page->failedWith(35, 51, 58, 60) => 'web_certificate',
                default => 'web_unreachable',
            }, [...$replace, 'reason' => $page->reason()]);
        }
        if ($page->status >= 300 && $page->status < 400) {
            return Finding::fail('web.root', 'web_redirect', [...$replace, 'location' => (string) $page->location]);
        }
        // With the release itself served and its 403 working, public/ answers one level down.
        if ($this->fetcher->get("{$url}/public/{$name}.txt")->answered($public)) {
            return Finding::fail('web.root', 'web_root_release', $replace);
        }

        return match ($page->status) {
            403 => Finding::fail('web.root', 'web_root_403', $replace),
            404 => Finding::fail('web.root', 'web_root_404', $replace),
            500 => Finding::fail('web.root', 'web_root_500', $replace),
            200 => Finding::fail('web.root', 'web_root_other', $replace),
            default => Finding::fail('web.root', 'web_root_status', [...$replace, 'status' => $page->status]),
        };
    }

    private function up(string $url): Finding
    {
        $page = $this->fetcher->get("{$url}/up");

        return match (true) {
            str_contains($page->body, '<?php') => Finding::fail('web.up', 'web_up_source'),
            $page->status === 200 => Finding::ok('web.up', 'web_up'),
            // The words of vendor/composer/platform_check.php, which runs before the app can answer.
            str_contains($page->body, 'Composer detected issues in your platform') => Finding::fail('web.up', 'web_up_platform'),
            $page->status === null => Finding::fail('web.up', 'web_up_unreachable', ['reason' => $page->reason()]),
            $page->status === 404 && ! is_file($this->layout->public.'/.htaccess') => Finding::fail('web.up', 'web_up_404_htaccess', ['public' => $this->layout->public]),
            // public/ is served, so what is missing is the rule that sends the rest to index.php.
            $page->status === 404 => Finding::fail('web.up', 'web_up_404', ['path' => $this->layout->public.'/.htaccess']),
            in_array($page->status, [502, 503, 504], true) => Finding::fail('web.up', 'web_up_gateway', ['status' => $page->status]),
            default => Finding::fail('web.up', 'web_up_status', ['status' => $page->status]),
        };
    }

    /**
     * What a visitor gets, as /up needs neither the built files nor a template.
     *
     * @return list<Finding>
     */
    private function screen(string $url): array
    {
        if (! is_file($this->layout->public.'/build/manifest.json') && ! is_file($this->layout->public.'/hot')) {
            return [Finding::fail('web.screen', 'web_build_missing', ['public' => $this->layout->public])];
        }
        if (rescue(fn (): bool => app()->isDownForMaintenance(), true, false)) {
            return [];
        }
        $page = $this->fetcher->get("{$url}/login");

        return [match (true) {
            $page->status === null => Finding::fail('web.screen', 'web_screen_unreachable', ['reason' => $page->reason()]),
            $page->status >= 400 => Finding::fail('web.screen', 'web_screen_status', ['status' => $page->status]),
            $page->status === 200 && trim($page->body) === '' => Finding::fail('web.screen', 'web_screen_empty', ['php' => $this->phpCommand->word()]),
            default => Finding::ok('web.screen', 'web_screen'),
        }];
    }

    /** @return list<Finding> */
    private function certificate(FetchedPage $page): array
    {
        if ($page->certificate === null) {
            return [];
        }
        ['from' => $from, 'to' => $to] = $page->certificate;
        $left = $to - time();

        // One made for six days is renewed when a few are left, one for ninety when thirty are.
        return $left < min(self::CERTIFICATE_DAYS * 86_400, intdiv($to - $from, 6))
            ? [Finding::warn('web.certificate', 'web_certificate_ending', ['days' => max(0, intdiv($left, 86_400))])]
            : [];
    }

    /** Both ways to the hub: from PHP, which tells it of a change, and from the web, where the pages listen. */
    private function live(string $url): Finding
    {
        if (! LiveHub::configured()) {
            return Finding::fail('web.live', 'web_live_secret', ['length' => LiveHub::SECRET_LENGTH]);
        }
        $told = LiveHub::publish('check');
        if ($told === null || $told >= 300) {
            return $told === null
                ? Finding::warn('web.live', 'web_live_down', ['hub' => (string) config('openpne.live.url')])
                : Finding::fail('web.live', 'web_live_refused', ['status' => $told]);
        }
        // Without a ticket the hub refuses, where the site itself would say 404.
        $page = $this->fetcher->get($url.LiveHub::PATH.'?match=check');

        return $page->status === 401
            ? Finding::ok('web.live', 'web_live')
            : Finding::fail('web.live', 'web_live_unreached', ['path' => LiveHub::PATH, 'status' => $page->status ?? $page->reason()]);
    }

    /** @return list<Finding> */
    private function php(string $url, string $name): array
    {
        $token = bin2hex(random_bytes(16));
        $owner = $this->layout->storage.'/framework/'.$name.'.owner';
        $this->written[] = $owner;
        if ($this->write($this->layout->public, $name.'.php', self::probeSource($token, $owner)) === null) {
            return [Finding::unknown('web.php', 'web_cannot_write', ['path' => $this->layout->public])];
        }

        $page = $this->fetcher->get("{$url}/{$name}.php", [self::HEADER => $token]);
        $data = $page->status === 200 ? json_decode($page->body, true) : null;
        if (! is_array($data) || ($data['token'] ?? null) !== $token) {
            return [str_contains($page->body, '<?php')
                ? Finding::fail('web.php', 'web_php_not_run')
                : Finding::fail('web.php', 'web_php_failed', ['status' => $page->status ?? $page->reason()])];
        }

        $large = $this->largeBody("{$url}/{$name}.php", $token);
        $version = (string) ($data['version'] ?? '');
        $sapi = (string) ($data['sapi'] ?? '');
        $ini = is_array($data['ini'] ?? null) ? $data['ini'] : [];
        $loaded = array_map('strtolower', array_map('strval', is_array($data['extensions'] ?? null) ? $data['extensions'] : []));

        return array_values(array_filter([
            version_compare($version, '8.5.0', '<')
                ? Finding::fail('web.php', 'web_php_old', ['version' => $version, 'cli' => PHP_VERSION])
                : Finding::ok('web.php', 'web_php', ['version' => $version, 'sapi' => $sapi, 'cli' => PHP_VERSION]),
            $this->extensions($loaded),
            array_intersect(['bcmath', 'gmp'], $loaded) === []
                ? Finding::warn('web.math', 'web_math_missing')
                : null,
            $this->memory(
                (string) ($ini['memory_limit'] ?? ''),
                filter_var($ini['opcache.enable'] ?? false, FILTER_VALIDATE_BOOLEAN),
                ($data['gd_bundled'] ?? true) !== false,
            ),
            $this->upload((string) ($ini['upload_max_filesize'] ?? ''), (string) ($ini['post_max_size'] ?? '')),
            $large,
            ($data['stores_uploads'] ?? null) === false ? Finding::fail('web.upload_tmp', 'web_upload_tmp') : null,
            match (true) {
                str_starts_with($sapi, 'cgi') && ($ini['opcache.file_cache'] ?? '') === '' => Finding::warn('web.opcache', 'web_cgi_opcache', ['sapi' => $sapi]),
                ! filter_var($ini['opcache.enable'] ?? true, FILTER_VALIDATE_BOOLEAN) => Finding::warn('web.opcache', 'web_opcache_off'),
                default => null,
            },
            $this->mail(is_string($data['mail_enabled'] ?? null) ? $data['mail_enabled'] : null),
            $this->runner((bool) ($data['wrote'] ?? false), $owner, $this->layout->public.'/'.$name.'.php'),
            $this->proxy(
                array_map('strval', is_array($data['proxy_headers'] ?? null) ? $data['proxy_headers'] : []),
                is_string($data['peer'] ?? null) ? $data['peer'] : null,
            ),
        ]));
    }

    /** @param list<string> $loaded */
    private function extensions(array $loaded): Finding
    {
        $missing = BeforeInstallCheck::missingExtensions($loaded);
        $driver = (string) config('database.connections.'.config('database.default').'.driver');
        $pdo = $driver === 'sqlite' ? 'pdo_sqlite' : 'pdo_mysql';
        if (! in_array($pdo, $loaded, true)) {
            $missing[] = $pdo;
        }

        return $missing === []
            ? Finding::ok('web.extensions', 'web_extensions')
            : Finding::fail('web.extensions', 'web_extensions_missing', ['list' => implode(', ', $missing)]);
    }

    /** Under a bundled libgd a decode runs inside memory_limit, which is then judged against the pixel limit it must hold. */
    private function memory(string $value, bool $opcache, bool $bundled): Finding
    {
        $bytes = BeforeInstallCheck::bytes($value);

        if (config('openpne.images.processor') !== 'gd' || $bytes === null || $bytes < 0) {
            return BeforeInstallCheck::enoughMemory($value)
                ? Finding::ok('web.memory', 'web_memory', ['value' => $value])
                : Finding::warn('web.memory', 'web_memory_low', ['value' => $value, 'minimum' => BeforeInstallCheck::MEMORY]);
        }

        $cap = ImageSourceLimit::reachablePixels();
        $fits = ImageSourceLimit::pixelsFor($bytes, $opcache);
        $replace = ['value' => $value, 'cap' => number_format($cap), 'fits' => number_format(max($fits, 0)), 'needed' => ImageSourceLimit::megabytesFor($cap, $opcache).'M'];

        // A system libgd allocates outside memory_limit, which then fails no decode while the process still grows.
        if (! $bundled) {
            return BeforeInstallCheck::enoughMemory($value)
                ? Finding::ok('web.memory', 'web_memory_images_system', $replace)
                : Finding::warn('web.memory', 'web_memory_low', ['value' => $value, 'minimum' => BeforeInstallCheck::MEMORY]);
        }

        return match (true) {
            $fits <= 0 => Finding::warn('web.memory', 'web_memory_images_none', $replace),
            $fits < $cap => Finding::warn('web.memory', 'web_memory_images_low', $replace),
            default => Finding::ok('web.memory', 'web_memory_images', $replace),
        };
    }

    private function upload(string $upload, string $post): Finding
    {
        $cap = max(UploadLimit::bytes(), AttachmentLimit::bytes());
        $uploadBytes = BeforeInstallCheck::bytes($upload);
        $postBytes = BeforeInstallCheck::bytes($post);
        // PHP reads 0 as no limit for both; a compose form carries MAX_IMAGES files at the cap.
        $postFloor = PostImages::MAX_IMAGES * $cap;
        $enough = $uploadBytes !== null && ($uploadBytes === 0 || $uploadBytes >= $cap)
            && $postBytes !== null && ($postBytes === 0 || $postBytes > $postFloor);
        $replace = [
            'upload' => $upload,
            'post' => $post,
            'need_upload' => (int) ceil($cap / 1048576).'M',
            'need_post' => intdiv($postFloor, 1048576) + 1 .'M',
        ];

        return $enough
            ? Finding::ok('web.upload', 'web_upload', $replace)
            : Finding::warn('web.upload', 'web_upload_low', $replace);
    }

    /** The web server has a limit of its own, which PHP does not know of. */
    private function largeBody(string $url, string $token): ?Finding
    {
        $bytes = max(UploadLimit::bytes(), AttachmentLimit::bytes()) + 1048576;
        $page = $this->fetcher->post($url, $bytes, [self::HEADER => $token]);

        // Any other answer may be about something else in front, such as a filter that takes no such request.
        return $page->status === 413
            ? Finding::warn('web.body', 'web_body_refused', ['needed' => intdiv(PostImages::MAX_IMAGES * max(UploadLimit::bytes(), AttachmentLimit::bytes()), 1048576) + 1 .'M', 'size' => intdiv($bytes, 1048576).'M'])
            : null;
    }

    /** The variable set for one PHP and not for the other leaves half the site mailing. */
    private function mail(?string $web): ?Finding
    {
        $stored = Dotenv::parse((string) @file_get_contents($this->layout->envFile))[SiteMail::ENV] ?? 'true';
        $webMails = SiteMail::saysOn($web ?? $stored);
        if ($webMails === SiteMail::enabled()) {
            return null;
        }

        return $webMails
            ? Finding::fail('web.mail', 'web_mail_on')
            : Finding::fail('web.mail', 'web_mail_off');
    }

    private function runner(bool $wrote, string $owner, string $probe): Finding
    {
        clearstatcache();
        if (! $wrote) {
            return Finding::fail('web.runner', 'web_runner_unwritable', ['path' => dirname($owner)]);
        }
        $webOwner = @fileowner($owner);
        $ours = @fileowner($probe);
        if ($webOwner === false || $ours === false) {
            return Finding::unknown('web.runner', 'web_runner_unknown');
        }

        return $webOwner === $ours
            ? Finding::ok('web.runner', 'web_runner')
            : Finding::fail('web.runner', 'web_runner_other');
    }

    /** @param list<string> $headers */
    private function proxy(array $headers, ?string $peer): Finding
    {
        $trusted = config('trustedproxy.proxies');
        $trusted = is_array($trusted) ? $trusted : array_filter(array_map('trim', explode(',', (string) $trusted)));

        if ($trusted === []) {
            return $headers === []
                ? Finding::ok('web.proxy', 'web_proxy_none')
                : Finding::warn('web.proxy', 'web_proxy_untrusted', ['list' => implode(', ', $headers)]);
        }
        // TrustProxies reads `*` and `**` only as the whole value; Request reads REMOTE_ADDR and PRIVATE_SUBNETS in a list.
        if (in_array(config('trustedproxy.proxies'), ['*', '**'], true) || in_array('REMOTE_ADDR', $trusted, true)) {
            return Finding::ok('web.proxy', 'web_proxy_trusted');
        }
        $ranges = array_merge(...array_map(
            fn (string $entry): array => in_array($entry, ['PRIVATE_SUBNETS', 'private_ranges'], true) ? IpUtils::PRIVATE_RANGES : [$entry],
            array_map('strval', $trusted),
        ));
        if ($peer !== null && IpUtils::checkIp($peer, $ranges)) {
            return Finding::ok('web.proxy', 'web_proxy_trusted');
        }

        return Finding::warn('web.proxy', 'web_proxy_peer_outside');
    }

    private function parent(string $parentUrl, string $name): Finding
    {
        $calibration = $this->write($this->layout->parent(), $name.'.txt');
        $releaseToken = $this->tokenAt($this->layout->base, $name);
        if ($calibration === null || $releaseToken === null) {
            return Finding::unknown('web.parent', 'web_cannot_write', ['path' => $calibration === null ? $this->layout->parent() : $this->layout->base]);
        }
        $page = $this->fetcher->get("{$parentUrl}/{$name}.txt");
        if (! $page->answered($calibration)) {
            return Finding::unknown('web.parent', 'web_parent_not_shown', ['url' => InstalledCheck::shownUrl($parentUrl), 'status' => $page->status ?? $page->reason()]);
        }

        $release = rawurlencode(basename($this->layout->base));
        $probes = [
            $this->layout->base => ["{$parentUrl}/{$release}/{$name}.txt", $releaseToken],
        ];
        if ($this->layout->storageInTree()) {
            $probes[$this->layout->storage] = ["{$parentUrl}/{$release}/storage/{$name}.txt", $this->tokenAt($this->layout->storage, $name)];
        }
        $data = $this->layout->dataDirectory();
        if (is_dir($data)) {
            $probes[$data] = ["{$parentUrl}/".SiteLayout::DATA_DIRECTORY."/{$name}.txt", $this->write($data, $name.'.txt')];
        }

        $served = [];
        foreach ($probes as $directory => [$probeUrl, $token]) {
            if ($token !== null && $this->fetcher->get($probeUrl)->answered($token)) {
                $served[] = $directory;
            }
        }

        return $served === []
            ? Finding::ok('web.parent', 'web_parent', ['url' => InstalledCheck::shownUrl($parentUrl)])
            : Finding::fail('web.parent', 'web_parent_served', ['url' => InstalledCheck::shownUrl($parentUrl), 'list' => implode(', ', $served)]);
    }

    /** A file this run wrote, with a random token unless the contents are given; null when it cannot be written. */
    private function write(string $directory, string $file, ?string $contents = null): ?string
    {
        $path = $directory.'/'.$file;
        $token = $contents === null ? bin2hex(random_bytes(16)) : '';
        // Listed before it exists, so a signal landing just after the write still has it removed.
        $this->written[] = $path;
        if (! is_dir($directory) || @file_put_contents($path, $contents ?? $token, LOCK_EX) === false) {
            return null;
        }
        $this->tokens[$path] = $token;

        return $token;
    }

    private function tokenAt(string $directory, string $name): ?string
    {
        return $this->tokens[$directory.'/'.$name.'.txt'] ?? null;
    }

    /** A killed run's files, old enough that no running check can still own them. */
    private function removeLeftovers(): void
    {
        $directories = [
            $this->layout->public, $this->layout->base, $this->layout->storage.'/framework',
            $this->layout->parent(), $this->layout->dataDirectory(),
        ];
        if ($this->layout->storageInTree()) {
            $directories[] = $this->layout->storage;
        }

        $cutoff = time() - self::LEFTOVER_SECONDS;
        foreach (array_unique($directories) as $directory) {
            foreach (@scandir($directory) ?: [] as $file) {
                $path = $directory.'/'.$file;
                if (preg_match(self::NAME_PATTERN, $file) === 1 && is_file($path) && (int) @filemtime($path) < $cutoff) {
                    @unlink($path);
                }
            }
        }
    }
}
