import { Head, Link, router } from '@inertiajs/react';
import { CloudOff } from 'lucide-react';
import { useEffect } from 'react';
import { buttonVariants } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';
import { Panel } from '@/components/ui/surface';
import { useT } from '@/lib/i18n';

/** Drawn by the worker (public/sw-offline.js) at the address of a page this device does not hold. The site never sends it. */
export default function OfflineMissing() {
    const t = useT();
    useEffect(() => {
        const again = () => router.reload();
        window.addEventListener('online', again);

        return () => window.removeEventListener('online', again);
    }, []);

    return (
        <Panel>
            <Head title={t('This page is not on this device')} />
            <div className="flex flex-col items-center gap-4 py-8 text-center">
                <CloudOff className="size-8 text-muted-foreground" aria-hidden />
                <Heading as="h1">{t('This page is not on this device')}</Heading>
                <p className="text-sm text-muted-foreground">{t('There is no connection. It opens by itself once there is one.')}</p>
                <Link href="/" className={buttonVariants({ variant: 'outline' })}>
                    {t('Home')}
                </Link>
            </div>
        </Panel>
    );
}
