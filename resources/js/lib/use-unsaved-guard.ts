import { useEffect, useEffectEvent } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { useT } from '@/lib/i18n';
import { armUnsavedGuard } from '@/lib/unsaved-guard';

/** Asks before this page is left while `unsaved` is true: what a form holds that leaving would lose. */
export function useUnsavedGuard(unsaved: boolean): void {
    const t = useT();
    const confirm = useConfirm();
    const ask = useEffectEvent((signal: AbortSignal) =>
        confirm({
            title: t('Leave this page?'),
            description: t('What you have written here has not been saved and will be lost.'),
            confirmLabel: t('Leave'),
            cancelLabel: t('Keep writing'),
            danger: true,
            signal,
        }),
    );

    useEffect(() => {
        if (!unsaved) {
            return;
        }
        // A submission under way can be answered while the question stands, and then there is nothing left to ask about.
        const settled = new AbortController();
        const disarm = armUnsavedGuard(() => ask(settled.signal));

        return () => {
            disarm();
            settled.abort();
        };
    }, [unsaved]);
}
