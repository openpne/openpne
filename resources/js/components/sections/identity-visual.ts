/**
 * The white-text-safe half of the member avatar palette (app/Support/AvatarColor), picked by name
 * hash so an entity keeps its color between visits. Scoped to these surfaces on purpose: the shipped
 * InitialBadge stays achromatic for an unchosen color.
 */
const DEEP_PALETTE = ['#dc2626', '#c2410c', '#a16207', '#15803d', '#0e7490', '#2563eb', '#7c3aed', '#db2777'];

export function derivedIdentityColor(name: string): string {
    let hash = 0;
    for (const ch of name) {
        hash = (hash * 31 + (ch.codePointAt(0) ?? 0)) >>> 0;
    }

    // The index is always in range; the fallback satisfies noUncheckedIndexedAccess.
    return DEEP_PALETTE[hash % DEEP_PALETTE.length] ?? '#2563eb';
}

/** Deep enough for white text over it. */
export function coverGradientStops(hex: string): { from: string; to: string } {
    return { from: `${hex}b8`, to: hex };
}

/** A tint of the card it stands in, for a header that nothing is written on. */
export function paleCoverGradientStops(hex: string): { from: string; to: string } {
    return { from: `color-mix(in oklab, ${hex} 22%, var(--card))`, to: `color-mix(in oklab, ${hex} 34%, var(--card))` };
}
