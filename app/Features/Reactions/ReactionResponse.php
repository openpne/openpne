<?php

namespace App\Features\Reactions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * JSON unless the request names another answer, since callers that send no Accept header have always
 * had JSON (docs/internals/reactions.md, "Classic").
 */
final class ReactionResponse
{
    /** The id the Classic box carries, and the fragment a page answer lands on. */
    public static function anchor(Model $reactable): string
    {
        return 'like-'.$reactable->getMorphClass().'-'.$reactable->getKey();
    }

    /**
     * Called after the surface's gate, so a refused request is still the gate's 404.
     *
     * @param  array<string, mixed>  $rules
     */
    public static function emoji(Request $request, array $rules, Model $reactable, string $fallback): string
    {
        try {
            return (string) $request->validate($rules)['emoji'];
        } catch (ValidationException $e) {
            if (self::wantsPage($request)) {
                throw new HttpResponseException(self::back($request, $reactable, $fallback));
            }

            throw $e;
        }
    }

    /**
     * Called after the write, so a page answer and a JSON one have done the same thing.
     *
     * @param  callable(): list<array{emoji: string, count: int, mine: bool}>  $chips
     */
    public static function written(Request $request, Model $reactable, callable $chips, string $fallback): JsonResponse|RedirectResponse
    {
        if (self::wantsPage($request)) {
            return self::back($request, $reactable, $fallback);
        }

        return response()->json(['reactions' => $chips()]);
    }

    /** @param  list<array{emoji: string, count: int, members: list<array<string, mixed>>}>  $groups */
    public static function reactors(Request $request, array $groups): JsonResponse|Response
    {
        if ($request->query('fragment') === 'classic') {
            return response()
                ->view('reactions._classic-reactors', ['groups' => $groups])
                ->header('Cache-Control', 'private, no-store');
        }

        return response()->json(['groups' => $groups]);
    }

    private static function wantsPage(Request $request): bool
    {
        return $request->input('respond') === 'page' && ! $request->wantsJson();
    }

    /**
     * The Referer only when it is this origin (never a raw back(), which follows any absolute URL);
     * otherwise the content's own screen.
     */
    private static function back(Request $request, Model $reactable, string $fallback): RedirectResponse
    {
        $referer = $request->headers->get('referer');
        $origin = $request->getSchemeAndHttpHost().'/';
        $target = is_string($referer) && str_starts_with($referer, $origin) ? strtok($referer, '#') : $fallback;

        return redirect()->to($target.'#'.self::anchor($reactable));
    }
}
