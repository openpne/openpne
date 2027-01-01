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
    #[TestWith(['APP_KEY=%s#keep', '#keep'])]
    #[TestWith(['APP_KEY="%s"#keep', '#keep'])]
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

    /** Outside production too: an older Docker image runs it without --force at each start where the key is quoted. */
    public function test_a_key_in_use_is_kept_unless_the_operator_says_yes(): void
    {
        $line = 'APP_KEY="'.config('app.key')."\"\n";
        file_put_contents($this->env(), $line);

        $this->artisan('key:generate')
            ->expectsConfirmation('Are you sure you want to run this command?', 'no')
            ->expectsOutputToContain('Command cancelled');

        $this->assertStringEqualsFile($this->env(), $line);
    }

    #[TestWith(['APP_KEY=base64:abc=', true])]
    #[TestWith(['APP_KEY="base64:abc="', true])]
    #[TestWith(["APP_KEY='base64:abc='", true])]
    #[TestWith(['APP_KEY=', false])]
    #[TestWith(['APP_KEY=""', false])]
    public function test_the_development_container_makes_a_key_only_where_there_is_none(string $line, bool $kept): void
    {
        file_put_contents($this->env(), $line."\n");
        preg_match('/^if ! (grep .*APP_KEY.*) \.env; then$/m', (string) file_get_contents(base_path('docker/image/develop')), $condition);

        exec($condition[1].' '.escapeshellarg($this->env()), result_code: $status);

        $this->assertSame($kept, $status === 0);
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
