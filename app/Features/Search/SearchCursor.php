<?php

declare(strict_types=1);

namespace App\Features\Search;

use App\Support\Stream\StreamCursor;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/** A window can end at a row the reader may not see, whose id and time the cursor must not tell (docs/internals/search.md). */
final class SearchCursor
{
    public static function seal(?StreamCursor $cursor): ?string
    {
        return $cursor === null ? null : Crypt::encryptString((string) $cursor);
    }

    /** Null for what does not read as one. */
    public static function open(mixed $sealed): ?StreamCursor
    {
        try {
            return is_string($sealed) ? StreamCursor::tryParse(Crypt::decryptString($sealed)) : null;
        } catch (DecryptException) {
            return null;
        }
    }
}
