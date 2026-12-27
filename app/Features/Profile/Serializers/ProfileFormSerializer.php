<?php

namespace App\Features\Profile\Serializers;

use App\Features\Profile\Data\EditableField;
use App\Support\Visibility;
use Illuminate\Support\Collection;

class ProfileFormSerializer
{
    /**
     * @param  Collection<int, EditableField>  $fields
     * @param  array{value: int, options: list<array{value: int, label: string}>}|null  $age  Age-visibility
     *                                                                                        block (null when the site has no birthday profile item — there is no age to gate).
     * @return array{name: string, fields: list<array<string, mixed>>, age: array<string, mixed>|null}
     */
    public static function form(string $memberName, Collection $fields, string $lang, ?array $age = null): array
    {
        return [
            'name' => $memberName,
            'fields' => self::fields($fields, $lang),
            'age' => $age,
        ];
    }

    /**
     * @param  Collection<int, EditableField>  $fields
     * @return list<array<string, mixed>>
     */
    public static function fields(Collection $fields, string $lang): array
    {
        return $fields->map(fn (EditableField $field): array => self::field($field, $lang))->values()->all();
    }

    /** @return array<string, mixed> */
    private static function field(EditableField $field, string $lang): array
    {
        $profile = $field->profile;

        return [
            'id' => $profile->getKey(),
            'name' => $profile->name,
            'caption' => $profile->getCaption($lang),
            'info' => $profile->getInfo($lang),
            'form_type' => $profile->form_type,
            'is_required' => (bool) $profile->is_required,
            'is_admin_editable' => (bool) $profile->is_admin_editable,
            'is_edit_public_flag' => (bool) $profile->is_edit_public_flag,
            'options' => $profile->choices($lang),
            'countries' => ProfileOptionLists::countries($profile, $lang),
            'regions' => ProfileOptionLists::regions($profile, $lang),
            'value' => is_array($field->value) ? array_map(fn ($v): string => (string) $v, $field->value) : $field->value,
            'visibility' => $field->visibility->value,
            'visibilityOptions' => $profile->is_edit_public_flag
                ? array_map(fn (Visibility $v): array => ['value' => $v->value, 'label' => __($v->label())], $profile->visibilityOptions($field->visibility))
                : [],
        ];
    }
}
