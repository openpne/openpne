<?php

namespace App\Session;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;

/** See docs/internals/sessions.md, "What a guest's form leaves". */
final class GuestFlashLimit
{
    /** Of the old input as a whole and of the error messages as a whole, as the session's JSON writes them. */
    public const MAX_BYTES = 65536;

    private const MAX_BAG_NAME_BYTES = 100;

    public static function apply(Session $session): void
    {
        $input = $session->get('_old_input');
        if (is_array($input) && self::bytes($input) > self::MAX_BYTES) {
            $left = self::MAX_BYTES;
            $session->put('_old_input', self::fitting($input, $left));
        }

        $errors = $session->get('errors');
        if ($errors instanceof ViewErrorBag) {
            $kept = array_filter($errors->getBags(), fn (int|string $name): bool => strlen((string) $name) <= self::MAX_BAG_NAME_BYTES, ARRAY_FILTER_USE_KEY);
            $messages = array_map(fn (MessageBag $bag): array => $bag->getMessages(), $kept);
            $over = self::bytes($messages) > self::MAX_BYTES;
            if ($over || count($kept) < count($errors->getBags())) {
                $left = self::MAX_BYTES;
                $bags = new ViewErrorBag;
                foreach ($over ? self::fitting($messages, $left) : $messages as $name => $fields) {
                    // Reindexed, since a page reads a field's first message by its index.
                    $fields = array_map(array_values(...), array_filter($fields));
                    if ($fields !== []) {
                        $bags->put((string) $name, new MessageBag($fields));
                    }
                }
                $session->put('errors', $bags);
            }
        }
    }

    /**
     * Whole values only, in the form's order: a cut one would come back as if the visitor had typed it.
     * A nested field is weighed value by value, so that one long answer does not take the others with it.
     *
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     */
    private static function fitting(array $input, int &$left): array
    {
        $kept = [];
        foreach ($input as $name => $value) {
            $bytes = self::bytes([$name => is_array($value) ? [] : $value]);
            if ($bytes > $left) {
                continue;
            }
            $left -= $bytes;
            $kept[$name] = is_array($value) ? self::fitting($value, $left) : $value;
        }

        return $kept;
    }

    /** @param  array<array-key, mixed>  $input */
    private static function bytes(array $input): int
    {
        $json = json_encode($input);

        return $json === false ? PHP_INT_MAX : strlen($json);
    }
}
