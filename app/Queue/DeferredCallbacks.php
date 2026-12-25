<?php

declare(strict_types=1);

namespace App\Queue;

use Closure;
use Illuminate\Support\Defer\DeferredCallbackCollection;

/**
 * The framework's, except that each is taken off before it runs. The framework takes it off by its place afterwards, and
 * counting them ({@see DeferredQueue}) numbers them anew: what a callback deferred was then lost, or run twice.
 */
final class DeferredCallbacks extends DeferredCallbackCollection
{
    public function invokeWhen(?Closure $when = null): void
    {
        while ($this->callbacks !== []) {
            $this->forgetDuplicates();
            $callback = array_shift($this->callbacks);

            if ($when === null || $when($callback)) {
                rescue($callback);
            }
        }
    }
}
