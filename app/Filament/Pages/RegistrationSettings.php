<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Features\AdminOperations\SettingsSnapshot;
use App\Filament\Support\PanelActor;
use App\Filament\Support\ScreenLink;
use App\Services\SnsSettingService;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Concerns\HasUnsavedDataChangesAlert;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;

/**
 * While no `sns_settings` row exists a setting resolves to its fail-closed default (registration
 * invite-only, CAPTCHA on).
 *
 * @property-read Schema $form
 */
class RegistrationSettings extends Page
{
    use HasUnsavedDataChangesAlert;

    protected static ?int $navigationSort = 2;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedLockClosed;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Registration settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Registration settings');
    }

    protected function getHeaderActions(): array
    {
        return [ScreenLink::to(InviteMembers::class)];
    }

    public function mount(): void
    {
        $this->form->fill($this->currentValues());
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([$this->buildSection()])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([$this->getFormContentComponent()]);
    }

    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('save')
            ->footer([
                Actions::make([
                    Action::make('save')
                        ->label(__('Save'))
                        ->submit('save')
                        ->keyBindings(['mod+s']),
                ]),
            ]);
    }

    public function save(): void
    {
        $data = $this->form->getState();
        $before = SettingsSnapshot::ofSettings(SnsSettingKey::inGroup(SettingGroup::Auth));

        // A registration share-locks the mode row while holding the capacity gap, which the first save's inserts can deadlock with.
        DB::transaction(function () use ($data): void {
            foreach (SnsSettingKey::inGroup(SettingGroup::Auth) as $key) {
                DB::table('sns_settings')->upsert([['key' => $key->value, 'value' => $key->encode($key->coerce($data[$key->value] ?? $key->default()))]], ['key'], ['value']);
            }
        }, attempts: 3);

        app(SnsSettingService::class)->clearCache();

        $before->record(self::class, PanelActor::current());

        Notification::make()
            ->success()
            ->title(__('Saved'))
            ->send();

        $this->form->fill($this->currentValues());
        $this->rememberData();
    }

    /**
     * @return array<string, mixed>
     */
    private function currentValues(): array
    {
        $values = [];
        foreach (SnsSettingKey::inGroup(SettingGroup::Auth) as $key) {
            $values[$key->value] = app(SnsSettingService::class)->get($key);
        }

        return $values;
    }

    private function buildSection(): Section
    {
        return Section::make()
            ->schema([
                Radio::make(SnsSettingKey::RegistrationMode->value)
                    ->label(SnsSettingKey::RegistrationMode->label())
                    ->options([
                        'open' => __('Anyone can register'),
                        'invite' => __('Invite only'),
                        'admin_only' => __('Admin invite only'),
                        'closed' => __('Registration closed'),
                    ])
                    ->descriptions([
                        'open' => __('Anyone may sign up at the registration page; members can also send invitations.'),
                        'invite' => __('The registration page is closed; only people a member or an administrator invites can register.'),
                        'admin_only' => __('Only people an admin invites can register; members cannot send invitations.'),
                        'closed' => __('Registration is suspended; even already-issued invitations cannot be completed, except those to become an administrator.'),
                    ])
                    ->required(),
                Toggle::make(SnsSettingKey::CaptchaEnabled->value)
                    ->label(SnsSettingKey::CaptchaEnabled->label())
                    ->helperText(__('Puts a bot challenge on the registration form, and on login after repeated failures.')),
            ]);
    }
}
