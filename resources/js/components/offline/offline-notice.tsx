import { router, usePage } from '@inertiajs/react';
import { CloudOff } from 'lucide-react';
import { useEffect } from 'react';
import { WaitingMessage } from '@/components/offline/waiting-message';
import { Heading } from '@/components/ui/heading';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';
import { sendsWithoutPage } from '@/lib/offline/device';
import { useOutbox } from '@/lib/offline/outbox';
import { useDateFormat } from '@/lib/use-date-format';
import type { PageProps } from '@/types';

/** Over a page drawn from what this device keeps, and over any page while a message needs its author. */
export function OfflineNotice({ page }: { page: boolean }) {
    const t = useT();
    const date = useDateFormat();
    const keptAt = usePage<PageProps>().props.keptAt;
    const stuck = useOutbox().filter((item) => item.state !== 'waiting');

    useEffect(() => {
        if (keptAt === undefined || !page) {
            return;
        }
        const again = () => router.reload();
        window.addEventListener('online', again);

        return () => window.removeEventListener('online', again);
    }, [keptAt, page]);

    if (!page) {
        return null;
    }

    return (
        <>
            {keptAt !== undefined && (
                <p role="status" className="flex items-start gap-2 rounded-md border border-border bg-muted px-4 py-2 text-sm">
                    <CloudOff className="mt-0.5 size-4 shrink-0" aria-hidden />
                    <span>
                        {t('No connection, or a weak one. You see what this device had at :at.', { at: date.listStamp(keptAt) })}
                    </span>
                </p>
            )}
            {stuck.length > 0 && (
                <Panel>
                    <Heading as="h2" variant="minor" className="mb-3">{t('Messages not sent')}</Heading>
                    <ul className="space-y-4">
                        {stuck.map((item) => (
                            <li key={item.key} className="space-y-1">
                                <p className="truncate text-sm text-muted-foreground">{item.groupName}</p>
                                <WaitingMessage item={item} />
                            </li>
                        ))}
                    </ul>
                </Panel>
            )}
        </>
    );
}

/** Over the composer of a talk or a conversation, where its reader looks. `at` is when the device last heard from the site. */
export function OfflineLine({ at, sendsLater = true }: { at: string | null; sendsLater?: boolean }) {
    const t = useT();
    const date = useDateFormat();

    return (
        <p role="status" className="flex items-start gap-1.5 pb-2 text-xs text-muted-foreground">
            <CloudOff className="mt-0.5 size-3.5 shrink-0" aria-hidden />
            <span>
                {at === null ? t('No connection.') : t('No connection. You see what there was at :at.', { at: date.listStamp(at) })}
                {sendsLater && (
                    <span className="block">
                        {sendsWithoutPage() ? t('What you write is sent once you are connected.') : t('What you write is sent when you open this site with a connection.')}
                    </span>
                )}
            </span>
        </p>
    );
}
