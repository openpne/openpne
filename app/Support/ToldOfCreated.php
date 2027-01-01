<?php

declare(strict_types=1);

namespace App\Support;

use App\Mcp\WrittenOnce;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use WeakMap;

/**
 * Tells a service of what is created, by one listener however many times the service is made: a process that serves many
 * requests makes it anew for each of them and keeps the dispatcher.
 */
final class ToldOfCreated
{
    /** @var WeakMap<Dispatcher, array<string, true>>|null */
    private static ?WeakMap $listening = null;

    /**
     * @param  class-string<SentOnce|WrittenOnce>  $service  the one of the request under way is told
     * @param  list<class-string<Model>>  $makes
     */
    public static function tell(Dispatcher $events, string $service, array $makes): void
    {
        self::$listening ??= new WeakMap;
        $known = self::$listening[$events] ?? [];
        foreach ($makes as $made) {
            if (! isset($known["{$service} {$made}"])) {
                $events->listen('eloquent.created: '.$made, static fn (Model $model) => app($service)->keep($model));
                $known["{$service} {$made}"] = true;
            }
        }
        self::$listening[$events] = $known;
    }
}
