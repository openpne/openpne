<?php

declare(strict_types=1);

namespace App\Admin\Http;

use App\Admin\Settings\Screens\SnsBaseSettings;
use App\Features\AdminOperations\SettingsSnapshot;
use App\Http\Controllers\Controller;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use App\Support\SurfaceMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class SurfaceModeController extends Controller
{
    /** Writes only while the mode is still the one the dialog showed: `stored` is its row (null for none) and `current` what that row, or the configuration under it, came to. */
    public function __invoke(Request $request, SnsSettingService $settings): RedirectResponse
    {
        $actor = $request->user('member');
        assert($actor instanceof Member);
        $shown = $request->validate([
            'mode' => ['required', 'string', Rule::enum(SurfaceMode::class), 'different:current'],
            'stored' => ['present', 'nullable', 'string'],
            'current' => ['required', 'string'],
        ], attributes: ['mode' => SnsSettingKey::SurfaceMode->label()]);

        $before = SettingsSnapshot::ofSettings([SnsSettingKey::SurfaceMode]);
        $now = SnsSettingKey::SurfaceMode->decode($settings->stored(SnsSettingKey::SurfaceMode));

        if ($now->value !== $shown['current'] || ! $settings->putIfUnchanged(SnsSettingKey::SurfaceMode, $shown['stored'], SurfaceMode::from($shown['mode']))) {
            throw ValidationException::withMessages(['mode' => __('The surface mode was changed elsewhere meanwhile. Check the current mode and choose again.')])
                ->redirectTo(SnsBaseSettings::getUrl());
        }

        $before->record(SnsBaseSettings::class, $actor);

        return redirect(SnsBaseSettings::getUrl(), 303)->with('status', __('Surface mode switched'));
    }
}
