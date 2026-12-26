<?php

declare(strict_types=1);

namespace App\Features\TalkImport\Actions;

use App\Database\StoredTime;
use App\Features\TalkImport\ImportedMessage;
use App\Models\ImportedAuthor;
use App\Models\TalkImport;
use Illuminate\Support\Facades\DB;

/**
 * Writes messages as they were said elsewhere: no notice, no mail, no link card read ahead, as nobody is speaking now.
 * One already brought in is passed over, so a run that broke off is run again, and a later export adds only what is new.
 */
class ImportMessages
{
    /** Rows of one INSERT, under the 999 bound parameters SQLite before 3.32 takes. */
    private const int INSERT_ROWS = 100;

    /**
     * @param  list<ImportedMessage>  $messages  in the order they were said
     * @return int how many were new
     */
    public function __invoke(TalkImport $import, array $messages): int
    {
        return DB::transaction(function () use ($import, $messages): int {
            // One writer at a time: two tabs importing one file would both find a message missing.
            $locked = TalkImport::query()->whereKey($import->getKey())->lockForUpdate()->firstOrFail();
            $known = self::known($locked, array_column($messages, 'origin'));
            $new = [];
            foreach ($messages as $message) {
                if (! array_key_exists($message->origin, $known) && ! isset($new[$message->origin])) {
                    $new[$message->origin] = $message;
                }
            }
            if ($new === []) {
                return 0;
            }

            $authors = self::authors($locked, $new);
            $known += self::known($locked, array_values(array_filter(array_column($new, 'replyTo'))));

            foreach ($new as $message) {
                $at = StoredTime::format($message->at);
                $author = $authors[$message->authorOrigin];
                // One by one, for the ids: replies name them, and within one second they keep the order.
                $known[$message->origin] = (int) DB::table('group_messages')->insertGetId([
                    'group_id' => $locked->group_id,
                    'member_id' => $author->member_id,
                    'imported_author_id' => $author->getKey(),
                    'in_reply_to_id' => $message->replyTo === null ? null : $known[$message->replyTo] ?? null,
                    'body' => $message->body,
                    'created_at' => $at,
                    'updated_at' => $at,
                ]);
            }
            foreach (array_chunk($new, self::INSERT_ROWS) as $part) {
                DB::table('imported_messages')->insert(array_map(static fn (ImportedMessage $message): array => [
                    'talk_import_id' => $locked->getKey(),
                    'origin' => $message->origin,
                    'group_message_id' => $known[$message->origin],
                ], $part));
            }
            $locked->touch();

            return count($new);
        }, attempts: 3);
    }

    /**
     * @param  list<string>  $origins
     * @return array<string, int|null> message ids; null for one deleted here since
     */
    private static function known(TalkImport $import, array $origins): array
    {
        return $origins === [] ? [] : DB::table('imported_messages')
            ->where('talk_import_id', $import->getKey())
            ->whereIn('origin', array_values(array_unique($origins)))
            ->pluck('group_message_id', 'origin')
            ->map(static fn (int|string|null $id): ?int => $id === null ? null : (int) $id)
            ->all();
    }

    /**
     * @param  array<string, ImportedMessage>  $messages
     * @return array<string, ImportedAuthor> by origin, each under the name of their latest message
     */
    private static function authors(TalkImport $import, array $messages): array
    {
        $names = array_column($messages, 'authorName', 'authorOrigin');
        $now = StoredTime::format(now());
        foreach (array_chunk($names, self::INSERT_ROWS, preserve_keys: true) as $part) {
            DB::table('imported_authors')->insertOrIgnore(array_map(static fn (string $origin, string $name): array => [
                'source' => $import->source->value, 'origin' => $origin, 'name' => $name, 'created_at' => $now, 'updated_at' => $now,
            ], array_keys($part), $part));
        }

        // Shared, so that a link made now waits for these messages and takes them along.
        return ImportedAuthor::query()->where('source', $import->source)->whereIn('origin', array_keys($names))->sharedLock()->get()->keyBy('origin')->all();
    }
}
