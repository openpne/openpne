<?php

declare(strict_types=1);

namespace App\Admin\Items;

use App\Admin\Operations\PanelOperationRecorder;
use App\Features\Profile\Actions\DeleteProfileOption;
use App\Models\Profile;
use App\Models\ProfileOption;
use App\Rules\MaxBytes;
use App\Services\CountryListService;
use App\Services\PresetProfileService;
use App\Support\Visibility;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\NestedRules;
use Illuminate\Validation\Rule;

/**
 * The fields of the member profile, each with the options members choose from
 * (docs/internals/member-profile.md).
 *
 * @extends ItemsScreen<Profile>
 */
final class Profiles extends ItemsScreen
{
    private const TEXT_TYPES = ['input', 'textarea'];

    private const OPTION_TYPES = ['select', 'radio', 'checkbox'];

    private const BOUNDED_TYPES = ['input', 'textarea', 'date'];

    private const SWITCHES = ['is_required', 'is_disp_regist', 'is_disp_config', 'is_disp_search', 'is_public_web', 'is_edit_public_flag'];

    /** What a preset takes from its catalog entry, as OpenPNE 3's opPresetProfileForm did. */
    private const STRUCTURE = ['name', 'form_type', 'value_type', 'value_regexp', 'value_min', 'value_max', 'is_unique'];

    protected static int $navigationSort = 3;

    public function __construct(
        private readonly PresetProfileService $presets,
        private readonly CountryListService $countries,
        private readonly DeleteProfileOption $deleteOption,
        private readonly PanelOperationRecorder $recorder,
    ) {}

    public static function getNavigationGroup(): string
    {
        return __('Registration and members');
    }

    public static function getNavigationLabel(): string
    {
        return __('Profile item settings');
    }

    public function holds(): array
    {
        return [__('What members fill in when they register and on their profiles')];
    }

    public static function itemLabel(): string
    {
        return __('Profile Item');
    }

    public static function model(): string
    {
        return Profile::class;
    }

    public static function formPage(): string
    {
        return 'profile-form';
    }

    /** @return array<string, string> */
    private static function formTypes(): array
    {
        return [
            'input' => __('Text (input)'),
            'textarea' => __('Paragraph text'),
            'select' => __('Single choice (Dropdown)'),
            'radio' => __('Single choice (Radio)'),
            'checkbox' => __('Multiple choices (Checkbox)'),
            'date' => __('Date'),
            'country_select' => __('Country Select'),
            'region_select' => __('Region Select'),
        ];
    }

    public function query(): Builder
    {
        return Profile::query()->with('translations');
    }

    public function blank(string $tab): Model
    {
        return new Profile([
            'name' => '',
            'form_type' => 'input',
            'value_type' => 'string',
            'is_required' => false,
            'is_unique' => false,
            'is_edit_public_flag' => true,
            'default_visibility' => Visibility::Members,
            'is_disp_regist' => true,
            'is_disp_config' => true,
            'is_disp_search' => true,
            'is_public_web' => false,
            'sort_order' => $this->lastPlace(),
        ]);
    }

    protected function row(Model $item): ItemRow
    {
        return new ItemRow(
            $item->getCaption(Profile::translationLang()),
            lines: [
                (self::formTypes()[$item->form_type] ?? $item->form_type).' ('.$item->name.')',
                implode(' / ', array_filter([
                    $item->is_disp_regist ? __('Show on Registration') : null,
                    $item->is_disp_config ? __('Show on Edit') : null,
                    $item->is_disp_search ? __('Show on Search') : null,
                ])),
            ],
            marks: [
                $item->is_required ? __('Required') : null,
                $item->is_unique ? __('Unique') : null,
                $item->is_public_web ? __('Public to Web') : null,
                $item->isPreset() ? __('Preset') : null,
            ],
        );
    }

