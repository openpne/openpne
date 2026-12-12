<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use Illuminate\Contracts\Support\MessageBag;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Classic posts OpenPNE 3's `<form>[message]` and Modern posts `note`. Line breaks are normalized
 * before the length is counted, so one counts as one character.
 */
final class RequestNote
{
    public const MAX_LENGTH = 1000;

    /** @param  Closure(?string, ?MessageBag, ?string): Response  $again  from again() */
    public static function from(Request $request, string $classicForm, Closure $again): ?string
    {
        $field = self::field($request, $classicForm);
        $value = self::normalized($request, $field);

        $data = [];
        Arr::set($data, $field, $value);
        $validator = Validator::make($data, [$field => ['nullable', 'string', 'max:'.self::MAX_LENGTH]], [], [$field => __('Short note')]);
        if ($validator->fails()) {
            throw new HttpResponseException($again(is_string($value) ? $value : null, $validator->errors(), null));
        }

        return $value === null || $value === '' ? null : $value;
    }

    /** @param  Closure(?string, ?MessageBag, ?string): Response  $again  from again() */
    public static function refused(Request $request, string $classicForm, Closure $again, string $error): Response
    {
        $value = self::normalized($request, self::field($request, $classicForm));

        return $again(is_string($value) ? $value : null, null, $error);
    }

    /**
     * Classic answers on the request's own form, rendered in this response with the draft, so no draft is
     * ever put in the session for another form to pick up; Modern returns to the screen whose dialog kept it.
     *
     * @param  Closure(): (View|Response)  $classicForm
     * @return Closure(?string, ?MessageBag, ?string): Response
     */
    public static function again(Request $request, string $feature, string $modernScreen, Closure $classicForm): Closure
    {
        return function (?string $draft, ?MessageBag $errors, ?string $error) use ($request, $feature, $modernScreen, $classicForm): Response {
            if (SurfaceResolver::resolve($request, $feature) === SurfaceResolver::MODERN) {
                $redirect = redirect()->to($modernScreen);
                if ($errors !== null) {
                    $redirect->withErrors($errors);
                }

                return $error === null ? $redirect : $redirect->with('error', $error);
            }

            $form = $classicForm();
            if (! $form instanceof View) {
                return $form;
            }
            if ($error !== null) {
                session()->now('error', $error);
            }

            return response($form->with('draft', $draft)->withErrors($errors?->toArray() ?? []), 422);
        };
    }

    private static function field(Request $request, string $classicForm): string
    {
        return $request->has($classicForm) ? $classicForm.'.message' : 'note';
    }

    private static function normalized(Request $request, string $field): mixed
    {
        $value = $request->input($field);

        return is_string($value) ? str_replace(["\r\n", "\r"], "\n", $value) : $value;
    }
}
