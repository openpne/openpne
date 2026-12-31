<?php

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Model;

/**
 * What the upgrade from OpenPNE 3 left behind. OpenPNE 2027.01.01 was the last version to write it
 * (docs/internals/upgrade.md, "The state table"); a site installed new has no rows.
 */
class UpgradeState extends Model
{
    use StoresTimesInUtc;

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    /** The step that copied communities' activities into talk; its `finished_at` is when. */
    public const GROUP_MESSAGES = 'GroupMessageUpgrade';

    /** Written once, by the first run that reached its end. */
    public const COMPLETED_KEY = 'upgrade_completed';

    /** There while `--force-restart` empties the tables; then no other row holds. */
    public const RESET_KEY = 'reset_running';

    protected $table = 'openpne4_upgrade_state';

    protected $guarded = [];

    protected $casts = [
        'rows_affected' => 'integer',
        'metadata' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    /** Whether an upgrade was started here and not recorded as finished. */
    public static function unfinished(): bool
    {
        $keys = self::query()->pluck('step_key');

        return $keys->isNotEmpty() && (! $keys->contains(self::COMPLETED_KEY) || $keys->contains(self::RESET_KEY));
    }
}
