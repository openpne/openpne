<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use Illuminate\Support\Facades\File;
use Laravel\Passport\Passport;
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

    /** @return array{string, string} */
    private function pair(): array
    {
        return [
            (string) file_get_contents($this->dir.'/oauth-private.key'),
            (string) file_get_contents($this->dir.'/oauth-public.key'),
        ];
    }
}
