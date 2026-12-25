<?php

declare(strict_types=1);

namespace App\Database;

use App\Support\SiteTimezone;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * The one move of a site's times from its own clock to UTC, as the migration {@see self::MIGRATION} makes it:
 * which zone they are read in, whether that can be right, and the site kept down meanwhile.
 */
final readonly class TimesToUtc
{
    public const MIGRATION = '2026_12_27_000001_store_times_in_utc';

    /** What is written as it happens, so none of it lies ahead of now. */
    private const PAST = ['created_at', 'updated_at', 'last_login_at', 'published_at'];

    /** Between two servers' clocks; the smallest difference between two zones is twice this. */
    private const LEEWAY_MINUTES = 15;

    /** @param  array<string, list<string>>  $tables */
    public function __construct(private Connection $db, private array $tables, private ?Closure $say = null) {}

    /**
     * The migrations before this one were written for times on the site's clock, so they read and write them
     * there, on a site that updates and on one being made; this one then moves what they wrote too.
     */
    public static function whenMigrating(MigrationsStarted $event): void
    {
        $times = new self(DB::connection(), InstantColumns::TABLES);
        $unfinished = $times->unfinished();
        // Any other migration would meet times of both kinds.
        if ($unfinished !== null && $unfinished !== ($event->method === 'up' ? 'migrate' : 'migrate:rollback')) {
            throw new RuntimeException("Nothing was changed. Some of the times are in UTC and some are not: finish `php artisan {$unfinished}` first.");
        }
        if ($times->isMoved()) {
            StoredTime::inZone(null);

            return;
        }
        // A database from before the move was put here, such as a backup.
        self::forgetMoved();

        // Before the older migrations, which would write in the wrong zone too.
        $times->refuseTheFuture($times->begunIn() === null ? $times->newest() : null);
        StoredTime::inZone($times->zone());
    }

    /**
     * Whether a request may write: asked of the database until the move has been seen once, and of a file
     * from then on. A database that cannot answer, one not installed yet included, has no times to keep here.
     */
    public static function seenMoved(): bool
    {
        if (is_file(self::seenMovedPath())) {
            return true;
        }
        try {
            $moved = new self(DB::connection(), [])->isMoved();
        } catch (Throwable) {
            return true;
        }
        if ($moved) {
            @touch(self::seenMovedPath());
        }

        return $moved;
    }

    private static function forgetMoved(): void
    {
        @unlink(self::seenMovedPath());
    }

    private static function seenMovedPath(): string
    {
        return storage_path('framework/times-in-utc');
    }

    /** The zone the site has written its times in so far: its own, unless the operator names another. */
    public static function readAs(): string
    {
        $named = (string) config('openpne.stored_timezone');
        if ($named === '') {
            return (string) config('app.timezone');
        }
        SiteTimezone::assertUsable($named, 'OPENPNE_STORED_TIMEZONE');

        return $named;
    }

    /** The zone a move that has begun reads the times in, whatever the settings say by now; null before one. */
    public function begunIn(): ?string
    {
        return StoredTimeConversion::zoneOf($this->db);
    }

    /** The command that finishes what was cut off and left some of the times in UTC and some not, or null. */
    public function unfinished(): ?string
    {
        return StoredTimeConversion::unfinished($this->db)
            ?? ($this->begunIn() !== null && ! $this->isMoved() ? 'migrate' : null);
    }

    public function convert(): void
    {
        $begunIn = $this->begunIn();
        $newest = $begunIn === null ? $this->newest() : null;
        if ($begunIn !== null) {
            $this->say("The move has begun before and goes on. Times read as {$begunIn}.");
        } elseif ($newest !== null) {
            $this->say('Times read as '.self::readAs().'. The newest is '.$newest->toDateTimeString().', '.$newest->locale('en')->diffForHumans().'.');
            $this->refuseTheFuture($newest);
        }

        $this->whileDown(fn () => $this->conversion()->toUtc($this->tables));
        StoredTime::inZone(null);
    }

    public function takeBack(): void
    {
        $zone = $this->zone();

        self::forgetMoved();
        $this->whileDown(fn () => $this->conversion()->toWall());
        StoredTime::inZone($zone);
        if ($zone !== self::readAs()) {
            $this->say("The times are on the clock of {$zone} again, and not on the site's, ".self::readAs().'. '
                ."Put APP_TIMEZONE={$zone} in .env for a release that stores times on the site's clock, or OPENPNE_STORED_TIMEZONE={$zone} before you migrate again.");
        }
    }

    /** The newest time of something that has happened, read in the zone; null on a site without members. */
    public function newest(): ?CarbonImmutable
    {
        if (! $this->hasMembers()) {
            return null;
        }

        $past = array_filter(array_map(static fn (array $columns): array => array_values(array_intersect($columns, self::PAST)), $this->tables));
        $ranges = $this->conversion()->ranges($past);

        return $ranges === [] ? null : CarbonImmutable::parse(max(array_column($ranges, 'to')), $this->zone());
    }

    public function isMoved(): bool
    {
        return $this->db->table('migrations')->useWritePdo()->where('migration', self::MIGRATION)->exists();
    }

    /** @throws RuntimeException */
    private function refuseTheFuture(?CarbonImmutable $newest): void
    {
        if ($newest === null || config('openpne.stored_timezone') || $newest->lessThan(now()->addMinutes(self::LEEWAY_MINUTES))) {
            return;
        }

        throw new RuntimeException(sprintf(
            'Nothing was changed. The newest time in the database is %s, which read as %s is still ahead of now (%s), so the times were written in another zone. '
            .'Put the site\'s own zone in APP_TIMEZONE. If APP_TIMEZONE is right and only the times stored so far are in another zone, or a few rows are from the future, name the zone they are in as OPENPNE_STORED_TIMEZONE in .env for this migration.',
            $newest->toDateTimeString(), self::readAs(), CarbonImmutable::now(self::readAs())->toDateTimeString(),
        ));
    }

    /**
     * What a member writes while the times move would be moved again or not at all. A site that the operator
     * has not taken down is taken down here, and stays down when this fails.
     *
     * @throws Throwable
     */
    private function whileDown(Closure $work): void
    {
        $down = app()->maintenanceMode();
        if ($down->active() || ! $this->hasMembers()) {
            $work();
            if ($down->active()) {
                $this->say('The site is still in maintenance mode. `php artisan up` opens it.');
            }

            return;
        }

        $down->activate(['except' => [], 'redirect' => null, 'retry' => 60, 'refresh' => null, 'secret' => null, 'status' => 503, 'template' => null]);
        $work();
        $down->deactivate();
    }

    private function hasMembers(): bool
    {
        return $this->db->getSchemaBuilder()->hasTable('members') && $this->db->table('members')->useWritePdo()->exists();
    }

    private function zone(): string
    {
        return $this->begunIn() ?? self::readAs();
    }

    private function conversion(): StoredTimeConversion
    {
        return new StoredTimeConversion($this->db, new DateTimeZone($this->zone()), function (string $table, int $rows): void {
            $this->say("{$table}: ".number_format($rows).' rows');
        });
    }

    private function say(string $line): void
    {
        if ($this->say !== null) {
            ($this->say)($line);
        } elseif (app()->runningInConsole() && ! app()->runningUnitTests()) {
            fwrite(STDERR, "\n  {$line}");
        }
    }
}
