<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Features\AiAccount\Actions\IssueMcpToken;
use App\Features\AiAccount\Calls\DestinationKind;
use App\Models\AdminRoleInvite;
use App\Models\AiCallDestination;
use App\Models\InviteLink;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Notifications\Auth\ResetPasswordNotification;
use App\Setup\EncryptedRows;
use App\Setup\EnvFile;
use App\Setup\SetupLock;
use App\SiteCheck\SiteLayout;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Fortify;
use Laravel\Passport\Passport;
use ReflectionClass;
use Tests\Concerns\CapturesSecurityLog;
use Tests\TestCase;

final class ReplaceKeysCommandTest extends TestCase
{
    use CapturesSecurityLog, RefreshDatabase;

    private string $directory;

    private string $oldKey;

    private string $keysBefore;

    protected function setUp(): void
    {
        // A parallel run hands its processes the key of `.env` in the environment, where the command refuses it. The application reads it from the file again.
        putenv('APP_KEY');
        unset($_ENV['APP_KEY'], $_SERVER['APP_KEY']);
        parent::setUp();
        $this->captureSecurityLog();
        $this->directory = sys_get_temp_dir().'/openpne-replace-keys-'.bin2hex(random_bytes(4));
        mkdir($this->directory.'/framework', 0o700, true);
        $this->oldKey = (string) config('app.key');
        file_put_contents($this->env(), "APP_NAME=Example\nAPP_KEY={$this->oldKey}\nMAIL_PASSWORD=mail-secret\nDB_PASSWORD=\nOPENPNE_SIGN_IN_COMPANY_CLIENT_SECRET=provider-secret\nOPENPNE_SIGN_IN_GOOGLE_CLIENT_SECRET=\nOPENPNE_VAPID_PUBLIC_KEY=old\nOPENPNE_VAPID_PRIVATE_KEY=old\n");
        chmod($this->env(), 0o600);
        config(['webpush.vapid.public_key' => 'old', 'webpush.vapid.private_key' => 'old', 'app.locale' => 'en']);
        $this->app->instance(SiteLayout::class, new SiteLayout(base_path(), public_path(), $this->directory, base_path('bootstrap/cache'), $this->env()));

        // The pair of the test process is another test's as well.
        $this->keysBefore = dirname(Passport::keyPath('oauth-private.key'));
        foreach (['oauth-private.key', 'oauth-public.key'] as $name) {
            copy($this->keysBefore.'/'.$name, $this->directory.'/'.$name);
        }
        Passport::loadKeysFrom($this->directory);
    }

