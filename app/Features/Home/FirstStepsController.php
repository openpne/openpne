<?php

declare(strict_types=1);

namespace App\Features\Home;

use App\Http\Controllers\Controller;
use App\Http\Requests\Member\DismissFirstStepsRequest;
use Illuminate\Http\Response;

/** The client is a fire-and-forget fetch rather than an Inertia visit, so this answers 204 with no body. */
final class FirstStepsController extends Controller
{
    public function dismiss(DismissFirstStepsRequest $request): Response
    {
        $this->viewer()->dismissFirstSteps();

        return response()->noContent();
    }
}
