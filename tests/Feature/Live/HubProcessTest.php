<?php

declare(strict_types=1);

namespace Tests\Feature\Live;

use App\Live\LiveHub;
use App\Models\Member;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** bin/live-hub.php as a running process, spoken to with the tokens the application makes. */
class HubProcessTest extends TestCase
{
    private const SECRETS = [
        'https://a.example.com' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
        'https://b.example.com' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
    ];

    private string $directory;

    private int $port;

    private ?Process $hub = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/openpne-hub-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        $free = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($free, false), ':'), 1);
        fclose($free);
        config(['openpne.live.url' => "http://127.0.0.1:{$this->port}"]);
        $this->on('https://a.example.com');
    }

    protected function tearDown(): void
    {
        $this->hub?->stop(3);
        array_map(unlink(...), glob($this->directory.'/{,.}[!.]*', GLOB_BRACE) ?: []);
        rmdir($this->directory);

        parent::tearDown();
    }

    /** The application stands for the site from here on. */
    private function on(string $site): void
    {
        config(['app.url' => $site, 'openpne.live.secret' => self::SECRETS[$site]]);
    }

    private function writeSites(string ...$sites): string
    {
        $file = $this->directory.'/sites';
        file_put_contents($file, implode("\n", ['# address secret', ...array_map(static fn (string $site): string => $site.'/ '.self::SECRETS[$site], $sites)])."\n");

        return $file;
    }

    private function start(string ...$options): void
    {
        // Without php.ini, as the guide starts it, so that it cannot come to need an extension unnoticed.
        $this->hub = new Process([PHP_BINARY, '-n', base_path('bin/live-hub.php'), "--listen=127.0.0.1:{$this->port}", ...$options], env: ['OPENPNE_ENV_PATH' => $this->directory, 'APP_URL' => false, 'OPENPNE_LIVE_SECRET' => false]);
        $this->hub->start();
        $this->eventually(fn (): bool => $this->up() !== null, 'the hub did not start: '.$this->hub->getErrorOutput());
    }

    private function eventually(callable $true, string $message): void
    {
        for ($end = microtime(true) + 8; microtime(true) < $end; usleep(20_000)) {
            if ($true()) {
                return;
            }
        }
        $this->fail($message);
    }

    private function up(): ?int
    {
        return rescue(fn (): int => (int) Http::timeout(1)->get("http://127.0.0.1:{$this->port}/up")->throw()->body(), report: false);
    }

    /** @return resource a page that listens, its status line read already */
    private function page(string $topic, ?string $token = null, int $status = 200)
    {
        $member = (new Member)->forceFill(['id' => random_int(1, 1_000_000)]);
        $token ??= LiveHub::ticket($topic, $member)['token'];
        $page = stream_socket_client("tcp://127.0.0.1:{$this->port}", timeout: 2);
        fwrite($page, "GET /.well-known/mercure?match={$topic} HTTP/1.1\r\nHost: x\r\nAuthorization: Bearer {$token}\r\n\r\n");
        stream_set_timeout($page, 2);
        $this->assertStringContainsString(" {$status} ", (string) fgets($page));

        return $page;
    }

    /** @param resource $page */
    private function hears($page, float $seconds = 0.6): int
    {
        stream_set_blocking($page, false);
        $heard = '';
        for ($end = microtime(true) + $seconds; microtime(true) < $end; usleep(10_000)) {
            $heard .= fread($page, 8192);
        }

        return substr_count($heard, 'data:');
    }

    public function test_a_change_reaches_the_pages_of_that_conversation_and_no_other(): void
    {
        file_put_contents($this->directory.'/.env', "APP_URL=http://old.example.com\nAPP_NAME=x\nAPP_URL=\"https://a.example.com\"\nOPENPNE_LIVE_SECRET=".self::SECRETS['https://a.example.com']."\n");
        $this->start();
        [$here, $there] = [$this->page('room/1'), $this->page('room/2')];
        $this->assertSame(2, $this->up());

        $this->assertSame(200, LiveHub::publish('room/1'));

        $this->assertSame(1, $this->hears($here));
        $this->assertSame(0, $this->hears($there));
    }

    public function test_sites_sharing_a_hub_never_hear_one_another(): void
    {
        $this->start('--sites='.$this->writeSites(...array_keys(self::SECRETS)));
        $a = $this->page('room/1');
        $this->on('https://b.example.com');
        $b = $this->page('room/1');

        LiveHub::publish('room/1');

        $this->assertSame(1, $this->hears($b));
        $this->assertSame(0, $this->hears($a));

        // The other site's address, with this site's secret.
        config(['app.url' => 'https://a.example.com']);
        $this->assertSame(401, LiveHub::publish('room/1'));
        $this->page('room/1', status: 401);
    }

    public function test_a_token_does_only_what_it_was_made_for(): void
    {
        $this->start('--sites='.$this->writeSites('https://a.example.com'));
        $ticket = LiveHub::ticket('room/1', (new Member)->forceFill(['id' => 1]))['token'];
        [$header, $claims, $signature] = explode('.', $ticket);

        $this->assertSame(401, Http::withToken($ticket)->asForm()->post("http://127.0.0.1:{$this->port}/.well-known/mercure", ['topic' => 'room/1'])->status());
        $this->page('room/1', 'not-a-token', 401);
        $this->page('room/1', "{$header}.{$claims}.", 401);
        $this->page('room/1', $header.'.'.rtrim(strtr(base64_encode(str_replace('room/1', 'room/2', (string) base64_decode(strtr($claims, '-_', '+/')))), '+/', '-_'), '=').'.'.$signature, 401);
        $none = rtrim(strtr(base64_encode('{"typ":"at+jwt","alg":"none"}'), '+/', '-_'), '=');
        $this->page('room/1', "{$none}.{$claims}.", 401);
        $past = [...json_decode((string) base64_decode(strtr($claims, '-_', '+/')), true), 'exp' => time() - 1];
        $this->page('room/1', JWT::encode($past, self::SECRETS['https://a.example.com'], 'HS256', head: ['typ' => 'at+jwt']), 401);
    }

    public function test_a_signed_token_of_the_wrong_shape_is_refused_and_the_hub_goes_on(): void
    {
        $this->start('--sites='.$this->writeSites(...array_keys(self::SECRETS)));
        $a = $this->page('room/1');
        $site = 'https://b.example.com';
        $detail = ['type' => 'https://mercure.rocks/authorization-detail', 'actions' => ['subscribe'], 'topics' => [['match' => 'room/1']]];
        foreach ([[[...$detail, 'actions' => 'subscribe']], [[...$detail, 'topics' => 'room/1']], [[...$detail, 'topics' => [['match' => ['x']]]]], 'text', null, [7]] as $details) {
            $claims = ['iss' => $site, 'aud' => $site.LiveHub::PATH, 'sub' => '1', 'exp' => time() + 60, 'authorization_details' => $details];
            $this->page('room/1', JWT::encode($claims, self::SECRETS[$site], 'HS256', head: ['typ' => 'at+jwt']), 401);
        }

        LiveHub::publish('room/1');
        $this->assertSame(1, $this->hears($a));
    }

    public function test_sites_are_added_and_removed_while_it_runs_and_an_empty_file_removes_none(): void
    {
        $file = $this->writeSites('https://a.example.com');
        $this->start("--sites={$file}");
        $a = $this->page('room/1');
        $this->on('https://b.example.com');
        $this->assertSame(401, LiveHub::publish('room/1'));

        $this->writeSites(...array_keys(self::SECRETS));
        $this->eventually(fn (): bool => LiveHub::publish('room/1') === 200, 'the new site is not served');
        $this->assertSame(1, $this->up());

        file_put_contents($file, '');
        usleep(1_300_000);
        $this->assertSame(200, LiveHub::publish('room/1'));
        $this->assertSame(1, $this->up());

        $this->writeSites('https://b.example.com');
        $this->eventually(fn (): bool => $this->up() === 0, 'the pages of a removed site stay');
        $this->assertSame(0, $this->hears($a, 0.1));
        $this->assertTrue(feof($a));
    }

    public function test_changes_in_quick_succession_are_told_at_once_and_then_once_more(): void
    {
        $this->start('--sites='.$this->writeSites('https://a.example.com'));
        $page = $this->page('room/1');

        for ($i = 0; $i < 5; $i++) {
            LiveHub::publish('room/1');
        }

        $this->assertSame(1, $this->hears($page, 0.5));
        $this->assertSame(1, $this->hears($page, 1.5));
    }

    public function test_one_member_cannot_take_every_place(): void
    {
        $this->start('--sites='.$this->writeSites('https://a.example.com'));
        $token = LiveHub::ticket('room/1', (new Member)->forceFill(['id' => 1]))['token'];
        $pages = [];
        for ($i = 0; $i < 20; $i++) {
            $pages[] = $this->page('room/1', $token);
        }

        $this->page('room/1', $token, 503);
        $another = $this->page('room/1');
        fclose(array_pop($pages));
        $this->eventually(fn (): bool => $this->up() === 20, 'a closed page keeps its place');
        $this->page('room/1', $token);
        fclose($another);
    }

    public function test_workers_tell_one_another_come_back_and_go_with_the_first_process(): void
    {
        if ((new Process([PHP_BINARY, '-n', '-r', 'exit(function_exists("pcntl_fork") ? 0 : 1);']))->run() !== 0) {
            $this->markTestSkipped('pcntl is not built into this PHP.');
        }
        $this->start('--workers=3', '--sites='.$this->writeSites('https://a.example.com'));
        $pages = array_map(fn () => $this->page('room/1'), range(1, 12));
        LiveHub::publish('room/1');
        $this->assertSame(array_fill(0, 12, 1), array_map(fn ($page): int => $this->hears($page, 0.1), $pages));

        $first = $this->hub->getPid();
        $workers = fn (): array => array_filter(explode(' ', trim((string) @file_get_contents("/proc/{$first}/task/{$first}/children"))));
        if (count($workers()) !== 3) {
            $this->markTestIncomplete('This system does not list the workers.');
        }
        $before = $workers();
        posix_kill((int) $before[0], SIGKILL);
        $this->eventually(fn (): bool => count($workers()) === 3 && $workers() !== $before, 'a worker that ended is not started again');

        $all = $workers();
        posix_kill($first, SIGKILL);
        $this->eventually(fn (): bool => array_filter($all, fn (string $pid): bool => is_dir("/proc/{$pid}") && ! str_contains((string) @file_get_contents("/proc/{$pid}/stat"), ') Z ')) === [], 'the workers outlive the first process');
    }

    public function test_it_says_what_is_missing_instead_of_starting(): void
    {
        $run = function (string ...$options): Process {
            $process = new Process([PHP_BINARY, '-n', base_path('bin/live-hub.php'), ...$options], env: ['OPENPNE_ENV_PATH' => $this->directory, 'APP_URL' => false, 'OPENPNE_LIVE_SECRET' => false]);
            $process->run();

            return $process;
        };

        $this->assertStringContainsString('OPENPNE_LIVE_SECRET of at least 32 characters', $run()->getErrorOutput());
        $this->assertStringContainsString('Usage:', $run('--worker=3')->getErrorOutput());
        $this->assertStringContainsString('Usage:', $run('--workers=17')->getErrorOutput());
        file_put_contents($this->directory.'/sites', "https://a.example.com short\n");
        $process = $run("--sites={$this->directory}/sites");
        $this->assertStringContainsString('Left out, as it needs an address and a secret of at least 32 characters: https://a.example.com', $process->getErrorOutput());
        $this->assertSame(1, $process->getExitCode());
    }
}
