<?php

namespace App\Features\Profile\Actions;

use App\Features\Member\Actions\SyncsCallerInstance;
use App\Features\Profile\Data\ProfileFormData;
use App\Models\Member;
use App\Models\Profile;
use App\Services\PresetProfileService;
use App\Support\Visibility;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `__invoke` writes only `is_disp_config` fields, so a crafted payload cannot set a hidden field. Each
 * field's rows are replaced wholesale, in the storage shape the upgrade writes
 * (docs/internals/member-profile.md, "Storage model").
 */
class SaveMemberProfile
{
    use SyncsCallerInstance;

    public function __construct(private PresetProfileService $presets) {}

    /** Retried on the concurrency errors Laravel retries, as saves of two members can deadlock on the gap locks of their row replacement. */
    public function __invoke(Member $member, ProfileFormData $data): void
    {
        DB::transaction(function () use ($member, $data): void {
            // Written through a row read in this attempt, as $member already holds the name a rolled-back attempt wrote.
            $locked = $member->newQuery()->whereKey($member->getKey())->lockForUpdate()->firstOrFail();
            $locked->update(['name' => $data->name]);
            $this->syncCaller($member, $locked);

            $this->saveFields($locked, Profile::query()->where('is_disp_config', true)->get(), $data);
        }, attempts: 3);
    }

    /**
     * The caller chooses the field set and owns the surrounding transaction. It also holds the member
     * row lock (a member it inserted needs none), which serializes saves whose deletes and inserts
     * would otherwise interleave.
     *
     * @param  Collection<int, Profile>  $profiles
     */
    public function saveFields(Member $member, Collection $profiles, ProfileFormData $data): void
    {
        foreach ($profiles as $profile) {
            $this->saveField($member, $profile, $data);
        }
    }

    private function saveField(Member $member, Profile $profile, ProfileFormData $data): void
    {
        $id = $profile->getKey();
        $raw = $data->values[$id] ?? null;
        $visibility = $profile->is_edit_public_flag
            ? (isset($data->visibilities[$id]) ? Visibility::from($data->visibilities[$id]) : null)
            // Without a say now, the member keeps what they chose while they had one: the site may give it back.
            : $member->memberProfiles()->where('profile_id', $id)->orderBy('id')->first()?->visibility;

        if ($profile->form_type === 'date' && ($raw === null || $raw === '')) {
            $row = $member->memberProfiles()->where('profile_id', $id)->orderBy('id')->first();

            // The form showed this row as an empty field, so an empty submission is not the member clearing it.
            if ($row !== null && $row->withholdsYear()) {
                $row->update(['visibility' => $visibility]);

                return;
            }
        }

        $member->memberProfiles()->where('profile_id', $id)->delete();

        if ($profile->form_type === 'checkbox') {
            $optionIds = array_filter((array) $raw, fn ($v): bool => $v !== '' && $v !== null);
            foreach ($optionIds as $optionId) {
                $this->insert($member, $profile, ['profile_option_id' => (int) $optionId, 'visibility' => $visibility]);
            }

            if ($optionIds === []) {
                $this->insertVisibilityOnly($member, $profile, $visibility);
            }

            return;
        }

        $value = is_array($raw) ? null : $raw;
        if ($value === null || $value === '') {
            $this->insertVisibilityOnly($member, $profile, $visibility);

            return;
        }

        $this->insert($member, $profile, $this->columnsFor($profile, (string) $value) + ['visibility' => $visibility]);
    }

    private function insertVisibilityOnly(Member $member, Profile $profile, ?Visibility $visibility): void
    {
        if ($visibility !== null) {
            $this->insert($member, $profile, ['visibility' => $visibility]);
        }
    }

    /** @return array<string, mixed> */
    private function columnsFor(Profile $profile, string $value): array
    {
        if ($profile->form_type === 'date') {
            return $profile->isPreset() ? ['value_datetime' => Carbon::parse($value)] : ['value' => $value];
        }

        if (in_array($profile->form_type, ['select', 'radio'], true) && ! $this->presets->usesValueColumnForChoice($profile)) {
            return ['profile_option_id' => (int) $value];
        }

        return ['value' => $value];
    }

    /** @param array<string, mixed> $attrs */
    private function insert(Member $member, Profile $profile, array $attrs): void
    {
        $member->memberProfiles()->create(array_merge([
            'profile_id' => $profile->getKey(),
            'profile_option_id' => null,
            'value' => null,
            'value_datetime' => null,
        ], $attrs));
    }
}
