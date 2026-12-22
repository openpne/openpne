<?php

namespace App\Session;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\ViewErrorBag;

/** See docs/internals/sessions.md, "What a guest's form leaves". */
final class GuestFlashLimit
{
    /** Of the old input as a whole, as the session's JSON writes it. */
    public const MAX_BYTES = 32768;

    private const MAX_BAG_NAME_BYTES = 100;

    public static function apply(Session $session): void
    {
        $input = $session->get('_old_input');
        if (is_array($input) && self::bytes($input) > self::MAX_BYTES) {
            $session->put('_old_input', self::fitting($input));
        }

        $errors = $session->get('errors');
        if ($errors instanceof ViewErrorBag) {
            $kept = array_filter($errors->getBags(), fn (int|string $name): bool => strlen((string) $name) <= self::MAX_BAG_NAME_BYTES, ARRAY_FILTER_USE_KEY);
            if (count($kept) < count($errors->getBags())) {
                $bags = new ViewErrorBag;
                foreach ($kept as $name => $bag) {
                    $bags->put((string) $name, $bag);
                }
                $session->put('errors', $bags);
            }
        }
    }

    /**
     * Whole fields only, in the form's order: a cut value would come back as if the visitor had typed it.
     *
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     */
    private static function fitting(array $input): array
    {
        $left = self::MAX_BYTES;

        return array_filter($input, function (mixed $value, int|string $name) use (&$left): bool {
            $bytes = self::bytes([$name => $value]);
            if ($bytes > $left) {
                return false;
            }
            $left -= $bytes;

            return true;
        }, ARRAY_FILTER_USE_BOTH);
    }

    /** @param  array<array-key, mixed>  $input */
    private static function bytes(array $input): int
    {
        $json = json_encode($input);

        return $json === false ? PHP_INT_MAX : strlen($json);
    }
}
