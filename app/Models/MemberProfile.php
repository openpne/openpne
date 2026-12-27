<?php

namespace App\Models;

use App\Casts\CivilDate;
use App\Models\Concerns\StoresTimesInUtc;
use App\Services\CountryListService;
use App\Services\PresetProfileService;
use App\Services\RegionListService;
use App\Support\LocalizedDate;
use App\Support\Visibility;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Database\Factories\MemberProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * See docs/internals/member-profile.md, "Storage model".
 */
#[Fillable(['member_id', 'profile_id', 'profile_option_id', 'value', 'value_datetime', 'visibility'])]
class MemberProfile extends Model
{
    /** @use HasFactory<MemberProfileFactory> */
    use HasFactory;

    use StoresTimesInUtc;

    protected function casts(): array
    {
        return [
            'value_datetime' => CivilDate::class,
            'visibility' => Visibility::class,
        ];
    }

    /** @return BelongsTo<Profile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(Profile::class, 'profile_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    /** @return BelongsTo<ProfileOption, $this> */
    public function option(): BelongsTo
    {
        return $this->belongsTo(ProfileOption::class, 'profile_option_id');
    }

    public function displayValue(string $lang = 'ja_JP'): string
    {
        $profile = $this->profile;
        $presets = app(PresetProfileService::class);

        if (in_array($profile->form_type, ['select', 'radio', 'checkbox'], true)) {
            if ($presets->usesValueColumnForChoice($profile)) {
                foreach ($presets->choicesFor($profile, $this->localeFor($lang)) as $choice) {
                    if ($choice['id'] === (string) $this->value) {
                        return $choice['caption'];
                    }
                }

                return (string) $this->value;
            }

            return $this->option?->getLabel($lang) ?? '';
        }

        if ($profile->form_type === 'date') {
            // Fail-closed: an unparseable birthday renders as nothing rather than echoing a raw
            // value that may carry the year.
            if ($profile->name === $presets->nameForKey('birthday')['name']) {
                $birth = $this->storedDate();

                return $birth !== null ? LocalizedDate::monthDay($birth, $this->localeFor($lang)) : '';
            }

            return $this->storedDate()?->format('Y-m-d') ?? '';
        }

        if ($profile->form_type === 'country_select') {
            return $this->value !== null && $this->value !== ''
                ? app(CountryListService::class)->getName((string) $this->value, $lang)
                : '';
        }

        if ($profile->form_type === 'region_select') {
            return $this->value !== null && $this->value !== ''
                ? app(RegionListService::class)->label((string) $this->value, $lang)
                : '';
        }

        return (string) $this->value;
    }

    private function localeFor(string $translationLang): string
    {
        return $translationLang === 'ja_JP' ? 'ja' : 'en';
    }

    /** Null for a `value` the `date` rule would refuse, year 0 aside (docs/internals/member-profile.md, "Storage model"). */
    public function storedDate(): ?CarbonInterface
    {
        if ($this->value_datetime !== null) {
            return $this->value_datetime;
        }

        $value = (string) $this->value;
        if (strtotime($value) === false) {
            return null;
        }

        // PHP reads a bare `0-5-3`, which OpenPNE 3 composed when an OpenID provider withheld the year, as 2000.
        $value = (string) preg_replace('/^0{1,4}(?=-\d{1,2}-\d{1,2}$)/D', '0000', $value);

        ['year' => $y, 'month' => $m, 'day' => $d] = date_parse($value);

        // Year 0 is checked as 2000, the same leap year.
        return is_int($y) && is_int($m) && is_int($d) && checkdate($m, $d, $y === 0 ? 2000 : $y)
            ? Carbon::create($y, $m, $d)
            : null;
    }

    /** A stored month and day whose year (0) no date input can hold, so the edit form shows the field empty. */
    public function withholdsYear(): bool
    {
        $date = $this->storedDate();

        return $date !== null && $date->year < 1;
    }
}
