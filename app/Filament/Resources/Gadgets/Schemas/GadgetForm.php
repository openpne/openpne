<?php

namespace App\Filament\Resources\Gadgets\Schemas;

use App\Filament\Forms\Components\GadgetZonePicker;
use App\Filament\Resources\Gadgets\GadgetResource;
use App\Gadgets\GadgetConfigField;
use App\Gadgets\GadgetKindRegistry;
use App\Models\Gadget;
use App\Support\OperatorContent;
use App\Support\OperatorContentConversion;
use App\Support\OperatorLink;
use App\Support\SurfaceResolver;
use Closure;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

/**
 * Context and kind are fixed after creation: changing the kind would orphan its config. Config inputs
 * are prefixed `config_` and the Create/Edit pages persist them to gadget_configs.
 */
class GadgetForm
{
    public const CONFIG_PREFIX = 'config_';

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Select::make('context')
                    ->label(__('Gadget placement'))
                    ->helperText(__('Which page this gadget appears on.'))
                    ->options(GadgetResource::contextOptions())
                    // Pre-selected from the ?context= the list's Create button passes.
                    ->default(fn (): ?string => in_array($c = (string) request()->input('context'), array_keys(GadgetResource::contextOptions()), true) ? $c : null)
                    ->required()
                    ->live()
                    // Changing the placement invalidates the kind/zone choices (and their config).
                    ->afterStateUpdated(function (Set $set): void {
                        $set('name', null);
                        $set('zone', null);
                    })
                    ->rules(['in:'.implode(',', array_keys(GadgetResource::contextOptions()))])
                    ->disabled(fn (string $operation): bool => $operation === 'edit'),

