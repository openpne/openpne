<?php

declare(strict_types=1);

namespace App\Features\AiAccount\Actions;

use App\Features\AiAccount\SelfIntroductionField;
use App\Features\Member\Actions\SyncsCallerInstance;
use App\Features\Member\MemberNameRules;
use App\Features\Profile\Actions\SaveMemberProfile;
use App\Features\Profile\Data\ProfileFormData;
use App\Models\Member;
use App\Models\Profile;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * The caller has already established that the account is the owner's.
 */
class UpdateAiAccountIdentity
{
    use SyncsCallerInstance;

    public function __construct(
        private readonly SelfIntroductionField $selfIntroduction,
        private readonly SaveMemberProfile $profiles,
    ) {}

    public function __invoke(Member $aiAccount, string $name, ?string $selfIntroduction): void
    {
        $name = Str::trim($name);

        // Held to the same rule an ordinary member's name is, here and not only in the form, so no
        // caller can rename an account to nothing.
        Validator::make(['name' => $name], ['name' => MemberNameRules::rules()])->validate();

        $field = ($this->selfIntroduction)();

        // Retried on the concurrency errors Laravel retries, and written through the row read in each attempt, as $aiAccount keeps the name a rolled-back attempt wrote.
        DB::transaction(function () use ($aiAccount, $name, $field, $selfIntroduction): void {
            // Taken before audienceFor() reads, so a concurrent save cannot hand back an audience it is replacing.
            $locked = $aiAccount->newQuery()->whereKey($aiAccount->getKey())->lockForUpdate()->firstOrFail();
            $locked->update(['name' => $name]);
            $this->syncCaller($aiAccount, $locked);

            if ($field === null) {
                return;
            }

            // `saveFields`, never `SaveMemberProfile::__invoke`: that rewrites the member's whole
            // is_disp_config set from the submission, erasing every value this panel does not carry.
            $this->profiles->saveFields($locked, new Collection([$field]), new ProfileFormData(
                name: $name,
                values: [$field->getKey() => (string) $selfIntroduction],
                // No audience is chosen on this panel, so an empty introduction keeps no row to remember one.
                visibilities: [$field->getKey() => ($selfIntroduction ?? '') === '' ? null : $this->audienceFor($locked, $field)],
            ));
        }, attempts: 3);
    }

    /**
     * This panel shows no audience control and the row is replaced wholesale, so the audience the
     * value already carries has to be handed back explicitly or every save would widen it to the
     * field default. A value the account has never held starts at that default.
     */
    private function audienceFor(Member $aiAccount, Profile $field): ?int
    {
        $row = $aiAccount->memberProfiles()->where('profile_id', $field->getKey())->first();

        // A stored null follows the field default by design; it is carried over as a null, not
        // frozen into the default it currently resolves to.
        return $row === null ? $field->default_visibility->value : $row->visibility?->value;
    }
}
