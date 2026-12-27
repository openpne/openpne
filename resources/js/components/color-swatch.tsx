import { Check } from 'lucide-react';
import type { CSSProperties } from 'react';
import { pickReadableTextColor } from '@/lib/identity-mark';
import { cn } from '@/lib/utils';

/** A real radio (arrow-key group navigation) behind a colored disc, with a checkmark so it never
 *  reads by color alone. The width is the caller's where nine or so have to stand in a phone's row. */
export function ColorSwatch({ name, checked, onSelect, ariaLabel, hex, className = 'size-11' }: { name: string; checked: boolean; onSelect: () => void; ariaLabel: string; hex: string | null; className?: string }) {
    return (
        <label
            className={cn(
                'relative inline-flex forced-color-adjust-none cursor-pointer items-center justify-center rounded-full',
                hex === null ? 'bg-initials' : 'bg-(--swatch-color)',
                checked && 'ring-2 ring-selected ring-offset-2 ring-offset-card',
                'has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ring has-[:focus-visible]:ring-offset-2 has-[:focus-visible]:ring-offset-card',
                className,
            )}
            style={hex ? ({ '--swatch-color': hex } as CSSProperties) : undefined}
        >
            <input type="radio" name={name} className="sr-only" checked={checked} onChange={onSelect} aria-label={ariaLabel} />
            {checked && <Check aria-hidden className={cn('h-auto w-1/2', hex ? pickReadableTextColor(hex) : 'text-initials-foreground')} strokeWidth={3} />}
        </label>
    );
}
