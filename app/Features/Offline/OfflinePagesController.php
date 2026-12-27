<?php

declare(strict_types=1);

namespace App\Features\Offline;

use App\Models\Member;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * The addresses a device keeps beside its talks (docs/internals/offline.md). It then asks for each as the page it is,
 * which answers as it would the member, so nothing here decides who may read what.
 */
final class OfflinePagesController
{
    /** What a device names of its own: the pages the member opened, and what the home leads to. */
    private const int MOST_NAMED = 150;

    public function __invoke(Request $request, PageStamps $stamps): JsonResponse
    {
        /** @var Member $viewer */
        $viewer = $request->user('member');
        $also = $request->query('also');
        $named = is_string($also) ? array_slice(explode(' ', $also), 0, self::MOST_NAMED) : [];

        return response()->json([
            'memberId' => $viewer->getKey(),
            'version' => Inertia::getVersion(),
            ...$stamps($viewer, $named),
        ])->header('Cache-Control', 'private, no-store');
    }
}
