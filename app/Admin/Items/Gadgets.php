<?php

declare(strict_types=1);

namespace App\Admin\Items;

use App\Admin\ClassicAppearance;
use App\Gadgets\GadgetConfigField;
use App\Gadgets\GadgetKind;
use App\Gadgets\GadgetKindRegistry;
use App\Gadgets\GadgetLayout;
use App\Models\Gadget;
use App\Services\GadgetService;
use App\Support\GadgetConfigRow;
use App\Support\OperatorContent;
use App\Support\OperatorContentConversion;
use App\Support\OperatorLink;
use App\Support\SurfaceResolver;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The parts of the Classic pages. The page and the kind of a gadget are fixed once it is made, as another
 * kind would orphan its config; the form names a config value `config_` and its own name.
 *
 * @extends ItemsScreen<Gadget>
 */
final class Gadgets extends ItemsScreen
{
    use ClassicAppearance {
        note as private phoneNote;
    }

    private const string CONFIG = 'config_';

    protected const bool UNPLACED_LAST = true;

    protected static int $navigationSort = 2;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedSquares2x2;

    public static function getNavigationLabel(): string
    {
        return __('Gadgets');
    }

    public static function itemLabel(): string
    {
        return __('Gadget');
    }

    public static function model(): string
    {
        return Gadget::class;
    }

    public static function formPage(): string
    {
        return 'gadget-form';
    }

    public function note(): ?string
    {
        return $this->phoneNote() === null
            ? null
            : __('Gadgets appear only on the Classic screens: every phone visitor gets the Modern screens. The Modern home shows its own notice and the Modern login screen its own message, edited under Settings > Home & notice settings and Settings > Login page settings.');
    }

    /** By context (App\Gadgets\GadgetLayout::CONTEXTS). */
    public static function tabs(): array
    {
        return [
            'home' => __('Home page'),
            'profile' => __('Profile page'),
            'login' => __('Login page'),
            'sidebanner' => __('Side banner'),
        ];
    }

    public function query(): Builder
    {
        return Gadget::query()->with('configs');
    }

    public function blank(string $tab): Model
    {
        return new Gadget(['context' => isset(self::tabs()[$tab]) ? $tab : null]);
    }

    protected function groups(string $tab): array
    {
        $active = app(GadgetService::class)->activeZones($tab);

        return array_map(static fn (string $zone): ItemGroup => new ItemGroup(
            $zone,
            GadgetLayout::zoneLabel($zone),
            in_array($zone, $active, true) ? null : __('Not shown in the current layout.'),
        ), GadgetLayout::contextZones($tab));
    }

    protected function tabOf(Model $item): string
    {
        return (string) $item->context;
    }

    protected function groupOf(Model $item): string
    {
        return $item->zone;
    }

    protected function row(Model $item): ItemRow
    {
        $kind = GadgetKindRegistry::find($item->name);

        return new ItemRow(
            $kind?->label() ?? $item->name,
            // Several of one kind on a page are told apart by the title given to each.
            lines: [$item->config('title'), $kind?->description()],
            problem: $kind === null ? __('Unsupported') : null,
        );
    }

    protected function values(Model $item): array
    {
        $values = ['context' => $item->context ?? '', 'name' => $item->name ?? '', 'zone' => $item->zone ?? ''];
        foreach (self::fields($item) as $field) {
            // What the site draws while no row is stored, as on most gadgets a new site or an OpenPNE 3 one has.
            $values[self::CONFIG.$field->name] = $item->config($field->name) ?? (string) $field->default;
        }

        return $values;
    }

    public function complete(Model $item, array $sent): array
    {
        if ($item->exists) {
            unset($sent['context'], $sent['name']);
        } else {
            $item->fill(array_map(static fn (mixed $value): string => is_string($value) ? $value : '', array_intersect_key($sent, ['context' => 1, 'name' => 1])));
        }

        return parent::complete($item, $sent);
    }

    protected function formProps(Model $item): array
    {
        $contexts = $item->exists ? [(string) $item->context] : array_keys(self::tabs());
        $previous = OperatorContent::rawHtml() || ! array_key_exists(self::CONFIG.OperatorContentConversion::GADGET_MARKDOWN, $this->values($item))
            ? null
            : $item->config(OperatorContentConversion::GADGET_HTML);

        return [
            'pages' => array_map(fn (string $context): array => [
                'value' => $context,
                'label' => self::tabs()[$context] ?? $context,
                'zones' => $this->zonesOf($context, $item),
                'kinds' => array_map(
                    fn (GadgetKind $kind): array => $this->kindProps($kind, $context),
                    $item->exists ? array_values(array_filter([GadgetKindRegistry::find($item->name)])) : GadgetKindRegistry::forContext($context),
                ),
            ], $contexts),
            'kindLabel' => $item->exists ? $this->row($item)->name : null,
            'previousHtml' => (string) $previous === '' ? null : $previous,
        ];
    }

