<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Support\PanelOperationRecorder;
use Filament\Resources\Pages\EditRecord;

/** The base of every edit page, so that a save that changes nothing is not recorded as a change. */
abstract class EditPage extends EditRecord
{
    public function save(bool $shouldRedirect = true, bool $shouldSendSavedNotification = true): void
    {
        app(PanelOperationRecorder::class)->editing($this->getRecord());

        parent::save($shouldRedirect, $shouldSendSavedNotification);
    }
}
