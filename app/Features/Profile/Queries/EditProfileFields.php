<?php

namespace App\Features\Profile\Queries;

use App\Features\Profile\Data\EditableField;
use App\Models\Member;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Services\PresetProfileService;
use App\Support\Visibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class EditProfileFields
{
    public function __construct(private PresetProfileService $presets) {}

    /** @return Collection<int, EditableField> */
    public function __invoke(Member $member): Collection
    {
        return $this->of($member, Profile::query()
            ->with(['translations', 'options.translations'])
            ->where('is_disp_config', true)
            ->orderBy('sort_order')
            ->orderBy('id'));
    }

    /**
     * @param  Builder<Profile>  $profiles
     * @return Collection<int, EditableField>
     */
    public function of(Member $member, Builder $profiles): Collection
    {
        $current = $member->memberProfiles()->orderBy('id')->get()->groupBy('profile_id');

        return $profiles->get()
            ->map(fn (Profile $profile): EditableField => new EditableField(
                $profile,
                $this->currentValue($profile, $current->get($profile->getKey())),
                $this->currentVisibility($profile, $current->get($profile->getKey())),
            ));
    }

    /**
     * @param  Collection<int, MemberProfile>|null  $rows
     * @return string|list<int>
     */
    private function currentValue(Profile $profile, ?Collection $rows): string|array
    {
        if ($rows === null || $rows->isEmpty()) {
            return $profile->form_type === 'checkbox' ? [] : '';
        }

        if ($profile->form_type === 'checkbox') {
            return $rows->pluck('profile_option_id')->filter()->map(fn ($id): int => (int) $id)->values()->all();
        }

        $row = $rows->first();

        return match (true) {
            $profile->form_type === 'date' => $this->dateInputValue($row),
            // The first row may only hold the audience, its choice deleted (DeleteProfileOption).
            $this->usesOptionId($profile) => (string) ($rows->firstWhere('profile_option_id', '!==', null)?->profile_option_id ?? ''),
            default => (string) ($row->value ?? ''),
        };
    }

    /** Empty unless the `date` rule accepts the date back (year 1 or later), so a stored year 0 or an invalid date cannot block the save. */
    private function dateInputValue(MemberProfile $row): string
    {
        return $row->withholdsYear() ? '' : ($row->storedDate()?->format('Y-m-d') ?? '');
    }

    /**
     * The stored audience goes back as the sticky current, so a tier no longer offered (Friends once
     * friends are off) stays selectable and an unrelated save cannot widen the row. Open stays
     * clamped: on a field whose `is_public_web` was turned off it would post an out-of-range value.
     *
     * @param  Collection<int, MemberProfile>|null  $rows
     */
    private function currentVisibility(Profile $profile, ?Collection $rows): Visibility
    {
        $stored = $rows?->first()?->visibility;
        $resolved = $stored ?? $profile->default_visibility;

        return in_array($resolved, $profile->visibilityOptions($stored), true) ? $resolved : Visibility::Members;
    }

    /** A custom select/radio stores the chosen option id; a preset stores the choice key in value. */
    private function usesOptionId(Profile $profile): bool
    {
        return in_array($profile->form_type, ['select', 'radio'], true)
            && ! $this->presets->usesValueColumnForChoice($profile);
    }
}
