<?php

declare(strict_types=1);

namespace App\Admin\Http;

use App\Admin\System\SiteReportScreen;
use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;

final class SiteReportController extends Controller
{
    public function __invoke(SiteReportScreen $screen): Response
    {
        return Inertia::render('site-report', $screen->toProps());
    }
}
