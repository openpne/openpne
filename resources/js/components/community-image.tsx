import { InitialBadge } from '@/components/initial-badge';
import { IDENTITY_COLORS, type IdentityColor } from '@/components/sections/identity-visual';

/** The rounded-square shape is what distinguishes a group from the circular member Avatar. */
type Props = {
    name: string;
    src: string | null;
    /** Required, so a call site that forgets it fails type-check; null is a group whose managers picked none. */
    color: IdentityColor | null;
    className?: string;
    textClassName?: string;
    /** Set when the name is already shown as adjacent text (list rows, tiles): the image becomes
     *  decorative so it isn't announced twice (avoids the image-redundant-alt a11y warning). */
    decorative?: boolean;
};

export function CommunityImage({ name, src, color, className = 'size-14', textClassName = 'text-xl', decorative = false }: Props) {
    const base = `${className} shrink-0 rounded-lg`;
    const semantics = decorative ? { 'aria-hidden': true } : { role: 'img', 'aria-label': name };

    if (src) {
        return <img src={src} alt={decorative ? '' : name} className={`${base} object-cover`} />;
    }

    return <InitialBadge name={name} color={color && IDENTITY_COLORS[color]} className={`${base} ${textClassName}`} {...semantics} />;
}
