<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Features\AdminOperations\SettingsSnapshot;
use App\Filament\Support\PanelActor;
use App\Filament\Support\ScreenLink;
use App\Services\SnsSettingService;
use App\Support\OperatorContent;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use App\Support\SurfaceResolver;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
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
 * Edits the operator HTML the Modern root view prints raw (docs/internals/security.md, "Administrator content").
 *
 * @property-read Schema $form
 */
class HtmlInsertionSettings extends Page
{
    use HasUnsavedDataChangesAlert;

    protected static ?int $navigationSort = 9;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return parent::canAccess() && OperatorContent::rawHtml() && SurfaceResolver::modernAvailable();
    }

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedCodeBracket;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('HTML insertion settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('HTML insertion settings');
    }

    public function getSubheading(): ?string
    {
        return SurfaceResolver::coexists()
            ? __('Printed as written on every Modern screen outside the admin panel, which every phone visitor gets, the login screen included. A screen loads it once when opened and keeps it while the visitor moves on, so a script does not run again and a change shows only after a reload. The Classic screens take theirs from Custom CSS & HTML, which runs on every page.')
            : __('Printed as written on every screen outside the admin panel, the login screen included. A screen loads it once when opened and keeps it while the visitor moves on, so a script does not run again and a change shows only after a reload.');
    }

    protected function getHeaderActions(): array
    {
        return [ScreenLink::to(DesignSettings::class)];
    }

    public function mount(): void
    {
        $this->form->fill($this->currentValues());
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([Section::make()->schema(array_map($this->field(...), SnsSettingKey::inGroup(SettingGroup::ModernInsert)))])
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
        $before = SettingsSnapshot::ofSettings(SnsSettingKey::inGroup(SettingGroup::ModernInsert));

        DB::table('sns_settings')->upsert(
            array_map(
                fn (SnsSettingKey $key): array => ['key' => $key->value, 'value' => $key->encode($key->coerce($data[$key->value] ?? ''))],
                SnsSettingKey::inGroup(SettingGroup::ModernInsert),
            ),
            ['key'],
            ['value'],
        );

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
     * @return array<string, string>
     */
    private function currentValues(): array
    {
        $values = [];
        foreach (SnsSettingKey::inGroup(SettingGroup::ModernInsert) as $key) {
            $values[$key->value] = (string) app(SnsSettingService::class)->get($key);
        }

        return $values;
    }

    private function field(SnsSettingKey $key): Textarea
    {
        return Textarea::make($key->value)
            ->label($key->label())
            ->rows(8)
            // The no-arg factory makes Filament pass the closure through as a rule, not inject its arguments.
            ->rules([
                fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($key): void {
                    if (strlen((string) $value) > $key->maxBytes()) {
                        $fail(__('The :label value is too large.', ['label' => $key->label()]));
                    }
                },
            ]);
    }
}
