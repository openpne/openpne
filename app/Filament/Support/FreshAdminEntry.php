<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Auth\AdminEntry;
use App\Features\Auth\AdminEntryController;
use App\Http\Middleware\EnsureAdministrator;
use App\Models\Member;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Livewire\Component;

/** See docs/internals/administrators.md, "The panel's entry". */
final class FreshAdminEntry
{
    /**
     * Call from the action's mount and again from its run, since a modal can stay open past the window.
     * A stale proof cancels the action, changing nothing, and moves the window to the entry.
     */
    public static function require(Action $action, Component $livewire): void
    {
        $actor = Filament::auth()->user();
        if ($actor instanceof Member && AdminEntry::provenRecently(app('session.store'), $actor)) {
            return;
        }

        EnsureAdministrator::returnTo(app('session.store')->previousUrl());
        Notification::make()
            ->title(__('This action asks you to confirm it is you first. Once you have, choose it again.'))
            ->warning()
            ->send();
        $livewire->redirect(route('member.admin_entry', [AdminEntryController::AGAIN => 1]));

        $action->cancel();
    }
}
