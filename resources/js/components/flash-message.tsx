import { CircleAlert, CircleCheck } from 'lucide-react';
import type { ReactNode } from 'react';

export type FlashVariant = 'success' | 'error';

// The tint carries the status hue and the icon says it without color. Both stay text-foreground, as a
// mid success/destructive color on its own /10 tint fails AA.
const variantClass: Record<FlashVariant, string> = {
    success: 'border-success/30 bg-success/10',
    error: 'border-destructive/30 bg-destructive-tint/10',
};

type Props = {
    children: ReactNode;
    variant?: FlashVariant;
};

export function FlashMessage({ children, variant = 'success' }: Props) {
    const Icon = variant === 'error' ? CircleAlert : CircleCheck;

    return (
        <div
            className={`flex flex-wrap items-start gap-x-2 rounded-md border px-4 py-2 text-sm text-foreground ${variantClass[variant]}`}
            role={variant === 'error' ? 'alert' : 'status'}
        >
            <Icon className="mt-0.5 size-4 shrink-0" aria-hidden />
            {/* Under the icon rather than beside it where doubled text leaves too little room. */}
            <div className="min-w-0 flex-1 basis-[8em] wrap-anywhere">{children}</div>
        </div>
    );
}
