<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\McpWrite;
use App\Models\Member;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use LogicException;

/**
 * Keeps a form sent again after its answer was lost from writing twice (docs/internals/feature-modules.md, "Sent once").
 */
final class SentOnce
{
    public const MINUTES = 60;

    /** Sent by the Modern client (resources/js/lib/send-key.ts). */
    public const HEADER = 'X-Send-Key';

    /** Printed by `@csrf` into every form a Blade page carries, and taken out of the input by TakeSendKey. */
    public const FIELD = '_send_key';

    /** @var array{member_id: int, call_hash: string}|null the form under way, until what it makes has its record */
    private ?array $sending = null;

    /** @var class-string<Model>|null */
    private ?string $makes = null;

    /** @var array<class-string<Model>, true> */
    private array $listening = [];

    public function __construct(private readonly Dispatcher $events) {}

    /** Nothing for a guest, whose forms make no post. */
    public static function field(): HtmlString
    {
        return new HtmlString(PageMember::id() === null ? '' : '<input type="hidden" name="'.self::FIELD.'" value="'.bin2hex(random_bytes(16)).'" autocomplete="off">');
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $makes
     * @param  Closure(): T  $write
     * @return T what was written, now or when the same was sent before
     */
    public function write(Request $request, string $makes, Closure $write): Model
    {
        $made = null;

        return $this->unlessWritten($request, $makes, function () use (&$made, $write): void {
            $made = $write();
        }) ?? $made ?? throw new LogicException("No {$makes} was made.");
    }

    /**
     * For a write that does not answer with the one model it makes.
     *
     * @template T of Model
     *
     * @param  class-string<T>  $makes  written in a transaction, which the second of two at once is rolled back with
     * @param  Closure(): mixed  $write  not run, or undone, where the same was written before
     * @return T|null what was written before; null when it was written now
     */
    public function unlessWritten(Request $request, string $makes, Closure $write): ?Model
    {
        $member = $request->user('member');
        $key = $request->attributes->get(self::FIELD);
        if (! $member instanceof Member || ! is_string($key) || preg_match('/\A[0-9a-f]{32}\z/', $key) !== 1) {
            $write();

            return null;
        }
        $sending = ['member_id' => (int) $member->getKey(), 'call_hash' => self::hashOf($request, $key)];
        $before = McpWrite::query()->where($sending)->first();
        // Ahead of the write, which might refuse the second for what the first one filled or used up.
        if ($before !== null && $this->stands($before)) {
            return $makes::query()->findOrFail($before->made_id);
        }

        if (! isset($this->listening[$makes])) {
            $this->events->listen('eloquent.created: '.$makes, $this->keep(...));
            $this->listening[$makes] = true;
        }
        [$this->sending, $this->makes] = [$sending, $makes];
        try {
            $write();

            return null;
        } catch (AlreadySent $e) {
            return $makes::query()->findOrFail($e->madeId);
        } finally {
            $this->sending = $this->makes = null;
        }
    }

    /**
     * The key alone is not enough: Back brings a Classic form back with the key it was sent with, and what is written in
     * it then is something new.
     */
    private static function hashOf(Request $request, string $key): string
    {
        $files = array_map(
            static fn (mixed $file): mixed => $file instanceof UploadedFile && $file->isValid() ? [$file->getClientOriginalName(), hash_file('sha256', $file->getPathname())] : null,
            Arr::dot($request->allFiles()),
        );

        // Keyed, as the hash of a short message alone would give the message away.
        return hash_hmac('sha256', 'form '.json_encode([$key, $request->path(), $request->except(['_token', ...array_keys($request->allFiles())]), $files], JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR), (string) config('app.key'));
    }

    private function stands(McpWrite $before): bool
    {
        return $before->created_at->gt(now()->subMinutes(self::MINUTES)) && $before->made() !== null;
    }

    /** @throws AlreadySent which rolls this one back */
    private function keep(Model $made): void
    {
        if ($this->sending === null || $made::class !== $this->makes) {
            return;
        }
        if ($made->getConnection()->transactionLevel() === 0) {
            throw new LogicException('What a form makes once is written in a transaction.');
        }

        $sending = $this->sending;
        $before = McpWrite::claim($sending, $made, $this->stands(...));
        if ($before !== null) {
            throw new AlreadySent($before->made_id);
        }

        // What else the write makes, such as the other to-dos of an import, is not looked at.
        $this->sending = null;
        // Rolled back, it has none: an Action may try its transaction again.
        DB::afterRollBack(function () use ($sending): void {
            if ($this->makes !== null) {
                $this->sending = $sending;
            }
        });
    }
}
