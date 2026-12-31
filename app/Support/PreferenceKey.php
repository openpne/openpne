<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * The closed registry of per-member preferences in `member_preferences` (docs/internals/member-preferences.md, "The typed registry").
 */
enum PreferenceKey: string
{
    /** Default audience pre-selected on the new-diary form (OpenPNE 3 MemberConfigDiaryForm). */
    case DiaryDefaultVisibility = 'diary_default_visibility';

    /** Who may see the age derived from the birthday profile field (independent of that field). */
    case AgeVisibility = 'age_visibility';

    /** The member's durable Classic/Modern surface choice; absent = follow the install's default surface. */
    case PreferredSurface = 'preferred_surface';

    /** Which input method the Modern compose forms open with (App\Support\ComposeEditor); default Rich. */
    case ComposeEditor = 'compose_editor';

    /** Whether the member's subscribed devices are nudged by web push (App\Support\PushDelivery). */
    case PushDelivery = 'push_delivery';

    /** Whether pictures that animate play on their own in Modern feeds (App\Support\Autoplay); default On. */
    case AutoplayAnimations = 'autoplay_animations';

    /** Whether the first-use hint for a row's actions is still to be shown (App\Support\RowActionsHint); default Shown. */
    case RowActionsHint = 'row_actions_hint';

    /** Whether a new member's home still offers what to do first (App\Support\FirstStepsCard); default Shown. */
    case FirstSteps = 'first_steps';

    /** Whether what the member wrote may be in the review of a year (App\Support\LookBackPosts); default Shown. */
    case LookBack = 'look_back';

    /** Whether an administrator's Classic pages carry the administrator's bar (App\Support\ClassicAdminBar); default Shown. */
    case ClassicAdminBar = 'classic_admin_bar';

    /**
     * Value used when the member has no stored row (an absent row means "follow this default").
     * Visibility keys carry a concrete fallback; PreferredSurface is tri-state, so its default is
     * null — "no member choice, defer to SurfaceResolver's mode default".
     */
    public function default(): Visibility|Surface|ComposeEditor|PushDelivery|Autoplay|RowActionsHint|FirstStepsCard|LookBackPosts|ClassicAdminBar|null
    {
        return match ($this) {
            self::DiaryDefaultVisibility => Visibility::Members,
            // Fail-closed, matching OpenPNE 3 Member::getAge() (PUBLIC_FLAG_PRIVATE fallback).
            self::AgeVisibility => Visibility::Private,
            self::PreferredSurface => null,
            self::ComposeEditor => ComposeEditor::Rich,
            // Subscribing a device is the consent; this key only pauses it afterwards.
            self::PushDelivery => PushDelivery::Enabled,
            self::AutoplayAnimations => Autoplay::On,
            self::RowActionsHint => RowActionsHint::Shown,
            self::FirstSteps => FirstStepsCard::Shown,
            self::LookBack => LookBackPosts::Shown,
            self::ClassicAdminBar => ClassicAdminBar::Shown,
        };
    }

    /** Decode the stored string `value` to the typed value; an absent/invalid value is the default. */
    public function decode(?string $value): Visibility|Surface|ComposeEditor|PushDelivery|Autoplay|RowActionsHint|FirstStepsCard|LookBackPosts|ClassicAdminBar|null
    {
        return match ($this) {
            self::DiaryDefaultVisibility, self::AgeVisibility => $this->decodeVisibility($value),
            self::PreferredSurface => $value === null ? null : Surface::tryFrom($value),
            // Fail-closed to the default: a corrupt row reads as Rich, never null (this key is not tri-state).
            self::ComposeEditor => $value === null ? ComposeEditor::Rich : (ComposeEditor::tryFrom($value) ?? ComposeEditor::Rich),
            self::PushDelivery => $value === null ? PushDelivery::Enabled : (PushDelivery::tryFrom($value) ?? PushDelivery::Enabled),
            // A corrupt row reads Off, not the default: motion nobody chose is the side to fail to.
            self::AutoplayAnimations => $value === null ? Autoplay::On : (Autoplay::tryFrom($value) ?? Autoplay::Off),
            // A corrupt row shows the hint once more: the only value ever written is Dismissed.
            self::RowActionsHint => $value === null ? RowActionsHint::Shown : (RowActionsHint::tryFrom($value) ?? RowActionsHint::Shown),
            self::FirstSteps => $value === null ? FirstStepsCard::Shown : (FirstStepsCard::tryFrom($value) ?? FirstStepsCard::Shown),
            // A corrupt row reads as left out: nothing comes back that its author may have refused.
            self::LookBack => $value === null ? LookBackPosts::Shown : (LookBackPosts::tryFrom($value) ?? LookBackPosts::LeftOut),
            self::ClassicAdminBar => $value === null ? ClassicAdminBar::Shown : (ClassicAdminBar::tryFrom($value) ?? ClassicAdminBar::Shown),
        };
    }

    /** Encode a typed value to the stored string `value`. */
    public function encode(Visibility|Surface|ComposeEditor|PushDelivery|Autoplay|RowActionsHint|FirstStepsCard|LookBackPosts|ClassicAdminBar $value): string
    {
        return (string) $value->value;
    }

    /** Validate and coerce an incoming Visibility value (e.g. from a form) to this key's typed value. */
    public function coerce(Visibility|int|string $value): Visibility
    {
        if ($value instanceof Visibility) {
            return $value;
        }

        // Reject non-digit strings rather than letting `(int) 'foo' === 0` slip through as Open.
        $int = is_string($value) ? (ctype_digit($value) ? (int) $value : null) : $value;
        $visibility = $int === null ? null : Visibility::tryFrom($int);
        if ($visibility === null) {
            throw new InvalidArgumentException("Invalid value for preference {$this->value}: ".var_export($value, true));
        }

        return $visibility;
    }

    private function decodeVisibility(?string $value): Visibility
    {
        $default = $this->default();
        assert($default instanceof Visibility);

        // ctype_digit guards against PHP's fail-open `(int) 'foo' === 0 === Open`: a non-digit
        // (corrupted row, '') must fall back to the default, never to the least-restrictive value.
        if ($value === null || ! ctype_digit($value)) {
            return $default;
        }

        return Visibility::tryFrom((int) $value) ?? $default;
    }
}
