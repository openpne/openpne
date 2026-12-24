<?php

declare(strict_types=1);

namespace App\Admin\Http;

use App\Admin\System\CacheTools;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

final class CacheToolsController extends Controller
{
    public function show(CacheTools $screen): Response
    {
        return Inertia::render('cache-tools', $screen->toProps());
    }

    public function clear(CacheTools $screen): RedirectResponse
    {
        $screen->clear();

        return redirect($screen::getUrl(), 303)->with('status', __('Caches cleared'));
    }
}
