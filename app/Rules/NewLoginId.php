<?php

declare(strict_types=1);

namespace App\Rules;

/** Never holds an "@", so a login ID and an address are told apart by what was typed. */
final class NewLoginId
{
    private const PATTERN = '/\A[a-z][a-z0-9._-]{2,31}\z/';

    public static function accepts(string $loginId): bool
    {
        return preg_match(self::PATTERN, $loginId) === 1;
    }

    /** @return list<mixed> */
    public static function rules(): array
    {
        return ['required', 'string', 'regex:'.self::PATTERN];
    }
}
