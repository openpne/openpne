<?php

declare(strict_types=1);

namespace App\Features\Profile\Actions;

use App\Features\Profile\Data\ProfileFormData;
use App\Features\Profile\Queries\EditProfileFields;
use App\Models\Member;
use App\Models\Profile;
use App\Notifications\Member\ProfileEditedByAdministratorNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** An administrator's edit of the items the site lets them edit. Who sees each value stays as the member chose, and the member is told. */
class EditMemberFields
{
    public function __construct(private readonly SaveMemberProfile $save, private readonly EditProfileFields $fields) {}

    /**
     * @param  array<int, string|list<string>|null>  $values  by profile id; what is not open to administrators is left out
     * @return Collection<int, Profile> the items that changed
     */
    public function __invoke(Member $member, array $values): Collection
    {
        $changed = DB::transaction(function () use ($member, $values): Collection {
            $locked = Member::query()->whereKey($member->getKey())->lockForUpdate()->first();
            $profiles = self::open()->whereKey(array_keys($values))->get();
            if ($locked === null) {
                return $profiles->take(0);
            }

            $before = $this->contents($locked);
            // The stored audience goes back as it is, null included, which follows the item's default.
            $audiences = $locked->memberProfiles()->orderByDesc('id')->get()
                ->mapWithKeys(fn ($row): array => [(int) $row->profile_id => $row->visibility?->value])->all();
            $this->save->saveFields($locked, $profiles, new ProfileFormData(
                name: $locked->name,
                values: array_map(static fn ($value) => $value ?? '', $values),
                visibilities: $audiences,
            ));
            $after = $this->contents($locked);

            return $profiles->filter(static fn (Profile $profile): bool => $before[$profile->getKey()] !== $after[$profile->getKey()])->values();
        }, attempts: 3);

        if ($changed->isNotEmpty()) {
            $member->notify(new ProfileEditedByAdministratorNotification($changed->modelKeys()));
        }

        return $changed;
    }

    /** @return Builder<Profile> */
    public static function open(): Builder
    {
        return Profile::query()->with(['translations', 'options.translations'])->where('is_admin_editable', true)->orderBy('sort_order')->orderBy('id');
    }

    /** @return array<int, string|list<int>> */
    private function contents(Member $member): array
    {
        return $this->fields->of($member, self::open())->mapWithKeys(function ($field): array {
            $value = $field->value;
            if (is_array($value)) {
                sort($value);
            }

            return [$field->profile->getKey() => $value];
        })->all();
    }
}
