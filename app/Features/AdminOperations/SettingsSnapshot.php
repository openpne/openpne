<?php

declare(strict_types=1);

namespace App\Features\AdminOperations;

use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * What a settings screen held before a save, to record which items the save changed. Read without a
 * lock, so of two saves at once on one screen each may be recorded with the other's items.
 */
final class SettingsSnapshot
{
    /**
     * @param  Closure(): array<string, string|null>  $read
     * @param  array<string, string|null>  $before
     */
    private function __construct(private readonly Closure $read, private readonly array $before) {}

    /** @param  list<SnsSettingKey>  $keys */
    public static function ofSettings(array $keys): self
    {
        return self::of(static function () use ($keys): array {
            $stored = DB::table('sns_settings')
                ->whereIn('key', array_map(static fn (SnsSettingKey $key): string => $key->value, $keys))
                ->pluck('value', 'key');

            $values = [];
            foreach ($keys as $key) {
                // As the site reads it: a first save writes rows that hold the defaults already in effect.
                $values[$key->value] = $key->encode($key->decode(isset($stored[$key->value]) ? (string) $stored[$key->value] : null));
            }

            return $values;
        });
    }

    /** @param  Closure(): array<string, string|null>  $read  item name => anything that differs once the item changed */
    public static function of(Closure $read): self
    {
        return new self($read, $read());
    }

    /**
     * Records nothing when nothing changed.
     *
     * @param  class-string|null  $screen  the settings page, or null from the command line
     * @param  array<string, mixed>  $by  what led to it
     */
    public function record(?string $screen, ?Member $actor, array $by = []): void
    {
        $after = ($this->read)();
        $changed = array_values(array_filter(
            array_unique([...array_keys($this->before), ...array_keys($after)]),
            fn (string $item): bool => ($this->before[$item] ?? null) !== ($after[$item] ?? null),
        ));

        if ($changed === []) {
            return;
        }

        app(RecordAdminOperation::class)(AdminOperationType::SettingsChanged, $actor, details: [
            ...($screen === null ? [] : ['screen' => class_basename($screen)]),
            'items' => $changed,
            ...$by,
        ]);
    }
}
