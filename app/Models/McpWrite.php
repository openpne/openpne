<?php

declare(strict_types=1);

namespace App\Models;

use App\Mcp\WrittenOnce;
use App\Models\Concerns\StoresTimesInUtc;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * That a tool call was carried out, and what it made (docs/internals/mcp.md, "Written once").
 *
 * @property int $id
 * @property int $member_id
 * @property string $call_hash
 * @property string $made
 * @property int $made_id
 * @property Carbon $created_at
 */
class McpWrite extends Model
{
    use MassPrunable;
    use StoresTimesInUtc;

    public $timestamps = false;

    protected $fillable = ['member_id', 'call_hash', 'made', 'made_id', 'created_at'];

    protected $casts = ['member_id' => 'integer', 'made_id' => 'integer', 'created_at' => 'datetime'];

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subMinutes(WrittenOnce::MINUTES));
    }
}
