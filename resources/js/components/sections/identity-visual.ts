/**
 * The white-text-safe half of the member avatar palette (app/Support/AvatarColor), picked by name
 * hash so an entity keeps its color between visits. Scoped to these surfaces on purpose: the shipped
 * InitialBadge stays achromatic for an unchosen color.
 */
export const IDENTITY_COLORS = {
    red: '#dc2626',
    orange: '#c2410c',
    amber: '#a16207',
    green: '#15803d',
    teal: '#0e7490',
    blue: '#2563eb',
    violet: '#7c3aed',
    pink: '#db2777',
} as const;

export type IdentityColor = keyof typeof IDENTITY_COLORS;

export const IDENTITY_COLOR_NAMES = Object.keys(IDENTITY_COLORS) as IdentityColor[];

export function derivedIdentityColorName(name: string): IdentityColor {
    let hash = 0;
    for (const ch of name) {
        hash = (hash * 31 + (ch.codePointAt(0) ?? 0)) >>> 0;
    }

    // The index is always in range; the fallback satisfies noUncheckedIndexedAccess.
    return IDENTITY_COLOR_NAMES[hash % IDENTITY_COLOR_NAMES.length] ?? 'blue';
}

export const derivedIdentityColor = (name: string): string => IDENTITY_COLORS[derivedIdentityColorName(name)];

/** Deep enough for white text over it. */
export function coverGradientStops(hex: string): { from: string; to: string } {
    return { from: `${hex}b8`, to: hex };
}

/** A tint of the card it stands in, for a header that nothing is written on. */
export function paleCoverGradientStops(hex: string): { from: string; to: string } {
    return { from: `color-mix(in oklab, ${hex} 22%, var(--card))`, to: `color-mix(in oklab, ${hex} 34%, var(--card))` };
}
