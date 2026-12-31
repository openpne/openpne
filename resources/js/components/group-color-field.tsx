import { useId } from 'react';
import { ColorSwatch } from '@/components/color-swatch';
import { CommunityImage } from '@/components/community-image';
import { IdentityCover } from '@/components/sections/identity-cover';
import { groupColor, IDENTITY_COLOR_LABELS, IDENTITY_COLOR_NAMES, IDENTITY_COLORS, type IdentityColor } from '@/components/sections/identity-visual';
import { useT } from '@/lib/i18n';

/** The group's color, with its header and badge as they would be without pictures. */
export function GroupColorField({ name, value, onChange, error }: { name: string; value: IdentityColor | null; onChange: (color: IdentityColor | null) => void; error?: string }) {
    const t = useT();
    const noteId = useId();

    return (
        <fieldset aria-describedby={noteId} className="space-y-3">
            <legend className="text-sm text-foreground">{t('Color')}</legend>
            <p id={noteId} className="text-sm text-muted-foreground">
                {t('Used for the header and the badge when they have no image, and for the %community% in the calendar.')}
            </p>

            <div aria-hidden className="max-w-sm">
                <IdentityCover pale hex={groupColor({ name, color: value })} className="h-16 rounded-md" />
                <span className="relative -mt-6 ml-3 block w-fit rounded-lg border-2 border-card bg-card">
                    <CommunityImage name={name} src={null} color={value} className="size-12" textClassName="text-base" decorative />
                </span>
            </div>

            <div className="grid max-w-67 grid-cols-5 gap-3 sm:max-w-123 sm:grid-cols-9">
                <ColorSwatch name="color" className="aspect-square w-full" checked={value === null} onSelect={() => onChange(null)} ariaLabel={t('None')} hex={null} />
                {IDENTITY_COLOR_NAMES.map((color) => (
                    <ColorSwatch key={color} name="color" className="aspect-square w-full" checked={value === color} onSelect={() => onChange(color)} ariaLabel={t(IDENTITY_COLOR_LABELS[color])} hex={IDENTITY_COLORS[color]} />
                ))}
            </div>
            {error && <p className="text-sm text-destructive">{error}</p>}
        </fieldset>
    );
}
