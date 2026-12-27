import { Check, Hourglass } from 'lucide-react';
import { useT } from '@/lib/i18n';
import type { OwnPart } from '@/pages/community/types';

/** On an event of a list: the viewer takes part in it, or waits for a place. Nothing for one they have no part in. */
export function OwnPartMark({ part }: { part: OwnPart | null | undefined }) {
    const t = useT();
    if (!part) {
        return null;
    }
    const Icon = part === 'in' ? Check : Hourglass;

    return (
        <span className="inline-flex shrink-0 items-center gap-1 rounded-full bg-tint/20 px-2 py-0.5 text-xs text-foreground">
            <Icon className="size-3" strokeWidth={2.5} aria-hidden />
            {part === 'in' ? t('Taking part') : t('Waiting list')}
        </span>
    );
}
