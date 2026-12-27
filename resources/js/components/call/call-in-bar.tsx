import { usePage } from '@inertiajs/react';
import { Phone } from 'lucide-react';
import { BAR_CONTROL } from '@/components/nav-drawer';
import { Button } from '@/components/ui/button';
import { Tip } from '@/components/ui/tooltip';
import { useCall, useOfferedCall } from '@/lib/call/use-call';
import { useT } from '@/lib/i18n';
import type { PageProps } from '@/types';
import { useEnterCall } from './ask';

/** Starts a call from the bar over a talk. Gone while there is one, which the call bar below shows. */
export function CallInBar({ look }: { look: 'phone' | 'desk' }) {
    const t = useT();
    const { group, call: people } = usePage<PageProps & { group: { id: number; name: string }; call?: unknown[] | null }>().props;
    const { status, group: mine } = useCall();
    const offered = useOfferedCall();
    const enter = useEnterCall();

    if (people == null || offered !== null || (status !== 'none' && mine?.id === group.id)) {
        return null;
    }
    const start = () => void enter({ id: group.id, name: group.name }, true);

    return look === 'phone' ? (
        <Tip label={t('Start a call')}>
            <button type="button" onClick={start} className={BAR_CONTROL}>
                <Phone className="size-6" aria-hidden />
            </button>
        </Tip>
    ) : (
        <Button variant="ghost" tone="muted" size="sm" className="min-h-8" onClick={start}>
            <Phone className="size-4" aria-hidden />
            {t('Start a call')}
        </Button>
    );
}
