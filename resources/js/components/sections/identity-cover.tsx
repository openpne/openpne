import type { CSSProperties, ReactNode } from 'react';
import { cn } from '@/lib/utils';
import { coverGradientStops, paleCoverGradientStops } from './identity-visual';

type Props = { hex: string; pale?: boolean; as?: 'div' | 'span'; className?: string; children?: ReactNode };

export function IdentityCover({ hex, pale = false, as: Tag = 'div', className, children }: Props) {
    const cover = pale ? paleCoverGradientStops(hex) : coverGradientStops(hex);

    return (
        <Tag
            aria-hidden
            className={cn('bg-linear-135 from-(--cover-from) to-(--cover-to)', className)}
            style={{ '--cover-from': cover.from, '--cover-to': cover.to } as CSSProperties}
        >
            {children}
        </Tag>
    );
}
