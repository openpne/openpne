<?php

namespace App\Filament\Resources\Members\Tables;

use App\Features\AdminOperations\AdminOperationText;
use App\Features\Member\Actions\AdministratorMfaResult;
use App\Features\Member\Actions\AdministratorRoleHeld;
use App\Features\Member\Actions\AdministratorRoleResult;
use App\Features\Member\Actions\AllowMemberLogin;
use App\Features\Member\Actions\DisableMemberMfaByAdministrator;
use App\Features\Member\Actions\GrantAdministrator;
use App\Features\Member\Actions\RejectMemberLogin;
use App\Features\Member\Actions\RevokeAdministrator;
use App\Features\Member\Actions\WithdrawMember;
use App\Features\Member\Export\MemberCsv;
use App\Features\Member\ListedSecondFactor;
use App\Filament\Resources\Members\MemberResource;
use App\Filament\Support\CollatedSearch;
use App\Filament\Support\FreshAdminEntry;
use App\Filament\Support\IdSearch;
use App\Filament\Support\PanelActor;
use App\Models\Member;
use App\Support\Database\SearchCollation;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;
use Livewire\Component;

class MembersTable
{
    /** Set from a link only (MemberResource::urlFor()), so its field is hidden and its indicator is what shows and clears it. */
    public const MEMBER_FILTER = 'member';

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withExists('passkeys')->with('inviter'))
            ->columns([
                TextColumn::make('id')
                    ->label('ID')
                    ->searchable(query: IdSearch::exact())
                    ->sortable(),

                TextColumn::make('name')
                    ->toggleable()
                    ->label(__('Name'))
                    ->searchable(query: CollatedSearch::on('name'))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => SearchCollation::orderBy($query, 'name', $direction)),

                TextColumn::make('email')
                    ->toggleable()
                    ->label(__('Email'))
                    ->default('-')
                    ->searchable(query: CollatedSearch::on('email')),

                IconColumn::make('administrator')
                    ->toggleable()
                    ->label(__('Administrator'))
                    ->boolean()
                    ->getStateUsing(fn (Member $record): bool => $record->isAdministrator()),

                IconColumn::make('is_login_rejected')
                    ->toggleable()
                    ->label(__('Login rejected'))
                    ->boolean()
                    ->sortable(),

                IconColumn::make('two_factor')
                    ->toggleable()
                    ->label(__('Two-factor authentication'))
                    ->boolean()
                    ->getStateUsing(fn (Member $record): bool => ListedSecondFactor::held($record)),

                TextColumn::make('created_at')
                    ->toggleable()
                    ->label(__('Created At'))
                    ->dateTime()
                    ->sortable(),

                TextColumn::make('last_login_at')
                    ->toggleable()
                    ->label(__('Last login'))
                    ->dateTime()
                    ->placeholder('-')
                    ->sortable(),

                TextColumn::make('inviter_id')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->label(__('Invited by'))
                    ->formatStateUsing(fn (Member $record): string => AdminOperationText::member($record->inviter, (int) $record->inviter_id))
                    ->placeholder('-'),
            ])
            ->filters([
                Filter::make(self::MEMBER_FILTER)
                    ->schema([Hidden::make('id')])
                    ->query(fn (Builder $query, array $data): Builder => self::filteredId($data) === null
                        ? $query
                        : IdSearch::exact()($query, self::filteredId($data)))
                    ->indicateUsing(fn (array $data): ?string => self::filteredId($data) === null ? null : 'ID: '.self::filteredId($data)),
                TernaryFilter::make('administrator')
                    ->label(__('Administrator'))
                    ->nullable()
                    ->attribute('admin_granted_at'),
                TernaryFilter::make('is_login_rejected')
                    ->label(__('Login rejected')),
            ])
            ->recordActions([
                self::grantAdministratorAction(),
                self::revokeAdministratorAction(),
                self::banAction(),
                self::unbanAction(),
                self::disableMfaAction(),
                // The truthy return is required because DeleteAction reports failure on a falsy using() result.
                DeleteAction::make()
                    ->label(__('Withdraw this member'))
                    ->hidden(fn (Member $record): bool => ! MemberResource::canDelete($record))
                    ->failureNotificationTitle(__('An administrator cannot be withdrawn'))
                    ->using(function (Member $record): bool {
                        try {
                            app(WithdrawMember::class)($record, PanelActor::current());
                        } catch (AdministratorRoleHeld) {
                            return false; // granted since the row was drawn
                        }

                        return true;
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([self::exportSelectedAction()]),
            ])
            ->selectCurrentPageOnly()
            ->maxSelectableRecords(MemberCsv::MAX_SELECTED)
            ->trackDeselectedRecords(false)
            ->defaultSort('id', 'desc');
    }

    /** @param  array<string, mixed>  $data  as the URL had it */
    private static function filteredId(array $data): ?string
    {
        $id = $data['id'] ?? null;

        return is_scalar($id) && ! blank($id) ? (string) $id : null;
    }

    public static function exportAction(): Action
    {
        return Action::make('export')
            ->label(__('Export as CSV'))
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->color('gray')
            ->modalHeading(__('Export members as CSV'))
            ->modalDescription(__('Each member with their email address and every profile item, including items they show to no one. The search and filters of the list do not apply.'))
            ->modalContent(fn () => view('filament.members.export-form'))
            ->modalSubmitAction(false)
            ->formWrapper(false)
            ->mountUsing(fn (Action $action, Component $livewire) => FreshAdminEntry::require($action, $livewire));
    }

    private static function exportSelectedAction(): BulkAction
    {
        return BulkAction::make('exportSelected')
            ->label(__('Export selected members as CSV'))
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->modalHeading(__('Export the selected members as CSV'))
            ->modalDescription(__('Each member with their email address and every profile item, including items they show to no one.'))
            ->modalContent(fn (BulkAction $action) => view('filament.members.export-form', [
                'ids' => $action->getSelectedRecordsQuery()->reorder()->orderBy('members.id')->pluck('members.id')->implode(','),
            ]))
            ->modalSubmitAction(false)
            ->formWrapper(false)
            ->mountUsing(fn (BulkAction $action, Component $livewire) => FreshAdminEntry::require($action, $livewire));
    }

    /** Called outside any transaction, which the action's own retry needs (docs/internals/administrators.md, "Locks"). */
    private static function grantAdministratorAction(): Action
    {
        return Action::make('grantAdministrator')
            ->label(__('Make administrator'))
            ->icon(Heroicon::OutlinedShieldCheck)
            ->requiresConfirmation()
            ->modalDescription(fn (Member $record): string => __(':name will be able to open this admin panel with their member account.', ['name' => (string) $record->name]))
            ->visible(fn (Member $record): bool => ! $record->isAdministrator() && ! $record->isAiAccount() && ! $record->is_login_rejected)
            ->mountUsing(fn (Action $action, Component $livewire) => FreshAdminEntry::require($action, $livewire))
            ->before(fn (Action $action, Component $livewire) => FreshAdminEntry::require($action, $livewire))
            ->action(fn (Member $record) => self::notifyRole(app(GrantAdministrator::class)($record, PanelActor::current())));
    }

    private static function revokeAdministratorAction(): Action
    {
        return Action::make('revokeAdministrator')
            ->label(__('Remove administrator role'))
            ->icon(Heroicon::OutlinedShieldExclamation)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(fn (Member $record): string => __(':name will no longer be able to open this admin panel. Their member account stays as it is.', ['name' => (string) $record->name]))
            ->visible(fn (Member $record): bool => $record->isAdministrator() && (int) $record->getKey() !== (int) PanelActor::current()->getKey())
            ->action(fn (Member $record) => self::notifyRole(app(RevokeAdministrator::class)($record, PanelActor::current())));
    }

    private static function notifyRole(AdministratorRoleResult $result): void
    {
        $title = match ($result) {
            AdministratorRoleResult::Granted, AdministratorRoleResult::AlreadyAdministrator => __('The member is now an administrator'),
            AdministratorRoleResult::Revoked, AdministratorRoleResult::NotAdministrator => __('The member is no longer an administrator'),
            AdministratorRoleResult::MemberGone => __('The member no longer exists'),
            AdministratorRoleResult::AiAccount => __('An AI account cannot be an administrator'),
            AdministratorRoleResult::Withdrawing => __('The member is being withdrawn'),
            AdministratorRoleResult::LoginRejected => __('A member whose login is rejected cannot be an administrator'),
            AdministratorRoleResult::LastAdministrator => __('The last administrator cannot lose the role'),
            AdministratorRoleResult::OwnRole => __('You cannot remove your own administrator role'),
            AdministratorRoleResult::ActorNotAdministrator => __('You are no longer an administrator'),
        };

        $notification = Notification::make()->title($title);
        ($result->succeeded() ? $notification->success() : $notification->danger())->send();
    }

    /** The administrator signed in to the panel, whom the panel's gate has already let in. */

    /** Freeze a member's login (is_login_rejected). Never offered for the primary member. */
    private static function banAction(): Action
    {
        return Action::make('ban')
            ->label(__('Reject login'))
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->requiresConfirmation()
            ->visible(fn (Member $record): bool => ! $record->is_login_rejected && MemberResource::canDelete($record))
            // Defense-in-depth: visible() only hides the action; a forged mount must not be able to
            // freeze the primary member's login.
            ->before(function (Action $action, Member $record): void {
                if (! MemberResource::canDelete($record)) {
                    $action->halt();
                }
            })
            ->action(function (Member $record): void {
                try {
                    app(RejectMemberLogin::class)($record, PanelActor::current());
                } catch (AdministratorRoleHeld) {
                    Notification::make()
                        ->title(__('An administrator cannot have login rejected'))
                        ->danger()
                        ->send();

                    return;
                }
                Notification::make()
                    ->title(__('The member can no longer log in'))
                    ->success()
                    ->send();
            });
    }

    private static function unbanAction(): Action
    {
        return Action::make('unban')
            ->label(__('Allow login'))
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->requiresConfirmation()
            ->visible(fn (Member $record): bool => (bool) $record->is_login_rejected)
            ->action(function (Member $record): void {
                app(AllowMemberLogin::class)($record, PanelActor::current());
                Notification::make()
                    ->title(__('The member can log in again'))
                    ->success()
                    ->send();
            });
    }

    private static function disableMfaAction(): Action
    {
        return Action::make('disableMfa')
            ->label(__('Remove two-factor authentication'))
            ->icon(Heroicon::OutlinedLockOpen)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('Remove two-factor authentication'))
            ->modalDescription(fn (Member $record): HtmlString => self::disableMfaDescription($record))
            ->modalSubmitActionLabel(__('Remove two-factor authentication'))
            ->visible(fn (Member $record): bool => ListedSecondFactor::held($record) && (int) $record->getKey() !== (int) PanelActor::current()->getKey())
            ->mountUsing(fn (Action $action, Component $livewire) => FreshAdminEntry::require($action, $livewire))
            ->before(fn (Action $action, Component $livewire) => FreshAdminEntry::require($action, $livewire))
            ->action(function (Member $record): void {
                $result = app(DisableMemberMfaByAdministrator::class)($record, PanelActor::current());

                $notification = Notification::make()->title(match ($result) {
                    AdministratorMfaResult::Disabled => __("The member's two-factor authentication was removed"),
                    AdministratorMfaResult::NothingHeld => __('Two-factor authentication is no longer active for this member'),
                    AdministratorMfaResult::OwnFactors => __('You cannot remove your own two-factor authentication here'),
                    AdministratorMfaResult::ActorNotAdministrator => __('You are no longer an administrator'),
                });
                ($result === AdministratorMfaResult::Disabled ? $notification->success() : $notification->warning())->send();
            });
    }

    private static function disableMfaDescription(Member $record): HtmlString
    {
        return new HtmlString(implode('<br>', array_map(e(...), [
            __("Confirm that the request comes from :name before you remove it. This removes the member's two-factor authentication entirely, recovery codes included, and the member then signs in with their password alone.", ['name' => (string) $record->name]),
            __('Anyone signed in as the member is signed out.'),
            filled($record->email)
                ? __('The member is told by email.')
                : __('The member has no email address, so no email tells them.'),
        ])));
    }
}
