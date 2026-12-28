<?php

namespace App\Models;

use App\Features\AiProposals\ProposalLeave;
use App\Files\FileOwners;
use App\Models\Concerns\ClearsPasswordScheme;
use App\Models\Concerns\StoresTimesInUtc;
use App\Models\Vendor\DatabaseNotification;
use App\Models\Vendor\Passkey;
use App\Notifications\Auth\ResetPasswordNotification;
use App\Notifications\HeldAddress;
use App\Notifications\Push\PushPatience;
use App\Notifications\Settings\NotificationChannel;
use App\Notifications\Settings\NotificationKind;
use App\Rules\NewEmailAddress;
use App\Rules\NewLoginId;
use App\Rules\PushEndpoint;
use App\Support\Autoplay;
use App\Support\AvatarColor;
use App\Support\ClassicAdminBar;
use App\Support\ComposeEditor;
use App\Support\FirstStepsCard;
use App\Support\LookBackPosts;
use App\Support\PreferenceKey;
use App\Support\PushDelivery;
use App\Support\RowActionsHint;
use App\Support\SiteMail;
use App\Support\Surface;
use App\Support\ViewerRelations;
use App\Support\Visibility;
use Database\Factories\MemberFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use NotificationChannels\WebPush\HasPushSubscriptions;
use NotificationChannels\WebPush\PushSubscription;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'password_scheme', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'last_login_at', 'tokens', 'inviter_id'])]
class Member extends Authenticatable implements PasskeyUser
{
    use StoresTimesInUtc;

    /** From this many on, a list of friends' posts is first looked for among the site's newest (docs/internals/ordering.md, "A window of the axis"). */
    public const MANY_FRIENDS = 200;

    /** @use HasFactory<MemberFactory> */
    use ClearsPasswordScheme, HasApiTokens, HasFactory, HasPushSubscriptions, Notifiable, PasskeyAuthenticatable;

    // The login pipeline detects a two-factor member via class_uses_recursive, so the trait is
    // load-bearing, not decorative.
    use TwoFactorAuthenticatable;

    /** A stored address is kept as it is, but a new one fails closed (docs/internals/text-comparison.md, "Identifiers"). */
    protected static function booted(): void
    {
        static::saving(function (Member $member): void {
            if ($member->isDirty('email') && $member->email !== null && ! NewEmailAddress::accepts((string) $member->email)) {
                throw new InvalidArgumentException('members.email only takes an address NewEmailAddress accepts.');
            }
            if ($member->isDirty('login_id') && $member->login_id !== null && ! NewLoginId::accepts((string) $member->login_id)) {
                throw new InvalidArgumentException('members.login_id only takes an ID NewLoginId accepts.');
            }
        });
    }

    /**
     * Empty, so nothing in the framework or Fortify reads or writes a remember token
     * (docs/internals/sessions.md, "Lifetimes").
     */
    public function getRememberTokenName()
    {
        return '';
    }

    /**
     * laravel/passkeys reads the owner from `passkeys.user_id` (its model, actions and controller), but
     * its trait's hasMany would infer `member_id` from this class.
     *
     * @return HasMany<Passkey, $this>
     */
    public function passkeys(): HasMany
    {
        return $this->hasMany(Passkey::class, 'user_id');
    }

    /** @return HasMany<ExternalAccount, $this> */
    public function externalAccounts(): HasMany
    {
        return $this->hasMany(ExternalAccount::class, 'member_id');
    }

    /**
     * The framework's trait names its own model, which would hand out the times as the database holds them.
     *
     * @return MorphMany<DatabaseNotification, $this>
     */
    public function notifications(): MorphMany
    {
        return $this->morphMany(DatabaseNotification::class, 'notifiable')->latest();
    }

    public function getPasskeyUsername(): string
    {
        return $this->email ?? $this->login_id ?? $this->name;
    }

    public function getPasskeyDisplayName(): string
    {
        return $this->name;
    }

