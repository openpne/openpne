<?php

declare(strict_types=1);

namespace App\Admin\Members;

use App\Features\Profile\Actions\EditMemberFields;
use App\Features\Profile\Data\EditableField;
use App\Features\Profile\ProfileFieldRules;
use App\Features\Profile\Queries\EditProfileFields;
use App\Features\Profile\Serializers\ProfileFormSerializer;
use App\Models\Member;
use App\Models\Profile;
use App\Support\Visibility;

/** The items of the member profile an administrator may edit, for one member or for several at once. */
final class MemberFieldsForm
{
    /** @return array<string, mixed> */
    public static function props(Member $member, string $query): array
    {
        $fields = app(EditProfileFields::class)->of($member, EditMemberFields::open());
        $lang = Profile::translationLang();
        $audience = $fields->mapWithKeys(static fn (EditableField $field): array => [$field->profile->getKey() => __(self::audienceOf($field)->label())]);

        return [
            'title' => __('Edit what :name entered', ['name' => $member->name]),
            'url' => MemberListScreen::getUrl().'/'.$member->getKey().'/edit',
            'note' => null,
            'links' => [],
            'list' => ['label' => MemberListScreen::getNavigationLabel(), 'url' => MemberListScreen::getUrl().($query === '' ? '' : '?'.$query)],
            'saveUrl' => MemberListScreen::getUrl().'/'.$member->getKey().'/fields'.($query === '' ? '' : '?'.$query),
            'isNew' => false,
            'itemName' => $member->name,
            'deletable' => false,
            'deleteNote' => null,
            'values' => (object) $fields->mapWithKeys(static fn (EditableField $field): array => [
                'field_'.$field->profile->getKey() => is_array($field->value) ? array_map(strval(...), $field->value) : $field->value,
            ])->all(),
            'fields' => ProfileFormSerializer::fields($fields, $lang),
            'audiences' => (object) $audience->all(),
            'member' => ['id' => (int) $member->getKey(), 'name' => $member->name, 'email' => $member->email],
        ];
    }

    /** @return list<array<string, mixed>> those one value can be given to several members in, as an empty form */
    public static function forSeveral(): array
    {
        $fields = EditMemberFields::open()->where('is_unique', false)->get()->map(static fn (Profile $profile): EditableField => new EditableField(
            $profile,
            $profile->form_type === 'checkbox' ? [] : '',
            $profile->default_visibility,
        ));

        return ProfileFormSerializer::fields($fields, Profile::translationLang());
    }

    /**
     * @param  array<array-key, mixed>  $sent  `field_{id}` by item
     * @return array{array<int, mixed>, array<string, mixed>, array<string, string>} the values, their rules and their names
     */
    public static function read(array $sent, ?Member $member): array
    {
        $rules = app(ProfileFieldRules::class);
        $values = $all = $names = [];
        foreach (EditMemberFields::open()->get() as $profile) {
            $key = 'field_'.$profile->getKey();
            if (! array_key_exists($key, $sent)) {
                continue;
            }
            $values[(int) $profile->getKey()] = $sent[$key];
            foreach ($rules->forValue($profile, $member === null ? null : (int) $member->getKey()) as $name => $of) {
                $all[str_replace('profile.'.$profile->getKey(), $key, $name)] = $of;
            }
            $names[$key] = $names[$key.'.*'] = $profile->getCaption(Profile::translationLang());
        }

        return [$values, $all, $names];
    }

    private static function audienceOf(EditableField $field): Visibility
    {
        return $field->profile->is_edit_public_flag ? $field->visibility : $field->profile->default_visibility;
    }
}
