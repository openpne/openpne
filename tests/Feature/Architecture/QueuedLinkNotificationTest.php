<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use App\Models\Member;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as Notifications;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionParameter;
use SplFileInfo;
use Tests\TestCase;

/** Pins docs/internals/security.md, "Mailed links in the queue". */
class QueuedLinkNotificationTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'a-token-only-the-mail-may-show';

    /** @return array<string, array{class-string<Notification>}> */
    public static function tokenNotifications(): array
    {
        $root = dirname(__DIR__, 3).'/app/Notifications';
        $found = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $class = 'App\\Notifications\\'.str_replace('/', '\\', substr($file->getPathname(), strlen($root) + 1, -4));
            if (is_subclass_of($class, Notification::class) && is_subclass_of($class, ShouldQueue::class) && self::tokenParameters($class) !== []) {
                $found[class_basename($class)] = [$class];
            }
        }
        ksort($found);

        return $found;
    }

    /** @return list<string> */
    private static function tokenParameters(string $class): array
    {
        $names = array_map(fn (ReflectionParameter $p): string => $p->getName(), (new ReflectionClass($class))->getConstructor()?->getParameters() ?? []);

        return array_values(preg_grep('/token|secret|code|url/i', $names));
    }

    public function test_the_walk_finds_every_mailed_link(): void
    {
        $this->assertSame([
            'EmailChangeConfirmationNotification', 'EmailChangeNoticeNotification', 'MfaEnabledNotification', 'PasskeyRegisteredNotification', 'RegistrationLinkNotification', 'ResetPasswordNotification',
        ], array_keys(self::tokenNotifications()));
    }

    /** @param  class-string<Notification>  $class */
    #[DataProvider('tokenNotifications')]
    public function test_a_token_is_queued_encrypted_and_still_mailed(string $class): void
    {
        $this->assertTrue(is_subclass_of($class, ShouldBeEncrypted::class));

        config(['queue.default' => 'database']);
        $arguments = ['locale' => 'en', ...array_fill_keys(self::tokenParameters($class), self::TOKEN)];
        foreach ((new ReflectionClass($class))->getConstructor()->getParameters() as $parameter) {
            if (! $parameter->isOptional() && ! isset($arguments[$parameter->getName()])) {
                $arguments[$parameter->getName()] = (string) $parameter->getType() === 'int' ? 1 : 'new@example.com';
            }
        }

        Notifications::send(Member::factory()->create(), new $class(...$arguments));

        $this->assertStringNotContainsString(self::TOKEN, (string) DB::table('jobs')->sole()->payload);

        Artisan::call('queue:work', ['--once' => true]);

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $sent = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertStringContainsString(self::TOKEN, $sent->getTextBody().$sent->getHtmlBody());
    }
}
