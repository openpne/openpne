<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DirectMessage;
use App\Models\GroupCalendarEntry;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\McpWrite;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Models\Todo;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Keeps a call made again after its answer was lost from writing twice (docs/internals/mcp.md, "Written once"). The
 * record goes into the transaction that writes the post, so neither is there without the other.
 */
final class WrittenOnce
{
    public const MINUTES = 10;

    /** The argument that says the same is really to be written again. */
    public const REPEAT_OF = 'repeat_of';

    /** What the tools marked #[WritesOnce] make. */
    private const MADE = [
        Diary::class, DiaryComment::class, TimelinePost::class, GroupTopic::class, GroupTopicComment::class,
        GroupEvent::class, GroupEventComment::class, GroupMessage::class, DirectMessage::class, GroupCalendarEntry::class, Todo::class,
    ];

    /** @var array{member_id: int, call_hash: string}|null the call under way */
    private ?array $call = null;

    private ?int $repeatOf = null;

    /** The call has its record: what else is made while it runs, such as the line on the timeline that tells of a diary, is not its own. */
    private bool $kept = false;

    private bool $listening = false;

    public function __construct(private readonly Dispatcher $events) {}

    /**
     * @template T
     *
     * @param  array<string, mixed>  $arguments  as the caller sent them
     * @param  Closure(): T  $handle
     * @return T
     */
    public function during(Member $member, string $tool, array $arguments, Closure $handle): mixed
    {
        // The post's own event and not a transaction around the tool: a read before the Action's lock would fix what MySQL shows it.
        if (! $this->listening) {
            $this->events->listen(array_map(static fn (string $made): string => 'eloquent.created: '.$made, self::MADE), $this->keep(...));
            $this->listening = true;
        }

        $outer = [$this->call, $this->repeatOf, $this->kept];
        $this->kept = false;
        $repeatOf = $arguments[self::REPEAT_OF] ?? null;
        $this->repeatOf = is_numeric($repeatOf) ? (int) $repeatOf : null;
        $this->call = [
            'member_id' => (int) $member->getKey(),
            // Keyed, as the hash of a short message alone would give the message away.
            'call_hash' => hash_hmac('sha256', $tool.' '.json_encode(self::sorted(array_diff_key($arguments, [self::REPEAT_OF => true])), JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR), (string) config('app.key')),
        ];

        try {
            return $handle();
        } finally {
            [$this->call, $this->repeatOf, $this->kept] = $outer;
        }
    }

    /**
     * A limit the first call filled refuses the second before anything is made: that is still a call carried out, and no
     * reason to delete something and try again.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     *
     * @throws ValidationException
     */
    public function orWhatItMade(Closure $write): mixed
    {
        try {
            return $write();
        } catch (ValidationException $refused) {
            $before = $this->call === null ? null : McpWrite::query()->where($this->call)->first();
            throw $before !== null && $this->stands($before) ? ValidationException::withMessages([self::REPEAT_OF => [self::told($before)]]) : $refused;
        }
    }

    private function stands(McpWrite $before): bool
    {
        return $before->created_at->gt(now()->subMinutes(self::MINUTES)) && $before->made_id !== $this->repeatOf && self::isThere($before);
    }

    /** @throws ValidationException where the call was carried out already, which rolls this one back */
    private function keep(Model $made): void
    {
        if ($this->call === null || $this->kept) {
            return;
        }
        if ($made->getConnection()->transactionLevel() === 0) {
            throw new LogicException('What a tool makes once is written in a transaction.');
        }

        $record = new McpWrite([...$this->call, 'made' => self::nameOf($made::class), 'made_id' => $made->getKey(), 'created_at' => now()]);
        // One statement that locks the row there is. An insert that fails would share it first, and two of those deadlock on MySQL.
        McpWrite::query()->upsert([$record->getAttributes()], ['member_id', 'call_hash'], ['member_id']);
        $before = McpWrite::query()->where($this->call)->lockForUpdate()->firstOrFail();

        if ($before->made_id !== $record->made_id || $before->made !== $record->made) {
            if ($this->stands($before)) {
                throw ValidationException::withMessages([self::REPEAT_OF => [self::told($before)]]);
            }
            $before->update($record->only(['made', 'made_id', 'created_at']));
        }

        $this->kept = true;
        // Rolled back, it has none: an Action may try its transaction again.
        DB::afterRollBack(function (): void {
            $this->kept = false;
        });
    }

    /** What was deleted since may be written again. A locking read, as a plain one may not see on MySQL what was just committed. */
    private static function isThere(McpWrite $before): bool
    {
        $class = array_find(self::MADE, static fn (string $made): bool => self::nameOf($made) === $before->made);

        return $class !== null && $class::query()->whereKey($before->made_id)->sharedLock()->first() !== null;
    }

    /** @param  class-string<Model>  $class */
    private static function nameOf(string $class): string
    {
        return Str::snake(class_basename($class), ' ');
    }

    private static function told(McpWrite $before): string
    {
        return 'Nothing was written now, because this very call was carried out '.max(1, (int) $before->created_at->diffInSeconds(now(), true)).' seconds ago: '
            ."it made {$before->made} {$before->made_id}. If you did not get the answer to that call, this is it, and you are done. "
            .'Only if the same is meant to stand there a second time, call again with '.self::REPEAT_OF.": {$before->made_id}.";
    }

    /** The same arguments in another order are the same call. */
    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sorted(...), $value);
    }
}
