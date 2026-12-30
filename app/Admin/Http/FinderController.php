<?php

declare(strict_types=1);

namespace App\Admin\Http;

use App\Admin\Finder;
use Illuminate\Http\JsonResponse;

/** Asked for when the box is used, so that the other pages do not carry it. */
final class FinderController
{
    public function __invoke(Finder $finder): JsonResponse
    {
        return new JsonResponse($finder->index());
    }
}
