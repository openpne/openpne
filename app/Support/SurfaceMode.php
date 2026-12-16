<?php

declare(strict_types=1);

namespace App\Support;

/**
 * One value for whether each surface is served and which one an undecided viewer gets, so a
 * default surface under a single-surface mode cannot be stored. The upgrade establishes classic_default.
 */
enum SurfaceMode: string
{
    /** Modern only — Classic is not served and its admin/member surfaces are hidden. */
    case ModernOnly = 'modern_only';

    /** Classic only — Modern is not served, a phone client included, and its admin/member surfaces are hidden. */
    case ClassicOnly = 'classic_only';

    /** Classic and Modern coexist; an undecided viewer gets Classic (the OpenPNE 3 → 4 default). */
    case ClassicDefault = 'classic_default';

    /** Classic and Modern coexist; an undecided viewer gets Modern. */
    case ModernDefault = 'modern_default';

    /** Whether the Classic surface is served at all. Only modern_only turns it off. */
    public function classicAvailable(): bool
    {
        return $this !== self::ModernOnly;
    }

    /** Whether the Modern surface is served at all. Only classic_only turns it off. */
    public function modernAvailable(): bool
    {
        return $this !== self::ClassicOnly;
    }

    /** Whether both surfaces are served, which is when a member has a surface to choose. */
    public function coexists(): bool
    {
        return $this->classicAvailable() && $this->modernAvailable();
    }

    /** The surface an undecided viewer gets on a canonical route; under a single-surface mode, that mode's one surface. */
    public function defaultSurface(): Surface
    {
        return $this->modernAvailable() && $this !== self::ClassicDefault ? Surface::Modern : Surface::Classic;
    }

    /** Option label key for the admin surface mode picker, translated via __(). */
    public function label(): string
    {
        return match ($this) {
            self::ClassicDefault => 'Classic and Modern, Classic by default',
            self::ModernDefault => 'Classic and Modern, Modern by default',
            self::ModernOnly => 'Modern only',
            self::ClassicOnly => 'Classic only',
        };
    }

    /** Option description key for the admin surface mode picker, translated via __(). */
    public function description(): string
    {
        return match ($this) {
            self::ClassicDefault => 'Members can choose in their settings how the site looks on a computer. Visitors and members who have not chosen get Classic on a computer. Phones always get Modern.',
            self::ModernDefault => 'Members can choose in their settings how the site looks on a computer. Visitors and members who have not chosen get Modern on a computer too. Phones always get Modern.',
            self::ModernOnly => 'Everyone gets Modern on every device, and members cannot switch. The Appearance (Classic) screens are hidden.',
            self::ClassicOnly => 'Everyone gets Classic, on a phone too, and members cannot switch. Pages only Modern has (What happened, the dashboard, chat conversations and others) are not shown, and devices can no longer be added to or removed from push notifications in the notification settings. The Login page settings and Home & notice settings are hidden.',
        };
    }

    /**
     * What switching from $from to this mode does, as keys translated via __(), shown before the switch.
     *
     * @return list<string>
     */
    public function switchNotes(self $from): array
    {
        $notes = match (true) {
            $from->coexists() && ! $this->coexists() => ['The look each member chose is kept, and applies again once both are shown.'],
            ! $from->coexists() && $this->coexists() => ['The look each member chose before applies again.'],
            $from->coexists() && $this->coexists() => ['Members who switched their look keep it. What visitors and the other members see on a computer changes; phones stay on Modern.'],
            default => [],
        };

        if ($from->classicAvailable() && ! $this->classicAvailable()) {
            $notes[] = 'The Classic settings (theme, gadgets, custom CSS, HTML insertion, banners, navigation) are kept and apply as before once Classic is shown again. The reply link settings under %Community% settings > %Topics% and events are hidden too.';
        }
        if ($from->modernAvailable() && ! $this->modernAvailable()) {
            $notes[] = 'The Login page settings, the Home & notice settings and the Modern logo under Logo & color settings are kept and apply as before once Modern is shown again. Devices can no longer be added to or removed from push notifications in the notification settings; devices already added keep receiving them. A saved link to a page only Modern has does not open while the site is Classic only.';
        }

        $notes[] = 'Pages already open take on the new surface mode when reloaded.';
        $notes[] = 'You can switch back at any time.';

        return $notes;
    }

    /**
     * Read by the i18n:check gates: every string here reaches __() through a variable, so the code
     * scanner never sees it.
     *
     * @return list<string>
     */
    public static function sourceStrings(): array
    {
        $strings = [];
        foreach (self::cases() as $mode) {
            $strings[] = $mode->label();
            $strings[] = $mode->description();
            foreach (self::cases() as $from) {
                array_push($strings, ...$mode->switchNotes($from));
            }
        }

        return array_values(array_unique($strings));
    }

    /** @return list<string> */
    public static function coverageStrings(): array
    {
        return self::sourceStrings();
    }
}