    protected function values(Model $item): array
    {
        return [
            ...($item->exists ? [] : ['creation_mode' => $this->presets->unregisteredOptions() === [] ? 'custom' : 'preset', 'preset_key' => '']),
            'caption_ja' => $item->exists ? $item->getCaption('ja_JP') : '',
            // Empty where the Japanese name stands in, so that it goes on doing so when that is changed.
            'caption_en' => $item->exists && $item->getCaption('en') !== $item->getCaption('ja_JP') ? $item->getCaption('en') : '',
            'info_ja' => (string) $item->getInfo('ja_JP'),
            'info_en' => (string) $item->getInfo('en'),
            ...($this->isLocked($item) ? [] : array_map(static fn (mixed $value): mixed => $value ?? '', $item->only(self::STRUCTURE))),
            ...($this->takesOptions($item) ? ['options' => $this->options($item), 'options_were' => $this->options($item), 'removed_options' => []] : []),
            ...$item->only(self::SWITCHES),
            'default_visibility' => $item->default_visibility->value,
        ];
    }

    /** @return list<array{id: int, caption_ja: string, caption_en: string}> */
    private function options(Profile $item): array
    {
        return $item->exists ? $item->options()->with('translations')->orderBy('id')->get()->map(static fn (ProfileOption $option): array => [
            'id' => (int) $option->getKey(),
            'caption_ja' => $option->getLabel('ja_JP'),
            'caption_en' => $option->getLabel('en'),
        ])->all() : [];
    }

    /** @return array<int, array{caption_ja: string, caption_en: string}> the options as the form was opened with them */
    private static function byId(mixed $options): array
    {
        $byId = [];
        foreach (is_array($options) ? $options : [] as $option) {
            if (is_array($option) && is_scalar($option['id'] ?? null)) {
                $byId[(int) $option['id']] = array_map(
                    static fn (mixed $label): string => is_scalar($label) ? (string) $label : '',
                    ['caption_ja' => $option['caption_ja'] ?? null, 'caption_en' => $option['caption_en'] ?? null],
                );
            }
        }

        return $byId;
    }

    private function isLocked(Profile $item): bool
    {
        return $item->exists && $item->isPreset();
    }

    private function takesOptions(Profile $item): bool
    {
        return $this->isLocked($item)
            ? in_array($item->form_type, self::OPTION_TYPES, true) && ! $this->presets->usesValueColumnForChoice($item)
            : true;
    }

    protected function formProps(Model $item): array
    {
        $choices = static fn (array $labels): array => array_map(static fn (int|string $value, string $label): array => ['value' => (string) $value, 'label' => $label], array_keys($labels), $labels);

        return [
            'locked' => ! $this->isLocked($item) ? null : [
                'name' => $item->name,
                'formType' => self::formTypes()[$item->form_type] ?? $item->form_type,
                'choices' => array_column($this->presets->choicesFor($item, app()->getLocale()), 'caption'),
            ],
            'presets' => $item->exists ? [] : array_map(fn (string $key, string $label): array => [
                'value' => $key,
                'label' => $label,
                'caption_ja' => $this->presetCaption($key, 'ja'),
                'caption_en' => $this->presetCaption($key, 'en'),
            ], array_keys($this->presets->unregisteredOptions(app()->getLocale())), $this->presets->unregisteredOptions(app()->getLocale())),
            'formTypes' => $choices(self::formTypes()),
            'textTypes' => self::TEXT_TYPES,
            'optionTypes' => self::OPTION_TYPES,
            'boundedTypes' => self::BOUNDED_TYPES,
            'valueTypes' => $choices($this->valueTypes('input', $item)),
            'regions' => $choices($this->valueTypes('region_select', $item)),
            'visibilities' => array_map(static fn (Visibility $visibility): array => ['value' => $visibility->value, 'label' => __($visibility->label())], Visibility::cases()),
        ];
    }

