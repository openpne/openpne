<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Admin\Settings\Screens\DiarySettings;
use App\Admin\Settings\Screens\TimelineSettings;
use App\Features\AdminOperations\SettingsSnapshot;
use App\Filament\Resources\SiteReactions\SiteReactionResource;
use App\Filament\Support\PanelActor;
use App\Filament\Support\ScreenLink;
use App\Services\SnsSettingService;
use App\Support\Feature;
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
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;

/**
 * A key resolves to enabled while no `sns_settings` row exists, so an install that never opened this
 * page runs every unit but those a new site starts without (docs/internals/feature-toggles.md, "Storage").
 *
 * @property-read Schema $form
 */
class FeatureSettings extends Page
{
    use HasUnsavedDataChangesAlert;

    protected static ?int $navigationSort = 12;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedPuzzlePiece;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Feature settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Feature settings');
    }

    public function getSubheading(): ?string
    {
        return __('Switch each feature of the site on or off. A feature with a settings page of its own links to it from its switch.');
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
        // A page opened before the site was updated holds no switch for a unit added since, which getState() reads as off.
        $shown = array_filter($this->keys(), fn (SnsSettingKey $key): bool => array_key_exists($key->value, $this->data ?? []));
        $data = $this->form->getState();
        $before = SettingsSnapshot::ofSettings($this->keys());

        DB::transaction(function () use ($data, $shown): void {
            foreach ($shown as $key) {
                DB::table('sns_settings')->upsert([['key' => $key->value, 'value' => $key->encode($key->coerce($data[$key->value] ?? $key->default()))]], ['key'], ['value']);
            }
        });

        // Only the settings cache: the navigation and gadget row caches never embed feature state,
        // so a switched unit takes effect without clearing them.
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
        foreach ($this->keys() as $key) {
            $values[$key->value] = app(SnsSettingService::class)->get($key);
        }

        return $values;
    }

    /** @return list<SnsSettingKey> */
    private function keys(): array
    {
        return array_map(static fn (Feature $feature): SnsSettingKey => $feature->settingKey(), Feature::cases());
    }

    private function buildSection(): Section
    {
        $parents = [];
        foreach (Feature::cases() as $feature) {
            if (($parent = $feature->parent()) !== null) {
                $parents[$parent->value] = true;
            }
        }

        $fields = [];
        foreach (Feature::cases() as $feature) {
            $toggle = Toggle::make($feature->settingKey()->value)
                ->label($feature->label());

            if (($screen = self::settingsScreen($feature)) !== null) {
                $toggle->hintAction(ScreenLink::to($screen));
            }

            if (isset($parents[$feature->value])) {
                $toggle->live();
            }

            // disabled() skips dehydration by default, which would make save-all overwrite the child's
            // stored value with the enabled default, so dehydrated() keeps it in the state.
            if (($parent = $feature->parent()) !== null) {
                $toggle
                    ->disabled(fn (Get $get): bool => ! $get($parent->settingKey()->value))
                    ->dehydrated()
                    ->helperText(__('Part of :parent. This switch has no effect while :parent is off.', ['parent' => $parent->label()]));
            }

            if ($feature === Feature::Block) {
                $toggle->helperText(__('Switching it off stops new blocks. Blocks already made stay in effect, and members can still lift their own.'));
            }

            if ($feature === Feature::UploadFile) {
                $toggle->helperText(__('Off until switched on. Switching it off hides the Files page; URLs already pasted into posts keep working.'));
            }

            if ($feature === Feature::Stickers) {
                $toggle->helperText(__('Switching it off takes stickers away from the message box. Stickers already sent stay as they are.'));
            }

            if ($feature === Feature::Polls) {
                $toggle->helperText(__('Switching it off hides the polls in posts as well. They come back with their votes when it is switched on again.'));
            }

            $fields[] = $toggle;
        }

        return Section::make()
            ->description(__('A switched-off feature answers 404 and disappears from navigation and feeds. Nothing is deleted: switching it back on restores the feature as it was.'))
            ->schema($fields);
    }

    /** @return class-string|null */
    private static function settingsScreen(Feature $feature): ?string
    {
        return match ($feature) {
            Feature::Diary => DiarySettings::class,
            Feature::Timeline => TimelineSettings::class,
            Feature::Group => GroupSettings::class,
            Feature::Reactions => SiteReactionResource::class,
            Feature::Stickers => StickerSettings::class,
            default => null,
        };
    }
}
