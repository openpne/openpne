<?php

declare(strict_types=1);

namespace App\Admin\Members;

use App\Features\Member\MemberNameRules;
use App\Features\Profile\Actions\EditMemberByAdministrator;
use App\Features\Profile\Data\EditableField;
use App\Features\Profile\Data\ProfileFieldValue;
use App\Features\Profile\ProfileFieldRules;
use App\Features\Profile\Queries\EditProfileFields;
use App\Features\Profile\Serializers\ProfileFormSerializer;
use App\Models\Member;
use App\Models\Profile;

/** What a member entered, as an administrator edits it: for one member, or one item for several at once. */
final class MemberFieldsForm
{
    /**
     * @param  string  $query  of the list the page was opened from, to go back to it as it was
     * @return array<string, mixed> what resources/js/admin/components/item-form.tsx takes, and the items
     */
    public static function props(Member $member, string $query): array
    {
        $fields = app(EditProfileFields::class)->of($member, EditMemberByAdministrator::items());
        $stored = $member->memberProfiles()->orderBy('id')->get()->groupBy('profile_id');
        $suffix = $query === '' ? '' : '?'.$query;

        return [
            'title' => __('Edit what :name entered', ['name' => $member->name]),
            'url' => MemberListScreen::getUrl(),
            'note' => null,
            'links' => [],
            'list' => ['label' => MemberListScreen::getNavigationLabel(), 'url' => MemberListScreen::getUrl().$suffix],
            'saveUrl' => MemberListScreen::getUrl().'/'.$member->getKey().'/fields'.$suffix,
            'isNew' => false,
            'itemName' => $member->name,
            'deletable' => false,
            'deleteNote' => null,
            'values' => ['name' => $member->name, ...$fields->mapWithKeys(static fn (EditableField $field): array => [
                self::key($field->profile) => is_array($field->value) ? array_map(strval(...), $field->value) : $field->value,
            ])->all()],
            'fields' => ProfileFormSerializer::fields($fields, Profile::translationLang()),
            'audiences' => (object) $fields->mapWithKeys(static fn (EditableField $field): array => [
                $field->profile->getKey() => __(($stored->has($field->profile->getKey())
                    ? (new ProfileFieldValue($field->profile, $stored->get($field->profile->getKey())))->visibility()
                    : $field->profile->default_visibility)->label()),
            ])->all(),
            'member' => ['id' => (int) $member->getKey(), 'email' => $member->email, 'loginId' => $member->login_id],
        ];
    }

    /** @return list<array<string, mixed>> the items several members can be given the same value in, as an empty form */
    public static function forSeveral(): array
    {
        return ProfileFormSerializer::fields(
            EditMemberByAdministrator::items()->where('is_unique', false)->get()->map(static fn (Profile $profile): EditableField => new EditableField(
                $profile,
                $profile->form_type === 'checkbox' ? [] : '',
                $profile->default_visibility,
            )),
            Profile::translationLang(),
        );
    }

    /**
     * @param  array<array-key, mixed>  $sent  what was changed in the form alone
     * @param  Member|null  $member  null for several, whose items hold nothing that must be unique
     * @return array{array<int, mixed>, array<string, mixed>, array<string, string>} the values by item, the rules and the names of what was sent
     */
    public static function read(array $sent, ?Member $member): array
    {
        $values = [];
        $rules = $member === null ? [] : ['name' => ['sometimes', ...MemberNameRules::rules()]];
        $names = MemberNameRules::nicknameAttribute();
        $items = EditMemberByAdministrator::items()->when($member === null, fn ($query) => $query->where('is_unique', false));
        foreach ($items->get() as $profile) {
            $key = self::key($profile);
            if (! array_key_exists($key, $sent)) {
                continue;
            }
            $values[(int) $profile->getKey()] = $sent[$key];
            foreach (app(ProfileFieldRules::class)->forValue($profile, $member === null ? null : (int) $member->getKey()) as $name => $rule) {
                $rules[$key.substr($name, strlen('profile.'.$profile->getKey()))] = $rule;
            }
            $names[$key] = $names[$key.'.*'] = $profile->getCaption(Profile::translationLang());
        }

        return [$values, $rules, $names];
    }

    private static function key(Profile $profile): string
    {
        return 'field_'.$profile->getKey();
    }
}
