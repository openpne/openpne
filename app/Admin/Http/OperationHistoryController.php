<?php

declare(strict_types=1);

namespace App\Admin\Http;

use App\Admin\Operations\OperationHistoryScreen;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class OperationHistoryController extends Controller
{
    public function __invoke(Request $request): Response
    {
        return Inertia::render('operations', (new OperationHistoryScreen)->toProps($request));
    }
}
