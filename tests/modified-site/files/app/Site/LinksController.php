<?php

declare(strict_types=1);

namespace App\Site;

use App\Http\Controllers\Concerns\RespondsWithSurface;
use App\Http\Controllers\Controller;
use App\Support\SurfaceResolver;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;

class LinksController extends Controller
{
    use RespondsWithSurface;

    public function __invoke(Request $request): View|Response
    {
        $links = SiteLink::query()->orderBy('id')->get(['id', 'title', 'url']);

        return $this->respondWith($request, 'site_links', [
            SurfaceResolver::CLASSIC => fn () => view('site.links', ['links' => $links]),
            SurfaceResolver::MODERN => fn () => Inertia::render('site/links', ['links' => $links]),
        ]);
    }
}
