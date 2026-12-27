#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Holds a connection for every open conversation and tells it at once that there is something new, never what
 * (docs/internals/live-updates.md). It needs neither the framework nor a package, so that it stays small, and this
 * one file can be copied elsewhere:
 *
 *     php bin/live-hub.php [--listen=127.0.0.1:7070] [--workers=1] [--sites=/path/to/file]
 *
 * It serves the site it lies in, from APP_URL and OPENPNE_LIVE_SECRET. With --sites it serves many: a line
 * "address secret" for each, read again whenever the file changes.
 */
final class LiveHub
{
    private const PATH = '/.well-known/mercure';

    private const DETAIL = 'https://mercure.rocks/authorization-detail';

    /** stream_select() takes file descriptors up to 1024, the way to each other worker and a few more among them. */
    private const MOST_SOCKETS = 980;

    private const MOST_PAGES = 950;

    /** Windows of one member, so that nobody takes every place. */
    private const MOST_OF_A_MEMBER = 20;

    private const MOST_BYTES = 20_000;

    private const REQUEST_SECONDS = 10;

    /** Below the minute after which a page takes a silent hub for a hung one, and a proxy closes a silent connection. */
    private const HEARTBEAT_SECONDS = 25;

    /**
     * Every page that is told asks the site, so a conversation is told no sooner than this long after the last time,
     * for each page that has it open: at 0.08 s a room where people never stop talking costs the site what the
     * interval would. The most is that interval, and has to stay under the grace a reader has before a notice is
     * sent (App\Jobs\BroadcastGroupMessagePosted).
     */
    private const PAUSE_PER_PAGE = 0.08;

    private const LEAST_PAUSE = 1.0;

    private const MOST_PAUSE = 8.0;

    /** @var array<string, string> address => secret */
    private array $sites = [];

    private string $stamp = '';

    /** @var array<int, resource> */
    private array $sockets = [];

    /** @var array<int, array{string, int}> what a connection has sent of its request, and since when */
    private array $requests = [];

    /** @var array<int, array{topics: list<string>, until: int, site: string, member: string}> */
    private array $pages = [];

    /** @var array<string, array<int, true>> site and topic => the pages that hear of it */
    private array $rooms = [];

    /** @var array<string, int> */
    private array $windows = [];

    /** @var array<string, array{float, bool}> site and topic => when it may be told again, and whether it has to be */
    private array $pauses = [];

    /** @var list<array{resource, resource}> how the workers tell one another: each reads its own [0] */
    private array $boxes = [];

    private int $me = 0;

    /** @var resource|null ends when the first process does */
    private $parent = null;

    public function __construct(private readonly string $listen, private readonly int $workers, private readonly ?string $sitesFile, private readonly string $envFile)
    {
        $this->sites = $this->readSites();
        $this->stamp = $this->stamp();
    }

    public function run(): int
    {
        if ($this->sites === []) {
            fwrite(STDERR, $this->sitesFile === null
                ? "Set APP_URL and an OPENPNE_LIVE_SECRET of at least 32 characters in {$this->envFile}.\n"
                : "No site to serve in {$this->sitesFile}.\n");

            return 1;
        }
        $server = @stream_socket_server("tcp://{$this->listen}", $code, $why, context: stream_context_create(['socket' => ['backlog' => 1024]]));
        if ($server === false) {
            fwrite(STDERR, "Cannot listen on {$this->listen}: {$why}\n");

            return 1;
        }
        stream_set_blocking($server, false);
        fwrite(STDERR, 'Serving '.count($this->sites)." site(s) on {$this->listen} with {$this->workers} process(es).\n");

        if ($this->workers > 1) {
            $this->fork();
        }
        $this->serve($server);
    }

