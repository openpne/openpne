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
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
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
        GroupEvent::class, GroupEventComment::class, GroupMessage::class, DirectMessage::class, GroupCalendarEntry::class,
    ];

    /** @var array{member_id: int, call_hash: string}|null the call under way */
    private ?array $call = null;

    private ?int $repeatOf = null;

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

        $outer = [$this->call, $this->repeatOf];
        $repeatOf = $arguments[self::REPEAT_OF] ?? null;
        $this->repeatOf = is_numeric($repeatOf) ? (int) $repeatOf : null;
        $this->call = [
            'member_id' => (int) $member->getKey(),
            // Keyed, as the hash of a short message alone would give the message away.
            'call_hash' => hash_hmac('sha256', $tool.' '.json_encode(self::sorted(array_diff_key($arguments, [self::REPEAT_OF => true])), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), (string) config('app.key')),
        ];

        try {
            return $handle();
        } finally {
            [$this->call, $this->repeatOf] = $outer;
        }
    }

    /** @throws ValidationException where the call was carried out already, which rolls this one back */
    private function keep(Model $made): void
    {
        if ($this->call === null) {
            return;
        }
        if ($made->getConnection()->transactionLevel() === 0) {
            throw new LogicException('What a tool makes once is written in a transaction.');
        }

        $what = ['made' => Str::snake(class_basename($made), ' '), 'made_id' => $made->getKey(), 'created_at' => now()];

        try {
            McpWrite::create([...$this->call, ...$what]);
        } catch (UniqueConstraintViolationException) {
            $before = McpWrite::query()->where($this->call)->lockForUpdate()->firstOrFail();
            if ($before->created_at->gt(now()->subMinutes(self::MINUTES)) && $before->made_id !== $this->repeatOf) {
                throw ValidationException::withMessages([self::REPEAT_OF => [self::told($before)]]);
            }
            $before->update($what);
        }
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