    private function presetCaption(string $key, string $locale): string
    {
        return __($this->presets->findByKey($key)['caption_key'] ?? $key, [], $locale);
    }

    /**
     * A region field keys on a country code, or on "string" for the grouped list of every country; a text
     * field is held to a plain string or a regexp on the member's own form. A type brought from OpenPNE 3
     * stays on offer for the field that has it.
     *
     * @return array<string, string>
     */
    private function valueTypes(string $formType, Profile $item): array
    {
        if ($formType === 'region_select') {
            $regions = array_filter((array) config('regions', []));
            $countries = array_intersect_key($this->countries->getOptions(), $regions);
            asort($countries);

            return ['string' => __('All countries (grouped)')] + $countries;
        }

        $types = ['string' => __('String'), 'regexp' => __('Regexp')];
        $current = (string) $item->value_type;

        return $current === '' || ! in_array($item->form_type, self::TEXT_TYPES, true) ? $types : $types + [$current => $current];
    }

    public function rules(Model $item, array $values): array
    {
        $isPreset = ! $item->exists && $values['creation_mode'] === 'preset';

        return [
            ...($item->exists ? [] : ['creation_mode' => ['required', Rule::in(['preset', 'custom'])]]),
            ...($isPreset ? ['preset_key' => ['required', 'string', Rule::in(array_keys($this->presets->unregisteredOptions()))]] : []),
            'caption_ja' => ['required', 'string', 'max:255'],
            'caption_en' => ['nullable', 'string', 'max:255'],
            'info_ja' => ['nullable', 'string', 'max:1000'],
            'info_en' => ['nullable', 'string', 'max:1000'],
            ...($isPreset || $this->isLocked($item) ? [] : $this->structureRules($item, $values)),
            ...(! $isPreset && $this->takesOptions($item) && in_array($values['form_type'] ?? $item->form_type, self::OPTION_TYPES, true) ? $this->optionRules($item, $values) : []),
            ...array_fill_keys(self::SWITCHES, ['required', 'boolean']),
            'default_visibility' => ['required', Rule::enum(Visibility::class)],
        ];
    }

    /**
     * Those of the chosen type alone: what the others held stays stored.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function structureRules(Profile $item, array $values): array
    {
        $type = is_string($values['form_type']) ? $values['form_type'] : '';
        $isText = in_array($type, self::TEXT_TYPES, true);

        return [
            // OpenPNE 3's rule: a word with at least one letter. "op_preset_" is what makes a field a preset.
            'name' => ['required', 'string', 'max:64', 'regex:/^\w*[a-z]\w*$/i', Rule::unique(Profile::class, 'name')->ignore($item), self::refuse(
                static fn (string $name): ?string => str_starts_with($name, PresetProfileService::PREFIX) ? __('The field name cannot start with "op_preset_".') : null,
            )],
            'form_type' => ['required', 'string', Rule::in(array_keys(self::formTypes()))],
            ...($isText || $type === 'region_select' ? ['value_type' => ['required', 'string', Rule::in(array_map(strval(...), array_keys($this->valueTypes($type, $item))))]] : []),
            ...($isText && $values['value_type'] === 'regexp' ? ['value_regexp' => ['nullable', 'string', 'max:255']] : []),
            ...(in_array($type, self::BOUNDED_TYPES, true) ? [
                'value_min' => $this->boundRules($type),
                'value_max' => [...$this->boundRules($type), $this->notBelow($values['value_min'], $type)],
            ] : []),
            'is_unique' => ['required', 'boolean'],
        ];
    }

    /** @return list<mixed> */
    private function boundRules(string $type): array
    {
        return $type === 'date'
            ? ['nullable', 'string', 'date_format:Y-m-d']
            : ['nullable', 'integer', 'min:0', new MaxBytes(32)];
    }