    /** A passkey counts, being both factors at once (docs/internals/security.md, "Member passkeys"). */
    public function holdsSecondFactor(): bool
    {
        return $this->hasEnabledTwoFactorAuthentication() || $this->passkeys()->exists();
    }

    /**
     * A blank column reads as no codes, where Fortify would still decrypt an empty string: a member
     * holding only passkeys has none until they create some.
     *
     * @return list<string>
     */
    public function recoveryCodes(): array
    {
        return blank($this->two_factor_recovery_codes)
            ? []
            : json_decode(Fortify::currentEncrypter()->decrypt($this->two_factor_recovery_codes), true);
    }

    /**
     * A used code is deleted rather than swapped for a fresh one as Fortify does by default
     * (docs/internals/security.md, "Member two-factor authentication"). The set is re-read under
     * the row lock and a code it no longer holds fails, so a set replaced or cleared meanwhile is
     * never written back.
     *
     * @param  string  $code
     */
    public function replaceRecoveryCode($code): void
    {
        $stored = DB::transaction(function () use ($code): ?string {
            $locked = static::whereKey($this->getKey())->lockForUpdate()->firstOrFail();
            $codes = $locked->recoveryCodes();
            if (! collect($codes)->contains(fn (string $held): bool => hash_equals($held, (string) $code))) {
                return null;
            }

            $locked->forceFill([
                'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode(
                    array_values(array_diff($codes, [$code])),
                )),
            ])->save();

            return $locked->getAttribute('two_factor_recovery_codes');
        });

        if ($stored === null) {
            throw ValidationException::withMessages(['recovery_code' => __('The provided two factor recovery code was invalid.')]);
        }

        $this->forceFill(['two_factor_recovery_codes' => $stored])->syncOriginalAttribute('two_factor_recovery_codes');

        RecoveryCodeReplaced::dispatch($this, $code);
    }

    /** Who let this member in, by mail or by an invite link; null once the inviter has withdrawn, while inviter_id stays. */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(self::class, 'inviter_id');
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_login_rejected' => 'boolean',
            'profile_visibility' => Visibility::class,
            'two_factor_confirmed_at' => 'datetime',
            'last_login_at' => 'datetime',
            'avatar_color' => AvatarColor::class,
            'admin_granted_at' => 'datetime',
            'admin_generation' => 'integer',
            'session_generation' => 'integer',
            'mfa_setup_version' => 'integer',
            'withdrawal_started_at' => 'datetime',
            'proposes_since' => 'datetime',
            'proposes_settings_since' => 'datetime',
            'inviter_id' => 'integer',
            'is_callable_by_ai' => 'boolean',
        ];
    }

    /** Fortify's own names the entry of the authenticator app by the address alone. */
    public function twoFactorQrCodeUrl(): string
    {
        return app(TwoFactorAuthenticationProvider::class)->qrCodeUrl(
            config('app.name'), (string) ($this->email ?? $this->login_id), Fortify::currentEncrypter()->decrypt($this->two_factor_secret),
        );
    }

    /** False for a member registered without an address, and for every member of a site that sends no mail. */
    public function isReachedByMail(): bool
    {
        return $this->email !== null && SiteMail::enabled();
    }

    public function routeNotificationForMail(?Notification $notification = null): ?string
    {
        return ($notification instanceof HeldAddress ? $notification->heldAddress() : null) ?? $this->email;
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token, app()->getLocale()));
    }

    /**
     * `friendships` is a bidirectional mirror — one friendship is two rows — and this relation only
     * sees the rows anchored on `$this`.
     *
     * @return BelongsToMany<Member, $this>
     */
    public function friendships(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'friendships', 'member_id', 'friend_id')
            ->withPivot('created_at');
    }

    /** @return BelongsToMany<Member, $this> */
    public function friendRequestsSent(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'friend_requests', 'requester_id', 'target_id')
            ->withPivot('created_at');
    }

    /** @return BelongsToMany<Member, $this> */
    public function friendRequestsReceived(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'friend_requests', 'target_id', 'requester_id')
            ->withPivot('created_at');
    }

    /** @return BelongsToMany<Member, $this> */
    public function blocksMade(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'member_blocks', 'blocker_id', 'blocked_id')
            ->withPivot('created_at');
    }

    /** @return BelongsToMany<Member, $this> */
    public function blocksReceived(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'member_blocks', 'blocked_id', 'blocker_id')
            ->withPivot('created_at');
    }

    public function isFriendsWith(self $other): bool
    {
        return app(ViewerRelations::class)->isFriend($this, $other)
            ?? $this->friendships()->whereKey($other->getKey())->exists();
    }

    /** Reads $count index entries at most, however many friends there are. */
    public function hasAtLeastFriends(int $count): bool
    {
        return DB::table('friendships')->where('member_id', $this->getKey())->offset($count - 1)->limit(1)->get(['friend_id'])->isNotEmpty();
    }

    public function hasPendingRequestFrom(self $other): bool
    {
        return $this->friendRequestsReceived()->whereKey($other->getKey())->exists();
    }

    /** @return HasMany<Diary, $this> */
    public function diaries(): HasMany
    {
        return $this->hasMany(Diary::class, 'member_id');
    }

    /** @return HasMany<MemberProfile, $this> */
    public function memberProfiles(): HasMany
    {
        return $this->hasMany(MemberProfile::class, 'member_id');
    }

    /** @return HasMany<GroupMember, $this> */
    public function groupMemberships(): HasMany
    {
        return $this->hasMany(GroupMember::class, 'member_id');
    }

    /**
     * @return BelongsToMany<Group, $this>
     */
    public function groupJoinRequests(): BelongsToMany
    {
        return $this->belongsToMany(Group::class, 'group_join_requests', 'member_id', 'group_id')
            ->withPivot('created_at');
    }

    /** @return HasMany<MemberPreference, $this> */
    public function preferences(): HasMany
    {
        return $this->hasMany(MemberPreference::class, 'member_id');
    }

    public function preference(PreferenceKey $key): Visibility
    {
        $value = $key->decode($this->storedPreference($key));
        assert($value instanceof Visibility);

        return $value;
    }

    public function setPreference(PreferenceKey $key, Visibility $value): void
    {
        $this->writePreference($key, $value);
    }

    public function resetPreference(PreferenceKey $key): void
    {
        $this->preferences()->where('key', $key->value)->delete();
        $this->unsetRelation('preferences');
    }

    public function preferredSurface(): ?Surface
    {
        $value = PreferenceKey::PreferredSurface->decode($this->storedPreference(PreferenceKey::PreferredSurface));
        assert($value === null || $value instanceof Surface);

        return $value;
    }

    public function setPreferredSurface(Surface $surface): void
    {
        $this->writePreference(PreferenceKey::PreferredSurface, $surface);
    }

    public function resetPreferredSurface(): void
    {
        $this->resetPreference(PreferenceKey::PreferredSurface);
    }

    public function composeEditor(): ComposeEditor
    {
        $value = PreferenceKey::ComposeEditor->decode($this->storedPreference(PreferenceKey::ComposeEditor));
        assert($value instanceof ComposeEditor);

        return $value;
    }

    /**
     * The devices a push goes to: a row stored under an earlier, looser rule is passed over, and one whose
     * push service keeps the site waiting rests.
     *
     * @return EloquentCollection<array-key, PushSubscription>
     */
    public function routeNotificationForWebPush(): EloquentCollection
    {
        return app(PushPatience::class)->reachable(
            $this,
            $this->pushSubscriptions->filter(static fn (PushSubscription $device): bool => PushEndpoint::accepts($device->endpoint)),
        );
    }

    public function setComposeEditor(ComposeEditor $editor): void
    {
        $this->writePreference(PreferenceKey::ComposeEditor, $editor);
    }

    public function pushDelivery(): PushDelivery
    {
        $value = PreferenceKey::PushDelivery->decode($this->storedPreference(PreferenceKey::PushDelivery));
        assert($value instanceof PushDelivery);

        return $value;
    }

    public function setPushDelivery(PushDelivery $delivery): void
    {
        $this->writePreference(PreferenceKey::PushDelivery, $delivery);
    }

    public function autoplayAnimations(): Autoplay
    {
        $value = PreferenceKey::AutoplayAnimations->decode($this->storedPreference(PreferenceKey::AutoplayAnimations));
        assert($value instanceof Autoplay);

        return $value;
    }

    public function setAutoplayAnimations(Autoplay $autoplay): void
    {
        $this->writePreference(PreferenceKey::AutoplayAnimations, $autoplay);
    }

    public function lookBackPosts(): LookBackPosts
    {
        $value = PreferenceKey::LookBack->decode($this->storedPreference(PreferenceKey::LookBack));
        assert($value instanceof LookBackPosts);

        return $value;
    }

    public function setLookBackPosts(LookBackPosts $posts): void
    {
        $this->writePreference(PreferenceKey::LookBack, $posts);
    }

    public function rowActionsHint(): RowActionsHint
    {
        $value = PreferenceKey::RowActionsHint->decode($this->storedPreference(PreferenceKey::RowActionsHint));
        assert($value instanceof RowActionsHint);

        return $value;
    }

    public function dismissRowActionsHint(): void
    {
        $this->writePreference(PreferenceKey::RowActionsHint, RowActionsHint::Dismissed);
    }

    public function firstStepsCard(): FirstStepsCard
    {
        $value = PreferenceKey::FirstSteps->decode($this->storedPreference(PreferenceKey::FirstSteps));
        assert($value instanceof FirstStepsCard);

        return $value;
    }

    public function dismissFirstSteps(): void
    {
        $this->writePreference(PreferenceKey::FirstSteps, FirstStepsCard::Dismissed);
    }

    public function classicAdminBar(): ClassicAdminBar
    {
        $value = PreferenceKey::ClassicAdminBar->decode($this->storedPreference(PreferenceKey::ClassicAdminBar));
        assert($value instanceof ClassicAdminBar);

        return $value;
    }

    public function setClassicAdminBar(ClassicAdminBar $bar): void
    {
        $this->writePreference(PreferenceKey::ClassicAdminBar, $bar);
    }

    private function storedPreference(PreferenceKey $key): ?string
    {
        return $this->preferences->firstWhere('key', $key->value)?->value;
    }

    private function writePreference(PreferenceKey $key, Visibility|Surface|ComposeEditor|PushDelivery|Autoplay|RowActionsHint|FirstStepsCard|LookBackPosts|ClassicAdminBar $value): void
    {
        $this->preferences()->updateOrCreate(
            ['key' => $key->value],
            ['value' => $key->encode($value)],
        );
        $this->unsetRelation('preferences');
    }

    /** @return HasMany<MemberNotificationSetting, $this> */
    public function notificationSettings(): HasMany
    {
        return $this->hasMany(MemberNotificationSetting::class, 'member_id');
    }

    public function wantsNotification(NotificationKind $kind, NotificationChannel $channel): bool
    {
        return $this->notificationSetting($kind, $channel)?->is_enabled ?? $kind->defaultEnabled($channel);
    }

    /** Not the notification settings: a queued notification has its channels already, and would read them again for each job. */
    public function getQueueableRelations(): array
    {
        return array_values(array_diff(parent::getQueueableRelations(), ['notificationSettings']));
    }

    public function hasNotificationSetting(NotificationKind $kind, NotificationChannel $channel): bool
    {
        return $this->notificationSetting($kind, $channel) !== null;
    }

    private function notificationSetting(NotificationKind $kind, NotificationChannel $channel): ?MemberNotificationSetting
    {
        return $this->notificationSettings
            ->first(fn (MemberNotificationSetting $row): bool => $row->kind === $kind->value && $row->channel === $channel->value);
    }

    /**
     * Where the default is a site setting, a value the member did not change is not stored as a choice
     * (docs/internals/notifications.md, "The per-member catalog").
     */
    public function setNotificationSetting(NotificationKind $kind, NotificationChannel $channel, bool $enabled): void
    {
        $keys = ['kind' => $kind->value, 'channel' => $channel->value];

        if (! $kind->hasSiteDefault($channel)) {
            $this->notificationSettings()->updateOrCreate($keys, ['is_enabled' => $enabled]);
        } elseif ($kind->keepsChoiceEqualToSiteDefault()) {
            if (! $this->hasNotificationSetting($kind, $channel) && $enabled === $kind->defaultEnabled($channel)) {
                return;
            }
            $this->notificationSettings()->updateOrCreate($keys, ['is_enabled' => $enabled]);
            // "Friends only" is the pair's two values together, so one half must not go on following the site.
            foreach ($kind->pairedKinds() as $other) {
                $this->notificationSettings()->firstOrCreate(
                    ['kind' => $other->value, 'channel' => $channel->value],
                    ['is_enabled' => $other->defaultEnabled($channel)],
                );
            }
        } elseif ($enabled === $kind->defaultEnabled($channel)) {
            $this->notificationSettings()->where($keys)->delete();
        } else {
            $this->notificationSettings()->updateOrCreate($keys, ['is_enabled' => $enabled]);
        }

        $this->unsetRelation('notificationSettings');
    }

    /**
     * One per member, enforced by the `member_images.member_id` unique key.
     *
     * @return HasOne<MemberImage, $this>
     */
    public function avatar(): HasOne
    {
        return $this->hasOne(MemberImage::class, 'member_id');
    }

    /** The avatar to draw: the row in hand is the one FilePolicy would otherwise read again to sign its URL. */
    public function avatarFile(): ?File
    {
        $file = $this->avatar?->file;

        if ($file !== null) {
            app(FileOwners::class)->note($this);
        }

        return $file;
    }

    /**
     * One per member, enforced by the `member_covers.member_id` unique key.
     *
     * @return HasOne<MemberCover, $this>
     */
    public function cover(): HasOne
    {
        return $this->hasOne(MemberCover::class, 'member_id');
    }

    /**
     * @return BelongsTo<Member, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(self::class, 'owner_member_id');
    }

    /**
     * @return HasMany<Member, $this>
     */
    public function aiAccounts(): HasMany
    {
        return $this->hasMany(self::class, 'owner_member_id');
    }

    /**
     * An AI account is exactly a member with an owner. Nothing is inferred from a missing email:
     * an address-less member is an ordinary member that cannot log in, not an AI account.
     */
    public function isAiAccount(): bool
    {
        return $this->owner_member_id !== null;
    }

    /** What the account wrote, its owner may delete where they can see it (docs/internals/mcp.md, "Running a bot member"). */
    public function isOwnerOf(?self $account): bool
    {
        return $account?->owner_member_id !== null && (int) $account->owner_member_id === (int) $this->getKey();
    }

    /** Whether an administrator lets this AI account propose to them (docs/internals/ai-proposals.md, "Who proposes"). */
    public function mayPropose(ProposalLeave $about): bool
    {
        return $this->isAiAccount() && $this->getAttribute($about->value) !== null;
    }

    /** Written only under this row's lock (docs/internals/administrators.md, "Locks"). */
    public function isAdministrator(): bool
    {
        return $this->admin_granted_at !== null;
    }

    /** Asked on every admin-realm request (docs/internals/administrators.md, "The admin panel"). */
    public function canAccessAdmin(): bool
    {
        return $this->isAdministrator() && ! $this->is_login_rejected && ! $this->isAiAccount();
    }
}
