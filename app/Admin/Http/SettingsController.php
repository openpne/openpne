<?php

declare(strict_types=1);

namespace App\Admin\Http;

use App\Admin\Settings\Screens\DiaryScreen;
use App\Admin\Settings\Screens\RegistrationScreen;
use App\Admin\Settings\SettingsScreen;
use App\Http\Controllers\Controller;
use App\Models\Member;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class SettingsController extends Controller
{
    /** @var array<string, class-string<SettingsScreen>> by the last part of the address */
    public const SCREENS = [
        'diary' => DiaryScreen::class,
        'registration' => RegistrationScreen::class,
    ];

    public function show(string $screen): Response
    {
        $settings = $this->screen($screen);

        return Inertia::render('settings', ['title' => $settings->title(), 'screen' => $screen, 'fields' => $settings->toProps()]);
    }

    public function update(Request $request, string $screen): RedirectResponse
    {
        $settings = $this->screen($screen);
        $actor = $request->user('member');
        assert($actor instanceof Member);

        $settings->save($request->validate($settings->rules(), attributes: $settings->attributes()), $actor);

        return redirect()->route('admin.next.settings', $screen, 303)->with('status', __('Saved'));
    }

    private function screen(string $screen): SettingsScreen
    {
        return app(self::SCREENS[$screen] ?? abort(404));
    }
}
