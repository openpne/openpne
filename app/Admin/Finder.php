<?php

declare(strict_types=1);

namespace App\Admin;

use App\Admin\Content\ContentScreen;
use App\Admin\Groups\GroupListScreen;
use App\Admin\Members\MemberListScreen;
use Illuminate\Support\Facades\Lang;

/**
 * What the box over the sidebar finds: the screens by what else they are called, and the settings inside them.
 * The matching is the browser's (resources/js/admin/find.ts).
 */
final class Finder
{
    /** @return array{screens: array<string, string>, places: list<array{label: string, screen: string, within?: string, url: string, words: string}>, records: list<array{label: string, url: string, inApp: bool}>} `records` are the lists that search what members made */
    public function index(): array
    {
        $screens = [];
        $places = [];
        foreach (AdminApp::SCREENS as $screen) {
            if (! $screen::canAccess()) {
                continue;
            }
            $words = 'finder.'.$screen::slug();
            $screens[$screen::getUrl()] = Lang::has($words) ? __($words) : '';
            foreach (app($screen)->places() as $place) {
                $places[] = ['screen' => $screen::getNavigationLabel(), ...$place];
            }
        }

        return ['screens' => $screens, 'places' => $places, 'records' => array_map(AdminApp::link(...), [MemberListScreen::class, ContentScreen::class, GroupListScreen::class])];
    }
}