    protected function tearDown(): void
    {
        $this->artisan('up');
        Passport::loadKeysFrom($this->keysBefore);
        (new Filesystem)->deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_second_factors_and_destinations_read_the_same_under_the_new_key_alone(): void
    {
        [$member, $destination] = $this->filled();
        $private = file_get_contents($this->directory.'/oauth-private.key');
        chmod($this->directory.'/oauth-private.key', 0o640);

        $this->artisan('openpne:replace-keys', ['--force' => true])->assertSuccessful();

        $env = EnvFile::read((string) file_get_contents($this->env()));
        $this->assertNotSame($this->oldKey, $env['APP_KEY']);
        $this->assertSame('', $env['APP_PREVIOUS_KEYS']);
        $this->assertSame(['Example', 'mail-secret'], [$env['APP_NAME'], $env['MAIL_PASSWORD']]);
        $this->assertNotContains('old', [$env['OPENPNE_VAPID_PUBLIC_KEY'], $env['OPENPNE_VAPID_PRIVATE_KEY']]);
        $this->assertSame(0o600, fileperms($this->env()) & 0o777);
        $this->assertNotSame($private, file_get_contents($this->directory.'/oauth-private.key'));
        clearstatcache();
        $this->assertSame(0o640, fileperms($this->directory.'/oauth-private.key') & 0o777);

        $alone = new Encrypter((string) base64_decode(substr((string) $env['APP_KEY'], 7)), 'AES-256-CBC');
        $row = DB::table('members')->find($member->id);
        $this->assertSame('JBSWY3DPEHPK3PXP', $alone->decrypt($row->two_factor_secret));
        $this->assertSame(['one-two'], json_decode($alone->decrypt($row->two_factor_recovery_codes), true));
        $stored = DB::table('ai_call_destinations')->find($destination->id);
        $this->assertSame(['https://ai.example/hook', 'whsec_x'], [$alone->decryptString($stored->url), $alone->decryptString($stored->secret)]);
        $this->assertFalse($this->app->isDownForMaintenance());
        $this->assertOneSecurityEvent('site.keys_replaced');
    }

    public function test_everyone_is_signed_out_and_what_opens_the_site_by_itself_is_gone_while_passwords_stay(): void
    {
        [$member] = $this->filled();
        $password = $member->fresh()->password;

        $this->artisan('openpne:replace-keys', ['--force' => true])->assertSuccessful();

        foreach (['sessions', 'personal_access_tokens', 'invite_links', 'registration_tokens', 'admin_role_invites', 'password_reset_tokens'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertSame((int) $member->session_generation + 1, (int) $member->fresh()->session_generation);
        $this->assertSame($password, $member->fresh()->password);
    }

    public function test_a_run_that_broke_off_after_the_new_key_was_written_is_finished_by_the_next(): void
    {
        [$member] = $this->filled();
        $half = 'base64:'.base64_encode(random_bytes(32));
        EnvFile::set($this->env(), 'APP_PREVIOUS_KEYS', $this->oldKey);
        EnvFile::set($this->env(), 'APP_KEY', $half);
        config(['app.key' => $half, 'app.previous_keys' => [$this->oldKey]]);

        $this->artisan('openpne:replace-keys', ['--force' => true])->assertSuccessful();

        $key = (string) EnvFile::read((string) file_get_contents($this->env()))['APP_KEY'];
        $this->assertSame('JBSWY3DPEHPK3PXP', (new Encrypter((string) base64_decode(substr($key, 7)), 'AES-256-CBC'))->decrypt(DB::table('members')->find($member->id)->two_factor_secret));
    }

    public function test_work_waiting_in_the_queue_is_readable_under_the_new_key(): void
    {
        config(['queue.default' => 'database']);
        $member = Member::factory()->create();
        $member->notify(new ResetPasswordNotification('raw-token', 'en'));
        $command = fn (): string => json_decode((string) DB::table('jobs')->value('payload'), true)['data']['command'];
        $plain = Crypt::decryptString($command());

        $this->artisan('openpne:replace-keys', ['--force' => true])->assertSuccessful();

        $this->assertSame($plain, Crypt::decryptString($command()));
    }

    public function test_a_queue_that_falls_back_on_the_database_is_no_queue_out_of_reach(): void
    {
        config(['queue.default' => 'failover', 'queue.connections.failover' => ['driver' => 'failover', 'connections' => ['database', 'deferred']]]);
        Member::factory()->create()->notify(new ResetPasswordNotification('raw-token', 'en'));

        $this->artisan('openpne:replace-keys', ['--force' => true])->doesntExpectOutputToContain('failover')->assertSuccessful();
    }

    public function test_a_value_no_key_reads_is_counted_and_left(): void
    {
        $member = Member::factory()->create();
        DB::table('members')->where('id', $member->id)->update(['two_factor_secret' => 'unreadable']);

        $this->artisan('openpne:replace-keys', ['--force' => true])->expectsOutputToContain('1 could not be read')->assertSuccessful();

        $this->assertSame('unreadable', DB::table('members')->where('id', $member->id)->value('two_factor_secret'));
    }

    public function test_it_names_the_passwords_of_other_services_and_shows_none(): void
    {
        $this->artisan('openpne:replace-keys', ['--force' => true])
            ->expectsOutputToContain('MAIL_PASSWORD')
            ->expectsOutputToContain('OPENPNE_SIGN_IN_COMPANY_CLIENT_SECRET')
            ->doesntExpectOutputToContain('OPENPNE_SIGN_IN_GOOGLE_CLIENT_SECRET')
            ->doesntExpectOutputToContain('provider-secret')
            ->doesntExpectOutputToContain('DB_PASSWORD')
            ->doesntExpectOutputToContain('mail-secret')
            ->assertSuccessful();
    }

    public function test_nothing_changes_when_the_key_is_not_the_files_or_nobody_can_answer(): void
    {
        $before = file_get_contents($this->env());
        $this->artisan('openpne:replace-keys', ['--no-interaction' => true])->assertFailed();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->artisan('openpne:replace-keys', ['--force' => true])->assertFailed();

        $this->assertSame($before, file_get_contents($this->env()));
        config(['app.key' => $this->oldKey]);
    }

    public function test_it_waits_for_no_other_run_and_changes_nothing_beside_one(): void
    {
        $before = file_get_contents($this->env());
        $held = SetupLock::take($this->directory.'/framework/'.SetupLock::FILE);
        $this->assertNotNull($held);

        $this->artisan('openpne:replace-keys', ['--force' => true])->assertFailed();

        $this->assertSame($before, file_get_contents($this->env()));
        $this->assertFalse($this->app->isDownForMaintenance());
    }

    public function test_a_name_the_environment_gives_is_refused_since_it_would_win_over_the_file(): void
    {
        [$member] = $this->filled();
        $before = [file_get_contents($this->env()), DB::table('members')->find($member->id)->two_factor_secret];
        putenv('OPENPNE_CAPTCHA_HMAC_KEY=from-the-environment');
        $_SERVER['OPENPNE_CAPTCHA_HMAC_KEY'] = 'from-the-environment';

        try {
            $this->artisan('openpne:replace-keys', ['--force' => true])->assertFailed();
        } finally {
            putenv('OPENPNE_CAPTCHA_HMAC_KEY');
            unset($_SERVER['OPENPNE_CAPTCHA_HMAC_KEY']);
        }

        $this->assertSame($before, [file_get_contents($this->env()), DB::table('members')->find($member->id)->two_factor_secret]);
    }

    public function test_a_name_that_is_there_twice_is_refused_with_the_site_open_and_unchanged(): void
    {
        file_put_contents($this->env(), "APP_KEY={$this->oldKey}\n", FILE_APPEND);
        $before = file_get_contents($this->env());

        $this->artisan('openpne:replace-keys', ['--force' => true])->assertFailed();

        $this->assertSame($before, file_get_contents($this->env()));
        $this->assertFalse($this->app->isDownForMaintenance());
    }

    public function test_every_column_a_model_encrypts_is_written_again(): void
    {
        foreach (glob(app_path('Models/*.php')) ?: [] as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');
            if (! is_subclass_of($class, Model::class) || (new ReflectionClass($class))->isAbstract()) {
                continue;
            }
            $model = new $class;
            foreach ($model->getCasts() as $column => $cast) {
                if (is_string($cast) && str_contains(strtolower($cast), 'encrypt')) {
                    $this->assertContains($column, EncryptedRows::COLUMNS[$model->getTable()] ?? [], "{$class}::{$column} is encrypted under APP_KEY: add it to EncryptedRows::COLUMNS.");
                }
            }
        }
    }

    /** @return array{Member, AiCallDestination} */
    private function filled(): array
    {
        $member = Member::factory()->create();
        $member->forceFill([
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(['one-two'])),
            'two_factor_confirmed_at' => now(),
        ])->save();
        $ai = Member::factory()->aiAccount($member)->create();
        $destination = AiCallDestination::create(['member_id' => $ai->id, 'kind' => DestinationKind::Webhook, 'url' => 'https://ai.example/hook', 'secret' => 'whsec_x']);
        app(IssueMcpToken::class)($member);
        InviteLink::create(['member_id' => $member->id, 'token' => 'invite-token', 'max_uses' => null, 'without_email' => false, 'expires_at' => now()->addDay(), 'created_at' => now()]);
        RegistrationToken::create(['email' => 'new@example.com', 'token' => 'x', 'source' => 'self', 'created_at' => now()]);
        AdminRoleInvite::create(['email' => 'new@example.com', 'expires_at' => now()->addDay()->getTimestamp(), 'created_at' => now()]);
        DB::table('password_reset_tokens')->insert(['email' => $member->email, 'token' => 'x', 'created_at' => now()]);
        DB::table('sessions')->insert(['id' => 'device', 'user_id' => $member->id, 'payload' => '', 'last_activity' => now()->getTimestamp()]);
        config(['session.driver' => 'database']);

        return [$member->fresh(), $destination];
    }

    private function env(): string
    {
        return $this->directory.'/.env';
    }
}
