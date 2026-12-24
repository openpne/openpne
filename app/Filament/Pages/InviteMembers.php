<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Admin\Settings\Screens\RegistrationSettings;
use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\Auth\Actions\IssueRegistrationToken;
use App\Features\Auth\Actions\IssueResult;
use App\Features\Auth\Actions\RevokeRegistrationLink;
use App\Features\Auth\MemberCapacity;
use App\Features\Auth\RegistrationMode;
use App\Features\Auth\RegistrationTokenSource;
use App\Filament\Support\PanelActor;
use App\Filament\Support\ScreenLink;
use App\Filament\Widgets\InviteLinksWidget;
use App\Models\InviteLink;
use App\Models\Member;
use App\Models\RegistrationToken;
use App\Rules\NewEmailAddress;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Concerns\HasUnsavedDataChangesAlert;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Filament\Widgets\Widget;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Livewire\Attributes\On;

/**
 * OpenPNE 3 pc_backend member/invite.
 *
 * @property-read Schema $form
 */
class InviteMembers extends Page implements HasTable
{
    use HasUnsavedDataChangesAlert;
    use InteractsWithTable;

    protected static ?int $navigationSort = 2;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return RegistrationMode::current()->allowsAdminInvite();
    }

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedEnvelope;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Members');
    }

    public static function getNavigationLabel(): string
    {
        return __('Member invites');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Member invites');
    }

    protected function getHeaderActions(): array
    {
        return [ScreenLink::to(RegistrationSettings::class)];
    }

    /** Shown only while a member's invite link works. @return list<class-string<Widget>> */
    protected function getFooterWidgets(): array
    {
        return RegistrationMode::current()->allowsMemberInvite() && InviteLink::open()->exists() ? [InviteLinksWidget::class] : [];
    }

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->description(__('Enter one email address per line. Each receives a registration link.'))
                    ->schema([
                        Textarea::make('emails')
                            ->label(__('Email addresses'))
                            ->rows(6)
                            ->required(),
                    ]),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        // The list stays when the form gives way: revoking a link is one way to free a seat.
        if (app(MemberCapacity::class)->isFull()) {
            return $schema->components([
                Section::make()->schema([
                    Text::make(__('The site is at its member capacity, so no one can be invited.')),
                    Text::make(__('To invite someone, remove a member, revoke a pending link below or raise the member capacity.')),
                ]),
                EmbeddedTable::make(),
            ]);
        }

        return $schema->components([$this->getFormContentComponent(), EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        $ttl = (int) config('openpne.registration.token_ttl_minutes');

        return $table
            ->query(RevokeRegistrationLink::revocable()->with('inviter'))
            ->heading(__('Pending registration links'))
            ->description(__('Invitations and sign-up requests whose link has not been used yet. Each link works until it is used, expires or is revoked.'))
            ->columns([
                TextColumn::make('email')->label(__('Email address')),
                TextColumn::make('source')->label(__('Type'))->badge()->color('gray')
                    ->formatStateUsing(fn (RegistrationTokenSource $state): string => $state->label()),
                TextColumn::make('inviter.name')->label(__('Invited by'))->placeholder('—'),
                TextColumn::make('created_at')->label(__('Issued at'))->dateTime()
                    ->description(fn (RegistrationToken $record, TextColumn $column): string => __('Expires :time', [
                        'time' => $record->created_at?->copy()->addMinutes($ttl)->setTimezone($column->getTimezone())
                            ->format($table->getDefaultDateTimeDisplayFormat()) ?? '',
                    ])),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                Action::make('revoke')
                    ->label(__('Revoke link'))
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(__('Revoke this link?'))
                    ->modalDescription(fn (RegistrationToken $record): string => $this->revokeDescription($record))
                    ->modalSubmitActionLabel(__('Revoke link'))
                    ->action(fn (RegistrationToken $record) => $this->revokeOne((int) $record->getKey())),
            ])
            ->toolbarActions([BulkActionGroup::make([
                BulkAction::make('revokeSelected')
                    ->label(__('Revoke selected links'))
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(__('Revoke the selected links?'))
                    ->modalDescription(__('The selected links stop working, as does a link reissued on the same row since this list was shown, unless it became an administrator role invite. The people they were sent to are not told.'))
                    ->modalSubmitActionLabel(__('Revoke selected links'))
                    // The ids the admin ticked, not the rows Filament still finds: one that left the list
                    // meanwhile must count as not revoked rather than vanish from the tally.
                    ->action(fn () => $this->revokeMany(array_map(intval(...), array_values($this->selectedTableRecords))))
                    ->deselectRecordsAfterCompletion(),
            ])])
            ->selectCurrentPageOnly()
            ->trackDeselectedRecords(false)
            ->emptyStateHeading(__('No pending links'));
    }

    private function revokeDescription(RegistrationToken $record): string
    {
        $text = __(':email can no longer register with this link, nor with one reissued on this row since this list was shown. They are not told.', ['email' => $record->email]);
        if ($record->source === RegistrationTokenSource::MemberInvite) {
            $text .= ' '.__('If you invite the address again yourself, registering will not make them a %friend% of the member who invited them.');
        }

        return $text;
    }

    private function revokeOne(int $id): void
    {
        if (app(RevokeRegistrationLink::class)($id, PanelActor::current())) {
            app(RecordAdminOperation::class)(AdminOperationType::InvitationsRevoked, PanelActor::current(), details: ['count' => 1]);
            $this->seatFreed();
            Notification::make()->success()->title(__('The link was revoked'))->send();

            return;
        }

        Notification::make()->warning()
            ->title(__('The link could not be revoked'))
            ->body(__('It was used, expired or changed meanwhile. Refresh the list and try again.'))
            ->send();
    }

    /** @param  list<int>  $ids */
    private function revokeMany(array $ids): void
    {
        $revoke = app(RevokeRegistrationLink::class);
        $actor = PanelActor::current();
        $revoked = 0;
        foreach ($ids as $id) {
            $revoked += $revoke($id, $actor) ? 1 : 0;
        }
        $missed = count($ids) - $revoked;
        if ($revoked > 0) {
            app(RecordAdminOperation::class)(AdminOperationType::InvitationsRevoked, $actor, details: ['count' => $revoked]);
            $this->seatFreed();
        }

        Notification::make()->{$missed > 0 ? 'warning' : 'success'}()
            ->title($revoked > 0 ? __('Links revoked') : __('The links could not be revoked'))
            ->body($missed > 0
                ? __(':revoked revoked, :missed not revoked: used, expired or changed meanwhile.', ['revoked' => $revoked, 'missed' => $missed])
                : __(':revoked revoked.', ['revoked' => $revoked]))
            ->send();
    }

    /** The content schema was built before the action ran, so a page at capacity would keep hiding the form until the next request. */
    #[On(InviteLinksWidget::STOPPED)]
    public function seatFreed(): void
    {
        unset($this->cachedSchemas['content']);
    }

    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('send')
            ->footer([
                Actions::make([
                    Action::make('send')
                        ->label(__('Send invitations'))
                        ->submit('send')
                        ->keyBindings(['mod+s']),
                ]),
            ]);
    }

    public function send(IssueRegistrationToken $issue): void
    {
        // The nav already hides the page outside allowsAdminInvite, but re-check: the mode may have
        // changed since the form was opened, and a missing row must fail closed.
        abort_unless(RegistrationMode::current()->allowsAdminInvite(), 403);

        [$valid, $invalid] = $this->partitionAddresses((string) ($this->form->getState()['emails'] ?? ''));

        $sent = 0;
        $skipped = 0;
        $unseated = 0;
        foreach ($valid as $email) {
            match ($issue($email, RegistrationTokenSource::AdminInvite)) {
                IssueResult::Issued => $sent++,
                IssueResult::AlreadyMember => $skipped++,
                IssueResult::CapacityFull => $unseated++,
            };
        }

        if ($sent > 0) {
            app(RecordAdminOperation::class)(AdminOperationType::InvitationsSent, PanelActor::current(), details: ['count' => $sent]);
        }

        $body = __(':sent sent, :skipped already registered, :invalid invalid.', [
            'sent' => $sent,
            'skipped' => $skipped,
            'invalid' => count($invalid),
        ]);
        if ($unseated > 0) {
            $body .= ' '.($unseated === 1
                ? __('1 not sent: the site reached the member capacity.')
                : __(':count not sent: the site reached the member capacity.', ['count' => $unseated]));
        }

        Notification::make()
            ->{$unseated > 0 ? 'warning' : 'success'}()
            ->title(__('Invitations processed'))
            ->body($body)
            ->send();

        $this->form->fill();
        $this->rememberData();
    }

    /**
     * Split the textarea into unique lowercased valid addresses and the invalid lines.
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function partitionAddresses(string $input): array
    {
        $valid = [];
        $invalid = [];

        foreach (preg_split('/\r\n|\r|\n/', $input) ?: [] as $line) {
            $line = Str::trim($line);
            if ($line === '') {
                continue;
            }
            if (Validator::make(['email' => $line], ['email' => NewEmailAddress::rules()])->fails()) {
                $invalid[$line] = true;

                continue;
            }
            $valid[Str::lower($line)] = true; // dedupe case-insensitively
        }

        return [array_keys($valid), array_keys($invalid)];
    }
}
