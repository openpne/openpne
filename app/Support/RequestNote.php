<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Classic posts OpenPNE 3's `<form>[message]` and Modern posts `note`. Line breaks are normalized
 * before the length is counted, so one counts as one character.
 */
final class RequestNote
{
    public const MAX_LENGTH = 1000;

    /** `$form` is the URL of the screen holding this request's form, built from the request's own destination, never the Referer. */
    public static function from(Request $request, string $classicForm, string $form): ?string
    {
        $field = $request->has($classicForm) ? $classicForm.'.message' : 'note';
        $value = $request->input($field);
        if (is_string($value)) {
            $value = str_replace(["\r\n", "\r"], "\n", $value);
        }

        $data = [];
        Arr::set($data, $field, $value);
        try {
            Validator::make($data, [$field => ['nullable', 'string', 'max:'.self::MAX_LENGTH]], [], [$field => __('Short note')])->validate();
        } catch (ValidationException $e) {
            throw $e->redirectTo($form);
        }

        return $value === null || $value === '' ? null : $value;
    }

    /** Back to the request's own form with only the draft, for a refusal the member can send again after. */
    public static function refused(Request $request, string $classicForm, string $form, string $error): RedirectResponse
    {
        return redirect()->to($form)->withInput($request->only([$classicForm, 'note']))->with('error', $error);
    }
}
