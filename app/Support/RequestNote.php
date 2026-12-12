<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

/**
 * Classic posts OpenPNE 3's `<form>[message]` and Modern posts `note`. Line breaks are normalized
 * before the length is counted, so one counts as one character.
 */
final class RequestNote
{
    public const MAX_LENGTH = 1000;

    public static function from(Request $request, string $classicForm): ?string
    {
        $field = $request->has($classicForm) ? $classicForm.'.message' : 'note';
        $value = $request->input($field);
        if (is_string($value)) {
            $value = str_replace(["\r\n", "\r"], "\n", $value);
        }

        $data = [];
        Arr::set($data, $field, $value);
        Validator::make($data, [$field => ['nullable', 'string', 'max:'.self::MAX_LENGTH]], [], [$field => __('Short note')])->validate();

        return $value === null || $value === '' ? null : $value;
    }
}
