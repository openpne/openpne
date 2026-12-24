<?php

declare(strict_types=1);

namespace App\Admin\Http;

use App\Admin\AdminApp;
use App\Admin\Settings\SettingsScreen;
use App\Http\Controllers\Controller;
use App\Models\Member;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class SettingsController extends Controller
{
    public function show(string $settings): Response
    {
        $screen = $this->screen($settings);

        return Inertia::render($screen->component(), $screen->toProps());
    }

    public function update(Request $request, string $settings): RedirectResponse
    {
        $screen = $this->screen($settings);
        $actor = $request->user('member');
        assert($actor instanceof Member);

        $screen->save($request->validate($screen->rules(), attributes: $screen->attributes()), $actor);

        return redirect($screen::getUrl(), 303)->with('status', __('Saved'));
    }

    private function screen(string $slug): SettingsScreen
    {
        $screen = AdminApp::settings()[$slug];
        abort_unless($screen::canAccess(), 403);

        return app($screen);
    }
}