    public function rules(Model $item, array $values): array
    {
        $context = (string) $item->context;
        $rules = ['zone' => ['required', 'string', self::refuse(static fn (string $zone): ?string => in_array($zone, GadgetLayout::contextZones($context), true)
            ? null
            : __('This zone is not available for the selected placement.'))]];
        if (! $item->exists) {
            $rules['context'] = ['required', 'string', Rule::in(array_keys(self::tabs()))];
            $rules['name'] = ['required', 'string', self::refuse(static fn (string $name): ?string => in_array($name, array_map(static fn (GadgetKind $kind): string => $kind->name(), GadgetKindRegistry::forContext($context)), true)
                ? null
                : __('This gadget is not available for the selected placement.'))];
        }

        foreach (self::fields($item) as $field) {
            $rules[self::CONFIG.$field->name] = [
                $field->required ? 'required' : 'nullable',
                ...match ($field->formType) {
                    'select', 'radio' => [Rule::in(array_map(strval(...), array_keys($field->choices)))],
                    'url' => ['string', OperatorLink::rule()],
                    default => ['string'],
                },
                // The value lands in gadget_configs.value, a TEXT column.
                self::refuse(static fn (string $value): ?string => strlen($value) > 65535
                    ? __('The :label value is too large.', ['label' => self::captionOf($field)])
                    : null),
            ];
        }

        return $rules;
    }

    public function attributes(): array
    {
        $names = ['context' => __('Gadget placement'), 'zone' => __('Zone'), 'name' => __('Gadget')];
        foreach (GadgetKindRegistry::all() as $kind) {
            foreach ($kind->contexts() as $context) {
                foreach ($kind->configFields($context) as $field) {
                    $names[self::CONFIG.$field->name] ??= self::captionOf($field);
                }
            }
        }

        return $names;
    }

    public function save(Model $item, array $values, array $changed): void
    {
        DB::transaction(function () use ($item, $values, $changed): void {
            $isNew = ! $item->exists;
            $item->fill($isNew ? array_intersect_key($values, ['context' => 1, 'name' => 1, 'zone' => 1]) : ['zone' => $values['zone']]);
            if ($item->isDirty('zone')) {
                $item->sort_order = $this->lastPlace();
            }
            $item->save();

            foreach (self::fields($item) as $field) {
                $value = $values[self::CONFIG.$field->name];
                if ($isNew
                    // A blank body stays absent, so that converting the old HTML may still fill it.
                    ? $field->name !== OperatorContentConversion::GADGET_MARKDOWN || (string) $value !== ''
                    : in_array(self::CONFIG.$field->name, $changed, true)) {
                    $this->storeConfig($item, $field->name, $value === null ? null : (string) $value);
                }
            }
        });
    }

    public function clearCaches(): void
    {
        app(GadgetService::class)->clearCache();
    }

    private function storeConfig(Gadget $gadget, string $name, ?string $value): void
    {
        $target = ['gadget_id' => (int) $gadget->getKey(), 'name' => $name];
        GadgetConfigRow::lockedExists($target['gadget_id'], $name)
            ? DB::table('gadget_configs')->where($target)->update(['value' => $value])
            : DB::table('gadget_configs')->insert([...$target, 'value' => $value]);
    }

    /** @return list<array<string, mixed>> the zones of a page, with the other gadgets each holds */
    private function zonesOf(string $context, Gadget $except): array
    {
        $placed = [];
        foreach (Gadget::query()->where('context', $context)->whereKeyNot($except->getKey() ?? 0)->orderByRaw('sort_order IS NULL, sort_order')->orderBy('id')->get(['zone', 'name']) as $gadget) {
            $placed[$gadget->zone][] = GadgetKindRegistry::find($gadget->name)?->label() ?? $gadget->name;
        }
        $active = app(GadgetService::class)->activeZones($context);

        return array_map(static fn (string $zone): array => [
            'value' => $zone,
            'label' => GadgetLayout::zoneLabel($zone),
            'shown' => in_array($zone, $active, true),
            'placed' => $placed[$zone] ?? [],
        ], GadgetLayout::contextZones($context));
    }

    /** @return array<string, mixed> */
    private function kindProps(GadgetKind $kind, string $context): array
    {
        return [
            'value' => $kind->name(),
            'label' => $kind->label(),
            'description' => $kind->description(),
            'fields' => array_map(static fn (GadgetConfigField $field): array => [
                'name' => self::CONFIG.$field->name,
                'type' => $field->formType,
                'label' => self::captionOf($field),
                'required' => $field->required,
                'default' => (string) $field->default,
                'options' => array_map(static fn (int|string $value, string $label): array => ['value' => (string) $value, 'label' => $label], array_keys($field->choices), $field->choices),
                'help' => self::helpFor($field, $kind, $context),
            ], $kind->configFields($context)),
        ];
    }

    private static function helpFor(GadgetConfigField $field, GadgetKind $kind, string $context): ?string
    {
        $isBody = in_array($field->name, [OperatorContentConversion::GADGET_HTML, OperatorContentConversion::GADGET_MARKDOWN], true);

        return implode(' ', array_filter([
            $field->formType === 'markdown' ? __('Markdown is available.') : null,
            match (true) {
                ! $isBody || ! SurfaceResolver::modernAvailable() => null,
                $context === 'home' && $kind->name() === 'informationBox' => __('The Modern home shows a notice of its own, edited under Settings > Home & notice settings.'),
                $context === 'login' && $kind->name() === 'freeArea' => __('The Modern login screen shows a message of its own, edited under Settings > Login page settings.'),
                default => null,
            },
        ])) ?: null;
    }

    private static function captionOf(GadgetConfigField $field): string
    {
        return $field->caption[app()->getLocale()] ?? $field->caption['en'] ?? $field->name;
    }

    /** @return list<GadgetConfigField> */
    private static function fields(Gadget $gadget): array
    {
        return GadgetKindRegistry::find((string) $gadget->name)?->configFields((string) $gadget->context) ?? [];
    }
}
