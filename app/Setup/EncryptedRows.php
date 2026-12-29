<?php

declare(strict_types=1);

namespace App\Setup;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;

/**
 * What the database holds encrypted under APP_KEY, written again under another key. A column that begins to be
 * encrypted joins COLUMNS (ReplaceKeysCommandTest).
 */
final class EncryptedRows
{
    /** @var array<string, list<string>> table => columns */
    public const COLUMNS = [
        'members' => ['two_factor_secret', 'two_factor_recovery_codes'],
        'ai_call_destinations' => ['url', 'secret'],
        'external_accounts' => ['refresh_token'],
    ];

    /** Queued work, in whose JSON a job that ShouldBeEncrypted has its command encrypted. */
    public const QUEUES = ['jobs', 'failed_jobs'];

    /**
     * @param  Encrypter  $from  reads what any of the keys until now has written
     * @return array{int, int} the values written again, and those no key could read, which stay as they are
     */
    public static function rewrite(Encrypter $from, Encrypter $to): array
    {
        $done = $unreadable = 0;
        $again = static function (string $value) use ($from, $to, &$done, &$unreadable): ?string {
            try {
                // Not unserialized: what is inside is nobody's business here.
                $plain = $from->decryptString($value);
            } catch (DecryptException) {
                $unreadable++;

                return null;
            }
            $done++;

            return $to->encryptString($plain);
        };

        foreach (self::COLUMNS as $table => $columns) {
            DB::table($table)->select(['id', ...$columns])
                ->where(static function ($any) use ($columns): void {
                    array_map(static fn (string $column) => $any->orWhereNotNull($column), $columns);
                })
                ->eachById(static function (object $row) use ($table, $columns, $again): void {
                    $new = [];
                    foreach ($columns as $column) {
                        $new[$column] = $row->{$column} === null ? null : $again((string) $row->{$column});
                    }
                    $new = array_filter($new, is_string(...));
                    if ($new !== []) {
                        DB::table($table)->where('id', $row->id)->update($new);
                    }
                }, 200);
        }

        foreach (self::QUEUES as $table) {
            DB::table($table)->select(['id', 'payload'])->eachById(static function (object $row) use ($table, $again): void {
                $payload = json_decode((string) $row->payload, true);
                $command = $payload['data']['command'] ?? null;
                // Laravel writes a serialized object plainly, which begins with "O:".
                if (! is_string($command) || str_starts_with($command, 'O:')) {
                    return;
                }
                $new = $again($command);
                if ($new !== null) {
                    $payload['data']['command'] = $new;
                    DB::table($table)->where('id', $row->id)->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
                }
            }, 200);
        }

        return [$done, $unreadable];
    }
}
