<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\Auth\Actions\StopInviteLink;
use App\Filament\Pages\InviteMembers;
use App\Filament\Support\PanelActor;
use App\Models\InviteLink;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/** Whether the invite page shows it is InviteMembers::getFooterWidgets(): a canView() turning false would answer the action that stopped the last link with a 403. */
class InviteLinksWidget extends TableWidget
{
    protected static bool $isDiscovered = false;

    protected int|string|array $columnSpan = 'full';

    public const STOPPED = 'invite-link-stopped';

    public function table(Table $table): Table
    {
        return $table
            ->query(InviteLink::open()->with('member'))
            ->heading(__('Invite links'))
            ->description(__('Invite links members have made that still work.'))
            ->columns([
                TextColumn::make('member.name')->label(__('Made by')),
                TextColumn::make('uses')->label(__('Registered'))
                    ->formatStateUsing(fn (InviteLink $record): string => $record->uses.' / '.($record->max_uses ?? __('No limit'))),
                TextColumn::make('created_at')->label(__('Issued at'))->dateTime(),
                TextColumn::make('expires_at')->label(__('Expires at'))->dateTime(),
            ])
            ->defaultSort('id', 'desc')
            ->recordActions([
                Action::make('stop')
                    ->label(__('Stop link'))
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(__('Stop this invite link?'))
                    ->modalDescription(__('No one can register with it any more, including people who have already been mailed.'))
                    ->modalSubmitActionLabel(__('Stop link'))
                    ->action(fn (InviteLink $record) => $this->stop($record)),
            ])
            ->emptyStateHeading(__('No invite links'));
    }

    private function stop(InviteLink $link): void
    {
        $actor = PanelActor::current();
        if (! app(StopInviteLink::class)($link, $actor)) {
            Notification::make()->warning()->title(__('The link had already been stopped'))->send();

            return;
        }

        app(RecordAdminOperation::class)(AdminOperationType::InviteLinkStopped, $actor, (int) $link->member_id);
        $this->dispatch(self::STOPPED)->to(InviteMembers::class);
        Notification::make()->success()->title(__('The invite link was stopped.'))->send();
    }
}
