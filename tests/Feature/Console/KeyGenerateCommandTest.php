<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Setup\EnvFile;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class KeyGenerateCommandTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/openpne-key-generate-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
        $this->app->useEnvironmentPath($this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_the_key_that_setup_wrote_is_replaced(): void
    {
        $old = (string) config('app.key');
        file_put_contents($this->env(), "APP_KEY=\nAPP_NAME=\"Example SNS\"\n");
        EnvFile::set($this->env(), 'APP_KEY', $old);

        $this->assertReplaced($old, "\nAPP_NAME=\"Example SNS\"\n");
    }

    #[TestWith(['APP_KEY=%s', ''])]
    #[TestWith(["APP_KEY='%s'", ''])]
    #[TestWith(['APP_KEY="%s" # keep', ' # keep'])]
    public function test_the_key_is_replaced_however_it_is_quoted(string $line, string $rest): void
    {
        $old = (string) config('app.key');
        file_put_contents($this->env(), sprintf($line, $old)."\r\nAPP_DEBUG=false\n");

        $this->assertReplaced($old, $rest."\r\nAPP_DEBUG=false\n");
    }

    #[TestWith(['APP_KEY='])]
    #[TestWith(['APP_KEY=""'])]
    public function test_an_empty_key_is_filled_in(string $line): void
    {
        config(['app.key' => '']);
        file_put_contents($this->env(), $line."\n");

        $this->assertReplaced('', "\n");
    }

    /** `.env` changed after the settings were cached: what stands there is not the key in use. */
    public function test_another_key_is_left_as_it_is(): void
    {
        config(['app.key' => '']);
        file_put_contents($this->env(), "APP_KEY=\"base64:other\"\n");

        $this->artisan('key:generate', ['--force' => true])->expectsOutputToContain('Unable to set application key');

        $this->assertStringEqualsFile($this->env(), "APP_KEY=\"base64:other\"\n");
    }

    private function assertReplaced(string $old, string $rest): void
    {
        $this->artisan('key:generate', ['--force' => true])->expectsOutputToContain('Application key set successfully')->assertSuccessful();

        $new = (string) config('app.key');
        $this->assertNotSame($old, $new);
        $this->assertStringEqualsFile($this->env(), "APP_KEY={$new}{$rest}");
    }

    private function env(): string
    {
        return $this->directory.'/.env';
    }
}
