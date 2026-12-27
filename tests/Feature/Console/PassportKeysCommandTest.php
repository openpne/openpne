<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use Illuminate\Support\Facades\File;
use Laravel\Passport\Passport;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class PassportKeysCommandTest extends TestCase
{
    private string $dir;

    private ?string $keyPathBefore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keyPathBefore = Passport::$keyPath;
        $this->dir = sys_get_temp_dir().'/openpne-keys-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        Passport::loadKeysFrom($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        Passport::$keyPath = $this->keyPathBefore;
        parent::tearDown();
    }

    public function test_it_makes_a_pair_that_only_the_owner_reads_the_private_half_of(): void
    {
        $this->artisan('passport:keys')->assertSuccessful();

        [$private, $public] = $this->pair();
        $key = openssl_pkey_get_private($private);
        $this->assertNotFalse($key);
        $details = openssl_pkey_get_details($key);
        $this->assertSame([OPENSSL_KEYTYPE_RSA, 4096, $public], [$details['type'], $details['bits'], $details['key']]);
        $this->assertSame(0600, fileperms($this->dir.'/oauth-private.key') & 0777);
        $this->assertSame(0660, fileperms($this->dir.'/oauth-public.key') & 0777);
    }

    public function test_a_pair_is_replaced_only_when_forced(): void
    {
        $this->artisan('passport:keys', ['--length' => 2048])->assertSuccessful();
        $before = $this->pair();

        $this->artisan('passport:keys', ['--length' => 2048])->assertFailed();
        $this->assertSame($before, $this->pair());

        $this->artisan('passport:keys', ['--length' => 2048, '--force' => true])->assertSuccessful();
        $this->assertNotSame($before[0], $this->pair()[0]);
        $this->assertNotSame($before[1], $this->pair()[1]);
    }

    public function test_a_length_the_jwt_library_refuses_leaves_the_pair_alone(): void
    {
        $this->artisan('passport:keys', ['--length' => 2048])->assertSuccessful();
        $before = $this->pair();

        $this->artisan('passport:keys', ['--length' => 1024, '--force' => true])
            ->expectsOutputToContain('2048 bits or more')
            ->assertFailed();
        $this->assertSame($before, $this->pair());
    }

    public function test_a_folder_that_is_not_there_is_reported(): void
    {
        Passport::loadKeysFrom($this->dir.'/none');

        $this->artisan('passport:keys', ['--length' => 2048])
            ->expectsOutputToContain('could not be written')
            ->assertFailed();
    }

    public function test_a_public_key_that_cannot_be_written_leaves_the_private_one_as_it_was(): void
    {
        $private = $this->dir.'/oauth-private.key';
        // A folder of that name is refused to root too.
        mkdir($this->dir.'/oauth-public.key');

        $this->artisan('passport:keys', ['--length' => 2048, '--force' => true])->assertFailed();
        $this->assertFileDoesNotExist($private);

        file_put_contents($private, 'the old key');
        $this->artisan('passport:keys', ['--length' => 2048, '--force' => true])
            ->expectsOutputToContain('oauth-public.key could not be written')
            ->assertFailed();
        $this->assertStringEqualsFile($private, 'the old key');
    }

    public function test_a_full_disk_leaves_no_empty_keys(): void
    {
        if (! is_writable('/dev/full')) {
            $this->markTestSkipped('This system has no /dev/full.');
        }
        symlink('/dev/full', $this->dir.'/oauth-public.key');

        $this->artisan('passport:keys', ['--length' => 2048, '--force' => true])
            ->expectsOutputToContain('oauth-public.key could not be written')
            ->assertFailed();
        $this->assertFileDoesNotExist($this->dir.'/oauth-private.key');
    }

    /** PHP reads OPENSSL_CONF as it starts, so this takes a process of its own. */
    public function test_a_host_without_a_config_of_openssl_can_make_keys(): void
    {
        mkdir($this->dir.'/framework/views', recursive: true);
        $process = new Process([PHP_BINARY, 'artisan', 'passport:keys', '--length=2048'], base_path(), [
            'OPENSSL_CONF' => $this->dir.'/none.cnf',
            'LARAVEL_STORAGE_PATH' => $this->dir,
        ]);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        $this->assertNotFalse(openssl_pkey_get_private($this->pair()[0]));
    }

    /** @return array{string, string} */
    private function pair(): array
    {
        return [
            (string) file_get_contents($this->dir.'/oauth-private.key'),
            (string) file_get_contents($this->dir.'/oauth-public.key'),
        ];
    }
}
