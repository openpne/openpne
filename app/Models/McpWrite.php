<?php

declare(strict_types=1);

namespace App\Models;

use App\Mcp\WrittenOnce;
use App\Models\Concerns\StoresTimesInUtc;
use App\Support\SentOnce;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * That a tool call or a form was carried out, and what it made (docs/internals/mcp.md, "Written once";
 * docs/internals/feature-modules.md, "Sent once").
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

    /** What {@see WrittenOnce} and {@see SentOnce} keep from being made twice, by the name in `made`. */
    public const MADE = [
        Diary::class, DiaryComment::class, TimelinePost::class, GroupTopic::class, GroupTopicComment::class,
        GroupEvent::class, GroupEventComment::class, GroupMessage::class, DirectMessage::class, GroupCalendarEntry::class,
        Todo::class, TodoList::class,
    ];

    /**
     * Says, in the transaction that makes $made, that this call made it. Of two at once the second waits here for the first.
     *
     * @param  array{member_id: int, call_hash: string}  $call
     * @param  Closure(self): bool  $stands  whether an earlier record still counts; one that does not is written over
     * @return self|null the earlier record that counts, for the caller to roll back
     */
    public static function claim(array $call, Model $made, Closure $stands): ?self
    {
        $record = new self([...$call, 'made' => self::nameOf($made::class), 'made_id' => $made->getKey(), 'created_at' => now()]);
        // One statement that locks the row there is. An insert that fails would share it first, and two of those deadlock on MySQL.
        self::query()->upsert([$record->getAttributes()], ['member_id', 'call_hash'], ['member_id']);
        $before = self::query()->where($call)->lockForUpdate()->firstOrFail();
        if ($before->made_id === $record->made_id && $before->made === $record->made) {
            return null;
        }
        if ($stands($before)) {
            return $before;
        }
        $before->update($record->only(['made', 'made_id', 'created_at']));

        return null;
    }

    /** Null for what was deleted since. A locking read, as a plain one may not see on MySQL what was just committed. */
    public function made(): ?Model
    {
        $class = array_find(self::MADE, fn (string $made): bool => self::nameOf($made) === $this->made);

        return $class === null ? null : $class::query()->whereKey($this->made_id)->sharedLock()->first();
    }

    /** @param  class-string<Model>  $class */
    private static function nameOf(string $class): string
    {
        return Str::snake(class_basename($class), ' ');
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subMinutes(max(WrittenOnce::MINUTES, SentOnce::MINUTES)));
    }
}