    private function notBelow(mixed $min, string $type): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($min, $type): void {
            // Written alike, two dates compare as numbers do.
            [$low, $high] = array_map(static fn (mixed $bound): ?int => match (true) {
                ! is_scalar($bound) => null,
                $type === 'date' => preg_match('/\A\d{4}-\d{2}-\d{2}\z/', (string) $bound) === 1 ? (int) str_replace('-', '', (string) $bound) : null,
                default => ctype_digit((string) $bound) ? (int) $bound : null,
            }, [$min, $value]);

            if ($low !== null && $high !== null && $high < $low) {
                $fail(__('The :attribute must be greater than or equal to the minimum value.'));
            }
        };
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function optionRules(Profile $item, array $values): array
    {
        // A label not touched is no reason to refuse a change of another one: OpenPNE 3 kept to no length, nor to a Japanese label.
        $were = self::byId($values['options_were']);
        $sent = is_array($values['options']) ? $values['options'] : [];
        $rules = static fn (string $name, string $presence): NestedRules => Rule::forEach(static function (mixed $value, string $attribute) use ($sent, $were, $name, $presence): array {
            $id = data_get($sent, explode('.', $attribute)[1].'.id');
            $untouched = is_scalar($id) && isset($were[(int) $id]) && $were[(int) $id][$name] === (is_scalar($value) ? (string) $value : '');

            return $untouched ? ['nullable', 'string'] : [$presence, 'string', 'max:255'];
        });

        // Members could save nothing any more: a field they have to answer, with no answer to choose.
        $answerable = static function (string $attribute, mixed $value, Closure $fail) use ($values): void {
            if ($value === [] && filter_var($values['is_required'], FILTER_VALIDATE_BOOLEAN)) {
                $fail(__('Add at least one option, or turn "Required" off.'));
            }
        };

        return [
            'options' => ['present', 'array', 'list', 'max:1000', $answerable],
            'options.*' => ['array'],
            'options.*.id' => ['required', 'integer'],
            'options.*.caption_ja' => $rules('caption_ja', 'required'),
            'options.*.caption_en' => $rules('caption_en', 'nullable'),
            'options_were' => ['array'],
            'options_were.*' => ['array'],
            'removed_options' => ['array'],
            'removed_options.*' => ['integer'],
        ];
    }

    public function attributes(): array
    {
        return [
            'creation_mode' => __('Creation mode'),
            'preset_key' => __('Preset'),
            'caption_ja' => __('Caption (Japanese)'),
            'caption_en' => __('Caption (English)'),
            'info_ja' => __('Description (Japanese)'),
            'info_en' => __('Description (English)'),
            'name' => __('Field Name (ASCII)'),
            'form_type' => __('Form Type'),
            'value_type' => __('Value Type'),
            'value_regexp' => __('Regexp Pattern'),
            'value_min' => __('Minimum'),
            'value_max' => __('Maximum'),
            'default_visibility' => __('Default visibility'),
            'options.*.caption_ja' => __('Label (Japanese)'),
            'options.*.caption_en' => __('Label (English)'),
        ];
    }

    public function save(Model $item, array $values, array $changed): void
    {
        $isNew = ! $item->exists;
        $isPreset = ($values['creation_mode'] ?? null) === 'preset';

        foreach (['value_regexp', 'value_min', 'value_max'] as $name) {
            if (($values[$name] ?? null) === '') {
                $values[$name] = null;
            }
        }

        if ((string) $values['caption_en'] === '') {
            $values['caption_en'] = $values['caption_ja'];
        }

        DB::transaction(function () use ($item, $values, $isPreset): void {
            $item->fill(Arr::only($values, [...self::STRUCTURE, ...self::SWITCHES, 'default_visibility']));
            if ($isPreset) {
                $item->fill($this->presetStructure($values['preset_key']));
            }
            $item->save();
            $item->setTranslation('ja_JP', $values['caption_ja'], $values['info_ja']);
            $item->setTranslation('en', $values['caption_en'], $values['info_en']);
        });

        // Apart from it: a delete retries its own transaction after a deadlock with a member's save.
        if (isset($values['options']) && ($isNew || array_intersect(['options', 'removed_options'], $changed) !== [])) {
            $this->saveOptions($item, $values['options'], self::byId($values['options_were'] ?? []), array_map(intval(...), $values['removed_options'] ?? []), $isNew);
        }
    }