    /** Returns in each worker. The first process stays here, and starts again one that ended. */
    private function fork(): void
    {
        for ($i = 0; $i < $this->workers; $i++) {
            $box = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_DGRAM, 0);
            array_map(static fn ($end): bool => stream_set_blocking($end, false), $box);
            $this->boxes[] = $box;
        }
        // The other end is the first process's alone, so that the workers see it go however it went.
        [$this->parent, $held] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);

        $children = [];
        $waiting = range(0, $this->workers - 1);
        while (true) {
            foreach ($waiting as $i) {
                $pid = pcntl_fork();
                if ($pid === 0) {
                    fclose($held);
                    $this->me = $i;
                    foreach ($this->boxes as $n => $box) {
                        fclose($box[$n === $i ? 1 : 0]);
                    }

                    return;
                }
                $children[$pid] = $i;
            }
            $pid = pcntl_wait($status);
            $waiting = [];
            if (isset($children[$pid])) {
                $waiting = [$children[$pid]];
                unset($children[$pid]);
            }
            sleep(1);
        }
    }

    /** @param resource $server */
    private function serve($server): never
    {
        $swept = $looked = time();
        while (true) {
            // A full worker leaves the newcomers to the others for a moment before it turns them away.
            $full = $this->workers > 1 && count($this->pages) >= self::MOST_PAGES;
            $wait = $full ? 0.1 : $this->untilNextPause();
            $read = $this->sockets + ($full ? [] : [-1 => $server])
                + ($this->boxes === [] ? [] : [-2 => $this->boxes[$this->me][0], -3 => $this->parent]);
            $write = $except = null;
            $some = @stream_select($read, $write, $except, (int) $wait, (int) (fmod($wait, 1) * 1_000_000));
            if ($some === false) {
                // Not to run hot, whatever the reason.
                usleep(100_000);
            }
            $read = $some > 0 ? $read : [];
            if ($full) {
                $read[-1] = $server;
            }

            foreach ($read as $id => $socket) {
                match (true) {
                    $id === -1 => $this->accept($socket),
                    $id === -2 => $this->hearSiblings($socket),
                    $id === -3 => exit(0),
                    // Otherwise closed by a page written to a moment ago.
                    isset($this->sockets[$id]) => $this->receive($id),
                    default => null,
                };
            }

            $this->endPauses();
            if (time() !== $looked) {
                $looked = time();
                $this->followSites();
            }
            if ($looked - $swept >= self::HEARTBEAT_SECONDS) {
                $swept = $looked;
                $this->sweep($swept);
            }
        }
    }

    /** @param resource $server */
    private function accept($server): void
    {
        // One at a time where there are other workers, so that the pages spread.
        for ($left = $this->workers > 1 ? 1 : 100; $left > 0 && $new = @stream_socket_accept($server, 0); $left--) {
            if (count($this->sockets) >= self::MOST_SOCKETS) {
                fclose($new);

                continue;
            }
            stream_set_blocking($new, false);
            $this->sockets[(int) $new] = $new;
            $this->requests[(int) $new] = ['', time()];
        }
    }

    private function receive(int $id): void
    {
        $bytes = @fread($this->sockets[$id], 16_384);
        if ($bytes === '' || $bytes === false) {
            $this->close($id);

            return;
        }
        // A page has nothing more to say.
        if (isset($this->pages[$id])) {
            return;
        }

        $request = $this->requests[$id][0] .= $bytes;
        if (strlen($request) > self::MOST_BYTES) {
            $this->close($id);

            return;
        }
        $end = strpos($request, "\r\n\r\n");
        if ($end === false) {
            return;
        }
        $head = substr($request, 0, $end);
        $body = substr($request, $end + 4);
        if (strlen($body) < (int) self::field($head, 'Content-Length')) {
            return;
        }

        [$method, $target] = explode(' ', $head) + ['', ''];
        $path = explode('?', $target)[0];
        match (true) {
            $path === '/up' => $this->answer($id, '200 OK', count($this->pages)."\n"),
            $path !== self::PATH => $this->answer($id, '404 Not Found'),
            $method === 'POST' => $this->publish($id, $head, $body),
            $method === 'GET' => $this->subscribe($id, $head),
            default => $this->answer($id, '405 Method Not Allowed'),
        };
    }

    private function publish(int $id, string $head, string $body): void
    {
        $grant = $this->grant($head, 'publish');
        if ($grant === null) {
            $this->answer($id, '401 Unauthorized');

            return;
        }
        parse_str($body, $form);
        $topic = is_string($form['topic'] ?? null) ? $form['topic'] : '';
        if (preg_match('/^[\x21-\x7e]{1,200}$/', $topic) !== 1) {
            $this->answer($id, '400 Bad Request');

            return;
        }
        $this->answer($id, '200 OK');

        $room = "{$grant['site']} {$topic}";
        $this->changed($room);
        foreach ($this->boxes as $i => $box) {
            if ($i !== $this->me) {
                @stream_socket_sendto($box[1], $room);
            }
        }
    }

    private function subscribe(int $id, string $head): void
    {
        $page = $this->grant($head, 'subscribe');
        if ($page === null) {
            $this->answer($id, '401 Unauthorized');

            return;
        }
        if (count($this->pages) >= self::MOST_PAGES || ($this->windows[$page['member']] ?? 0) >= self::MOST_OF_A_MEMBER) {
            $this->answer($id, '503 Service Unavailable');

            return;
        }

        unset($this->requests[$id]);
        $this->pages[$id] = $page;
        $this->windows[$page['member']] = ($this->windows[$page['member']] ?? 0) + 1;
        foreach ($page['topics'] as $room) {
            $this->rooms[$room][$id] = true;
        }
        $this->write($id, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nCache-Control: no-store\r\nX-Accel-Buffering: no\r\nConnection: close\r\n\r\n:\n\n");
    }

    /** @return array{topics: list<string>, until: int, site: string, member: string}|null what the request's token allows, null when it does not */
    private function grant(string $head, string $action): ?array
    {
        $token = preg_match('/^Bearer +(\S+)$/i', self::field($head, 'Authorization'), $m) === 1 ? explode('.', $m[1]) : [];
        if (count($token) !== 3) {
            return null;
        }
        [$header, $claims, $signature] = array_map(static fn (string $part): string => (string) base64_decode(strtr($part, '-_', '+/'), true), $token);
        $header = json_decode($header, true);
        $claims = json_decode($claims, true);
        // The site is only a claim until its own secret proves it.
        $site = is_array($claims) && is_string($claims['iss'] ?? null) ? $claims['iss'] : '';
        if (! isset($this->sites[$site]) || ! hash_equals(hash_hmac('sha256', "{$token[0]}.{$token[1]}", $this->sites[$site], true), $signature)) {
            return null;
        }
        if (($header['alg'] ?? '') !== 'HS256' || ($header['typ'] ?? '') !== 'at+jwt' || ($claims['aud'] ?? '') !== $site.self::PATH || ($claims['exp'] ?? 0) <= time()) {
            return null;
        }

        try {
            $topics = [];
            foreach ($claims['authorization_details'] as $detail) {
                if ($detail['type'] === self::DETAIL && in_array($action, $detail['actions'], true)) {
                    array_push($topics, ...array_column($detail['topics'], 'match'));
                }
            }

            return $topics === [] ? null : [
                'topics' => array_map(static fn (string $topic): string => "{$site} {$topic}", $topics),
                'until' => (int) $claims['exp'],
                'site' => $site,
                'member' => "{$site} {$claims['sub']}",
            ];
        } catch (Throwable) {
            // Signed by its site, but not of the shape: a site that shares the hub must not stop it for the others.
            return null;
        }
    }

    /** @param resource $box */
    private function hearSiblings($box): void
    {
        while (($room = @stream_socket_recvfrom($box, 2048)) !== false && $room !== '') {
            $this->changed($room);
        }
    }

    private function changed(string $room): void
    {
        if (! isset($this->rooms[$room])) {
            return;
        }
        if (isset($this->pauses[$room])) {
            $this->pauses[$room][1] = true;

            return;
        }

        // Counted before the telling, which lets go the pages that are gone. The workers hold about as many each.
        $pause = count($this->rooms[$room]) * $this->workers * self::PAUSE_PER_PAGE;
        $this->pauses[$room] = [microtime(true) + min(self::MOST_PAUSE, max(self::LEAST_PAUSE, $pause)), false];
        $topic = substr($room, strpos($room, ' ') + 1);
        foreach ($this->rooms[$room] as $id => $true) {
            $this->write($id, "data: {$topic}\n\n");
        }
    }

    private function untilNextPause(): float
    {
        return $this->pauses === [] ? 1.0 : max(0.0, min(1.0, min(array_column($this->pauses, 0)) - microtime(true)));
    }

    private function endPauses(): void
    {
        $now = microtime(true);
        foreach ($this->pauses as $room => [$until, $again]) {
            if ($until <= $now) {
                unset($this->pauses[$room]);
                if ($again) {
                    $this->changed($room);
                }
            }
        }
    }

    private function sweep(int $now): void
    {
        foreach ($this->requests as $id => [, $since]) {
            if ($since < $now - self::REQUEST_SECONDS) {
                $this->close($id);
            }
        }
        foreach ($this->pages as $id => $page) {
            $page['until'] <= $now ? $this->close($id) : $this->write($id, ":\n\n");
        }
    }

    private function answer(int $id, string $status, string $body = ''): void
    {
        $this->write($id, "HTTP/1.1 {$status}\r\nContent-Type: text/plain\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n{$body}");
        $this->close($id);
    }

    /** A page that does not take a few bytes at once is gone or stuck, and asks at its interval from then on. */
    private function write(int $id, string $text): void
    {
        if (@fwrite($this->sockets[$id], $text) !== strlen($text)) {
            $this->close($id);
        }
    }

    private function close(int $id): void
    {
        if (! isset($this->sockets[$id])) {
            return;
        }
        if (isset($this->pages[$id])) {
            foreach ($this->pages[$id]['topics'] as $room) {
                unset($this->rooms[$room][$id]);
                if (($this->rooms[$room] ?? []) === []) {
                    unset($this->rooms[$room]);
                }
            }
            $member = $this->pages[$id]['member'];
            if (--$this->windows[$member] === 0) {
                unset($this->windows[$member]);
            }
        }
        @fclose($this->sockets[$id]);
        unset($this->sockets[$id], $this->requests[$id], $this->pages[$id]);
    }

    private function followSites(): void
    {
        $stamp = $this->stamp();
        if ($stamp === $this->stamp) {
            return;
        }
        $this->stamp = $stamp;
        $sites = $this->readSites();
        // A file that names none is one being written, or gone: the sites stay until it changes again.
        if ($sites === []) {
            return;
        }
        $before = $this->sites;
        $this->sites = $sites;
        foreach ($this->pages as $id => $page) {
            if (($sites[$page['site']] ?? null) !== $before[$page['site']]) {
                $this->close($id);
            }
        }
    }

    private function stamp(): string
    {
        $file = $this->sitesFile ?? $this->envFile;
        clearstatcache(true, $file);

        return @filemtime($file).'-'.@filesize($file).'-'.@fileinode($file);
    }

    /** @return array<string, string> */
    private function readSites(): array
    {
        $lines = $this->sitesFile === null
            ? [$this->setting('APP_URL').' '.$this->setting('OPENPNE_LIVE_SECRET')]
            : (@file($this->sitesFile, FILE_IGNORE_NEW_LINES) ?: []);
        $sites = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if (preg_match('~^(https?://\S+?)/*\s+(\S{32,})$~', $line, $m) === 1) {
                $sites[$m[1]] = $m[2];
            } elseif ($line !== '' && $line[0] !== '#' && $this->sitesFile !== null) {
                fwrite(STDERR, 'Left out, as it needs an address and a secret of at least 32 characters: '.strtok($line, " \t")."\n");
            }
        }

        return $sites;
    }

    /** As the framework reads it: the environment before the file. */
    private function setting(string $name): string
    {
        $set = getenv($name);
        if (is_string($set) && $set !== '') {
            return $set;
        }
        // Of a name written twice the last counts.
        $value = preg_match_all("/^[ \\t]*(?:export[ \\t]+)?{$name}[ \\t]*=[ \\t]*(\"[^\"\\n]*\"|'[^'\\n]*'|[^\\s#]*)/m", (string) @file_get_contents($this->envFile), $m) > 0 ? end($m[1]) : '';

        return trim($value, "\"'");
    }

    private static function field(string $head, string $name): string
    {
        return preg_match("/^{$name}:[ \\t]*(.*?)[ \\t]*\\r?$/mi", $head, $m) === 1 ? $m[1] : '';
    }
}

$options = ['listen' => '127.0.0.1:7070', 'workers' => '1', 'sites' => null];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--(?:(listen|sites)=(.+)|(workers)=([1-9]|1[0-6]))$/', $argument, $m) !== 1) {
        fwrite(STDERR, "Usage: php live-hub.php [--listen=127.0.0.1:7070] [--workers=1 to 16] [--sites=/path/to/file]\n");
        exit(1);
    }
    $options[$m[3] ?? $m[1]] = $m[4] ?? $m[2];
}
if ((int) $options['workers'] > 1 && ! function_exists('pcntl_fork')) {
    fwrite(STDERR, "--workers needs PHP's pcntl extension.\n");
    exit(1);
}

exit((new LiveHub(
    $options['listen'],
    (int) $options['workers'],
    $options['sites'],
    (getenv('OPENPNE_ENV_PATH') ?: dirname(__DIR__)).'/.env',
))->run());
