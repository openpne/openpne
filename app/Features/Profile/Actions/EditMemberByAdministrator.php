<?php

declare(strict_types=1);

namespace App\Features\Profile\Actions;

use App\Features\Profile\AdministratorEdits;
use App\Features\Profile\Data\EditableField;
use App\Features\Profile\Data\ProfileFormData;
use App\Features\Profile\Queries\EditProfileFields;
use App\Models\Member;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Notifications\Member\ProfileEditedByAdministratorNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Changes what was sent and nothing else, keeps the audience the member chose for each value, and tells the member. The caller
 * records it and asks AdministratorEdits::allowed() first.
 */
class EditMemberByAdministrator
{
    public function __construct(private readonly SaveMemberProfile $save, private readonly EditProfileFields $fields) {}

    /**
     * @param  array<int, string|list<string>|null>  $values  by profile id
     * @param  string|null  $name  null to leave the nickname as it is
     * @return array{nickname: bool, fields: list<array{ja_JP: string, en: string}>}|null what changed, null when nothing did
     */
    public function __invoke(Member $member, Member $actor, array $values, ?string $name = null): ?array
    {
        return DB::transaction(function () use ($member, $actor, $values, $name): ?array {
            $locked = Member::query()->whereKey($member->getKey())->lockForUpdate()->first();
            if ($locked === null) {
                return null;
            }

            $renamed = $name !== null && $name !== $locked->name;
            if ($renamed) {
                $locked->update(['name' => $name]);
            }

            $before = $this->contents($locked, array_keys($values));
            $profiles = self::items()->whereKey(array_keys($values))->get();
            $visibilities = $locked->memberProfiles()->orderByDesc('id')->get()
                ->mapWithKeys(static fn (MemberProfile $row): array => [(int) $row->profile_id => $row->visibility?->value])->all();
            // Emptied, also of what the form cannot show, such as a birthday without its year, which the member's own save keeps.
            $emptied = array_keys(array_filter($values, static fn (string|array|null $value): bool => in_array($value, [null, '', []], true)));
            $removed = $locked->memberProfiles()->whereIn('profile_id', $emptied)
                ->where(static fn (Builder $row) => $row->where('value', '!=', '')->orWhereNotNull('value_datetime')->orWhereNotNull('profile_option_id'))->pluck('profile_id')->all();
            $locked->memberProfiles()->whereIn('profile_id', $removed)->update(['value' => null, 'value_datetime' => null, 'profile_option_id' => null]);
            $this->save->saveFields($locked, $profiles, new ProfileFormData(
                name: $locked->name,
                values: array_map(static fn (string|array|null $value): string|array => $value ?? '', $values),
                // The stored one, null included, which follows the item's default.
                visibilities: $visibilities,
            ));
            $after = $this->contents($locked, array_keys($values));

            $edited = $profiles->filter(static fn (Profile $profile): bool => $before[$profile->getKey()] !== $after[$profile->getKey()] || in_array((int) $profile->getKey(), $removed, false));

            if (! $renamed && $edited->isEmpty()) {
                return null;
            }
            $changed = AdministratorEdits::describe($renamed, $edited);
            $this->tell($locked, $actor, $changed);

            return $changed;
        }, attempts: 3);
    }

    /** @return Builder<Profile> */
    public static function items(): Builder
    {
        return Profile::query()->with(['translations', 'options.translations'])->orderBy('sort_order')->orderBy('id');
    }

    /**
     * In the transaction of the edit, so that none stands untold. The owner of an AI account is told in its place: nobody reads
     * what is sent to the account.
     *
     * @param  array{nickname: bool, fields: list<array{ja_JP: string, en: string}>}  $changed
     */
    private function tell(Member $member, Member $actor, array $changed): void
    {
        $reader = $member->isAiAccount() ? $member->owner : $member;
        if ($reader !== null && ! $reader->is($actor)) {
            $reader->notifyNow(new ProfileEditedByAdministratorNotification($changed, $member->isAiAccount() ? (int) $member->getKey() : null));
        }
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, string|list<int>>
     */
    private function contents(Member $member, array $ids): array
    {
        return $this->fields->of($member, self::items()->whereKey($ids))->mapWithKeys(static function (EditableField $field): array {
            $value = $field->value;
            if (is_array($value)) {
                sort($value);
            }

            return [(int) $field->profile->getKey() => $value];
        })->all();
    }
}
