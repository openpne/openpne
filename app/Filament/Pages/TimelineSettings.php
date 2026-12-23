<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Features\AdminOperations\SettingsSnapshot;
use App\Filament\Support\PanelActor;
use App\Services\SnsSettingService;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use BackedEnum;
use Filament\Actions\Action;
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
 * Edit the timeline policy settings (whether members may make a post web-public, whether they may post
 * at all, and which records the site announces on the timeline).
 * `sns_settings` is authoritative; every field is stored verbatim on save and resolves to its
 * fail-closed default (web-public off) while no row exists.
 *
 * @property-read Schema $form
 */
class TimelineSettings extends Page
{
    use HasUnsavedDataChangesAlert;

    protected static ?int $navigationSort = 13;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedQueueList;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('%Activity% settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('%Activity% settings');
    }

    public function mount(): void
    {
        $this->form->fill($this->currentValues());
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([$this->buildSection(), $this->buildAnnouncementSection()])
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
        $before = SettingsSnapshot::ofSettings(SnsSettingKey::inGroup(SettingGroup::Timeline));

        DB::transaction(function () use ($data): void {
            foreach (SnsSettingKey::inGroup(SettingGroup::Timeline) as $key) {
                DB::table('sns_settings')->upsert([['key' => $key->value, 'value' => $key->encode($key->coerce($data[$key->value] ?? $key->default()))]], ['key'], ['value']);
            }
        });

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
        foreach (SnsSettingKey::inGroup(SettingGroup::Timeline) as $key) {
            $values[$key->value] = app(SnsSettingService::class)->get($key);
        }

        return $values;
    }

    private function buildSection(): Section
    {
        return Section::make()
            ->schema([
                Toggle::make(SnsSettingKey::TimelineAllowWebPublic->value)
                    ->label(SnsSettingKey::TimelineAllowWebPublic->label()),
                Toggle::make(SnsSettingKey::TimelinePostingEnabled->value)
                    ->label(SnsSettingKey::TimelinePostingEnabled->label())
                    ->helperText(__('While off, members cannot post or reply; what is already posted stays.')),
            ]);
    }

    private function buildAnnouncementSection(): Section
    {
        $announce = static fn (SnsSettingKey $key): Toggle => Toggle::make($key->value)
            ->label($key->label());

        return Section::make(__('Automatic posts'))
            ->description(__('Each new one becomes a line on the %activity%, posted as its author: a %diary% to its own audience (one open to the web goes to all members while the %activity% cannot be open to the web), a %topic% or event to every member when anyone may read its %community%, and not at all for a members-only %community%. Nothing is posted while the %activity% feature is off.'))
            ->schema([$announce(SnsSettingKey::DiaryAutoTimelinePost), $announce(SnsSettingKey::GroupAutoTimelinePost)]);
    }
}
