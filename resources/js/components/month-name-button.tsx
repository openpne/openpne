import { ChevronDown } from 'lucide-react';
import type { ReactNode, Ref } from 'react';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';

interface Props {
    /** The name of the month being read. */
    children: ReactNode;
    open: boolean;
    /** The id of the grid of months it opens. */
    controls: string;
    busy?: boolean;
    onPress: () => void;
    ref?: Ref<HTMLButtonElement>;
}

/** The name of the month being read, which opens the grid of months. Stands in the heading. */
export function MonthNameButton({ children, open, controls, busy, onPress, ref }: Props) {
    const t = useT();

    return (
        <button
            ref={ref}
            type="button"
            onClick={onPress}
            aria-expanded={open}
            aria-controls={open ? controls : undefined}
            aria-busy={busy}
            className="inline-flex min-h-11 items-center gap-1 rounded px-1 hover:bg-muted/40"
        >
            {children}
            <span className="sr-only">{t('Jump to a month')}</span>
            <ChevronDown className={cn('size-4 shrink-0 text-muted-foreground transition-transform', open && 'rotate-180')} aria-hidden />
        </button>
    );
}