                GadgetZonePicker::make('zone')
                    ->label(__('Zone'))
                    ->required()
                    ->rules([
                        fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                            if ($value !== null && $value !== ''
                                && ! array_key_exists((string) $value, GadgetResource::zoneOptions((string) $get('context')))) {
                                $fail(__('This zone is not available for the selected placement.'));
                            }
                        },
                    ]),

                Radio::make('name')
                    ->label(__('Gadget'))
                    ->options(function (Get $get, string $operation): array {
                        $options = GadgetResource::kindOptions((string) $get('context'));

                        return $operation === 'edit'
                            ? array_intersect_key($options, [(string) $get('name') => true])
                            : $options;
                    })
                    ->descriptions(function (Get $get, string $operation): array {
                        $descriptions = GadgetResource::kindDescriptions((string) $get('context'));

                        return $operation === 'edit'
                            ? array_intersect_key($descriptions, [(string) $get('name') => true])
                            : $descriptions;
                    })
                    ->required()
                    ->live()
                    // Kinds share field names but not their defaults (`row` is 3 for one and 5 for another).
                    ->afterStateUpdated(function (Get $get, Set $set, ?string $state): void {
                        foreach (GadgetKindRegistry::configDefaults((string) $state, (string) $get('context')) as $name => $default) {
                            $set(self::CONFIG_PREFIX.$name, $default);
                        }
                    })
                    // The options only filter the list; this rejects a kind not offered in the
                    // chosen context on save (so the renderer never sees an out-of-context kind).
                    ->rules([
                        fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                            if ($value !== null && $value !== ''
                                && ! array_key_exists((string) $value, GadgetResource::kindOptions((string) $get('context')))) {
                                $fail(__('This gadget is not available for the selected placement.'));
                            }
                        },
                    ])
                    ->disabled(fn (string $operation): bool => $operation === 'edit'),

                TextInput::make('sort_order')
                    ->label(__('Sort Order'))
                    ->numeric()
                    ->default(fn (string $operation): ?int => $operation === 'create'
                        ? (int) (Gadget::max('sort_order') ?? 0) + 10
                        : null)
                    ->nullable(),

                Section::make(__('Settings'))
                    ->visible(fn (Get $get): bool => self::selectedFields((string) $get('context'), (string) $get('name')) !== [])
                    ->components(self::configComponents()),
            ]);
    }

    /** One input per distinct config field across all kinds, each shown only for the selected kind. */
    private static function configComponents(): array
    {
        $components = [];
        foreach (self::superset() as $field) {
            $components[] = self::componentFor($field)
                ->visible(fn (Get $get): bool => in_array(
                    $field->name,
                    self::selectedFields((string) $get('context'), (string) $get('name')),
                    true,
                ));
        }

        if (! OperatorContent::rawHtml()) {
            $previous = self::CONFIG_PREFIX.OperatorContentConversion::GADGET_HTML;
            // Disabled, so it is never dehydrated and a save cannot write the HTML row.
            $components[] = Textarea::make($previous)
                ->label(__('Previous HTML'))
                ->helperText(__('HTML stored before this site used Markdown. It is not shown on the site.'))
                ->rows(4)
                ->disabled()
                ->visible(fn (Get $get): bool => (string) $get($previous) !== '' && in_array(
                    OperatorContentConversion::GADGET_MARKDOWN,
                    self::selectedFields((string) $get('context'), (string) $get('name')),
                    true,
                ));
        }

        return $components;
    }

    /**
     * The union of config field definitions across every kind/context, keyed by field name. A field
     * name has one form type everywhere it appears (e.g. `value` is always rich_textarea), so the
     * first wins; its label and choices are the selected kind's ({@see fieldFor()}).
     *
     * @return array<string, GadgetConfigField>
     */
    private static function superset(): array
    {
        $fields = [];
        foreach (GadgetKindRegistry::all() as $kind) {
            foreach ($kind->contexts() as $context) {
                foreach ($kind->configFields($context) as $field) {
                    $fields[$field->name] ??= $field;
                }
            }
        }

        return $fields;
    }

    /**
     * Config field names the selected (context, kind) defines.
     *
     * @return list<string>
     */
    private static function selectedFields(string $context, string $name): array
    {
        $kind = GadgetKindRegistry::find($name);
        if ($kind === null || $context === '') {
            return [];
        }

        return array_map(fn (GadgetConfigField $field): string => $field->name, $kind->configFields($context));
    }

    /** The selected kind's own definition of a field that several kinds have, or the shared one while none is selected. */
    private static function fieldFor(Get $get, GadgetConfigField $field): GadgetConfigField
    {
        $fields = GadgetKindRegistry::find((string) $get('name'))?->configFields((string) $get('context')) ?? [];

        return array_find($fields, fn (GadgetConfigField $one): bool => $one->name === $field->name) ?? $field;
    }

    private static function componentFor(GadgetConfigField $field): Field
    {
        $key = self::CONFIG_PREFIX.$field->name;

        $component = match ($field->formType) {
            'select' => Select::make($key)->options(fn (Get $get): array => self::fieldFor($get, $field)->choices)->selectablePlaceholder(false),
            'radio' => Radio::make($key)->options(fn (Get $get): array => self::fieldFor($get, $field)->choices),
            'rich_textarea' => Textarea::make($key)->rows(6),
            'markdown' => Textarea::make($key)->rows(6)->helperText(__('Markdown is available.')),
            'url' => TextInput::make($key)->rule(fn (): Closure => OperatorLink::rule()),
            default => TextInput::make($key),
        };

        // The value lands in gadget_configs.value, a TEXT column.
        if (! in_array($field->formType, ['select', 'radio'], true)) {
            $component->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($field): void {
                if (strlen((string) $value) > 65535) {
                    $fail(__('The :label value is too large.', ['label' => $field->caption[app()->getLocale()] ?? $field->caption['en'] ?? $field->name]));
                }
            });
        }

        $component->label(function (Get $get) use ($field): string {
            $caption = self::fieldFor($get, $field)->caption;

            return $caption[app()->getLocale()] ?? $caption['en'] ?? $field->name;
        });

        if (in_array($field->name, [OperatorContentConversion::GADGET_HTML, OperatorContentConversion::GADGET_MARKDOWN], true)) {
            $base = $field->formType === 'markdown' ? __('Markdown is available.') : null;
            $component->helperText(fn (Get $get): ?string => match (true) {
                ! SurfaceResolver::modernAvailable() => $base,
                $get('context') === 'home' && $get('name') === 'informationBox' => trim($base.' '.__('The Modern home shows a notice of its own, edited under Settings > Home & notice settings.')),
                $get('context') === 'login' && $get('name') === 'freeArea' => trim($base.' '.__('The Modern login screen shows a message of its own, edited under Settings > Login page settings.')),
                default => $base,
            });
        }

        if ($field->required) {
            $component->required();
        }

        return $component;
    }
}
