<?php

namespace App\Features\Member;

use App\Http\Controllers\Controller;
use App\Support\ClassicAdminBar;
use App\Support\SameOriginReferer;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Refuses a member who cannot enter the panel, so only someone shown the bar can store a choice about it. */
class ClassicAdminBarController extends Controller
{
    public function hide(Request $request): RedirectResponse
    {
        $this->authorizeViewer();
        $this->viewer()->setClassicAdminBar(ClassicAdminBar::Hidden);

        return redirect(SameOriginReferer::or($request, $request->session()->previousUrl() ?? route('home')))
            ->with('status', __('The admin bar is hidden. Bring it back from "Show the admin bar" in your settings.'));
    }

    public function show(Request $request): RedirectResponse
    {
        $this->authorizeViewer();
        $this->viewer()->setClassicAdminBar(ClassicAdminBar::Shown);

        return redirect(SameOriginReferer::or($request, $request->session()->previousUrl() ?? route('member.config')))
            ->with('status', __('The admin bar is shown again.'));
    }

    private function authorizeViewer(): void
    {
        abort_unless($this->viewer()->canAccessPanel(Filament::getPanel('admin')), 403);
    }
}
