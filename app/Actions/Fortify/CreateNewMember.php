<?php

namespace App\Actions\Fortify;

use App\Features\Member\MemberNameRules;
use App\Features\Profile\Actions\SaveMemberProfile;
use App\Features\Profile\Data\ProfileFormData;
use App\Features\Profile\ProfileFieldRules;
use App\Http\Middleware\SetLocale;
use App\Models\Member;
use App\Models\Profile;
use App\Rules\NewEmailAddress;
use App\Rules\NewLoginId;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use SensitiveParameter;

class CreateNewMember implements CreatesNewUsers
{
    use PasswordValidationRules;

    public function __construct(
        private ProfileFieldRules $fieldRules,
        private SaveMemberProfile $saveProfile,
    ) {}

    /**
     * The hash of the posted password for create(), so a caller that runs it in a transaction can hash
     * before the transaction opens. It runs ahead of the rules, so what bcrypt would throw on is left to them (null).
     *
     * @param  array<string, mixed>  $input
     */
    public function hashPassword(#[SensitiveParameter] array $input): ?string
    {
        $password = $input['password'] ?? null;

        return is_string($password) && $password !== '' && strlen($password) <= 72 && ! str_contains($password, "\0") ? Hash::make($password) : null;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  string|null  $passwordHash  hashPassword() of the same input
     * @param  bool  $withoutPassword  for one who signs in with an account elsewhere, which the caller connects in the same transaction
     *
     * @throws ValidationException
     */
    public function create(array $input, ?string $passwordHash = null, bool $withoutPassword = false): Member
    {
        return $this->store($input, $passwordHash, 'email', [...NewEmailAddress::rules(), Rule::unique(Member::class)], $withoutPassword);
    }

    /**
     * For someone who registers without an address.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function createWithLoginId(array $input, ?string $passwordHash = null, bool $withoutPassword = false): Member
    {
        return $this->store(self::lowerLoginId($input), $passwordHash, 'login_id', self::loginIdRules(), $withoutPassword);
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function validateWithLoginId(array $input, bool $withoutPassword = false): void
    {
        $this->validated(self::lowerLoginId($input), $this->registrationProfiles(), 'login_id', self::loginIdRules(), $withoutPassword);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function lowerLoginId(array $input): array
    {
        return ['login_id' => NewLoginId::normalized($input['login_id'] ?? null)] + $input;
    }

    /** @return list<mixed> */
    private static function loginIdRules(): array
    {
        return [...NewLoginId::rules(), Rule::unique(Member::class), Rule::unique(Member::class, 'email')];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  Collection<int, Profile>  $profiles
     * @param  list<mixed>  $signInRules
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validated(array $input, Collection $profiles, string $signIn, array $signInRules, bool $withoutPassword): array
    {

        $rules = [
            'name' => MemberNameRules::rules(),
            $signIn => $signInRules,
        ] + ($withoutPassword ? [] : ['password' => $this->passwordRules()]);
        $attributes = MemberNameRules::nicknameAttribute();
        foreach ($profiles as $profile) {
            // No member to exclude from a unique field's check: it does not exist yet.
            $rules += $this->fieldRules->forValue($profile) + $this->fieldRules->visibilityRule($profile);
            $attributes += $this->fieldRules->attributes($profile);
        }

        $messages = ['login_id.regex' => __('Use 3 to 32 lowercase letters, digits, and . _ -, beginning with a letter.'), 'login_id.unique' => __('This login ID is already in use.')];

        return Validator::make($input, $rules, $messages, $attributes + ['login_id' => __('Login ID')])->validate();
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  'email'|'login_id'  $signIn
     * @param  list<mixed>  $signInRules
     */
    private function store(array $input, ?string $passwordHash, string $signIn, array $signInRules, bool $withoutPassword): Member
    {
        $profiles = $this->registrationProfiles();
        $validated = $this->validated($input, $profiles, $signIn, $signInRules, $withoutPassword);

        return DB::transaction(function () use ($validated, $profiles, $passwordHash, $signIn, $withoutPassword): Member {
            $member = (new Member)->forceFill([
                'name' => $validated['name'],
                $signIn => $validated[$signIn],
                'password' => $withoutPassword ? null : $passwordHash ?? Hash::make($validated['password']),
            ]);
            $member->save();

            // The session key is the guest's explicit choice written by POST /locale, promoted with
            // forceFill because locale is deliberately not mass-assignable.
            $locale = session('locale');
            if (is_string($locale) && in_array($locale, SetLocale::SUPPORTED_LOCALES, strict: true)) {
                $member->forceFill(['locale' => $locale])->save();
            }

            $this->saveProfile->saveFields($member, $profiles, new ProfileFormData(
                name: $validated['name'],
                values: $validated['profile'] ?? [],
                visibilities: array_map(
                    fn ($v): ?int => $v === null ? null : (int) $v,
                    $validated['visibility'] ?? [],
                ),
            ));

            return $member;
        });
    }

    /** @return Collection<int, Profile> */
    private function registrationProfiles(): Collection
    {
        return Profile::query()
            ->with(['options', 'translations'])
            ->where('is_disp_regist', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }
}
