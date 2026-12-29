<?php

declare(strict_types=1);

namespace App\Admin\Http;

use App\Admin\SettingsIndex;
use App\Http\Controllers\Controller;
use Inertia\Inertia;
use Inertia\Response;

final class SettingsIndexController extends Controller
{
    public function __invoke(SettingsIndex $screen): Response
    {
        return Inertia::render('settings-index', $screen->toProps());
    }
}