    /** @return array<string, mixed> */
    private function presetStructure(string $key): array
    {
        $preset = $this->presets->findByKey($key) ?? [];

        return [
            ...$this->presets->nameForKey($key),
            'form_type' => $preset['form_type'],
            'value_regexp' => $preset['value_regexp'] ?? null,
            'is_unique' => (bool) ($preset['is_unique'] ?? false),
        ];
    }

    /**
     * What was changed in the form, and nothing else: a label or an order another administrator has set
     * since stays, an option they added comes after those sent, and one they deleted does not come back.
     *
     * @param  list<array{id: int|string, caption_ja?: string|null, caption_en?: string|null}>  $sent
     * @param  array<int, array{caption_ja: string, caption_en: string}>  $were  as the form was opened with them
     * @param  list<int>  $removed
     */
    private function saveOptions(Profile $item, array $sent, array $were, array $removed, bool $isNew): void
    {
        $options = $item->options()->with('translations')->orderBy('id')->get()->keyBy('id');
        foreach ($options->only($removed) as $option) {
            $this->recorder->deleting($option, fn () => ($this->deleteOption)($option));
            $options->forget($option->id);
        }

        $order = [];
        $place = (int) $options->max('sort_order');
        foreach ($sent as $label) {
            $id = (int) $label['id'];
            $option = $id > 0 ? $options->get($id) : new ProfileOption(['profile_id' => $item->getKey(), 'sort_order' => $place += 10]);
            if ($option === null) {
                continue;
            }
            $created = ! $option->exists;
            $labels = array_filter(
                ['ja_JP' => (string) ($label['caption_ja'] ?? ''), 'en' => (string) ($label['caption_en'] ?? '')],
                static fn (string $value, string $lang): bool => $value !== ($were[$id][$lang === 'en' ? 'caption_en' : 'caption_ja'] ?? null) && $value !== $option->getLabel($lang),
                ARRAY_FILTER_USE_BOTH,
            );
            if ($created || $labels !== []) {
                $created ? $option->save() : $this->recorder->editing($option);
                foreach ($labels as $lang => $value) {
                    // A blank label must not leave the one before it.
                    $value === '' ? $option->translations()->where('lang', $lang)->delete() : $option->setLabel($lang, $value);
                }
                if (! $isNew) {
                    $this->recorder->saved($option, $created);
                }
            }
            $order[] = (int) $option->getKey();
        }

        $ids = array_map(static fn (array $label): int => (int) $label['id'], $sent);
        // Those from before in the order they had, then the new ones.
        $inPlace = [...array_intersect(array_keys($were), $ids), ...array_filter($ids, static fn (int $id): bool => $id <= 0)];
        if ($ids !== $inPlace) {
            $isNew ? $this->reorderOptions($item, $order) : $this->recorder->reordering(ProfileOption::class, fn () => $this->reorderOptions($item, $order));
        }
    }

    /** @param  list<int>  $order */
    private function reorderOptions(Profile $item, array $order): void
    {
        DB::transaction(function () use ($item, $order): void {
            $current = $item->options()->orderBy('id')->lockForUpdate()->pluck('id')->map(intval(...))->all();
            foreach ([...array_values(array_intersect($order, $current)), ...array_values(array_diff($current, $order))] as $position => $id) {
                ProfileOption::query()->whereKey($id)->update(['sort_order' => $position + 1]);
            }
        }, attempts: 3);
    }

    protected function deleteNote(): string
    {
        return __('What members entered in it is deleted too.');
    }
}
