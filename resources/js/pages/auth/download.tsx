import { Head, Link, useRemember } from '@inertiajs/react';
import { useEffect } from 'react';
import { buttonVariants } from '@/components/ui/button';
import { AuthLayout } from '@/layouts/auth-layout';
import { handsFilesOver } from '@/lib/file-hand-over';
import { useT } from '@/lib/i18n';

/**
 * Where signing in ends for a guest who followed a link to a file: the browser saves the file and stays on
 * the page it was on, which would otherwise be the login form. `start` is true for the first load only.
 */
export default function Download({ url, fileName, start }: { url: string; fileName: string; start: boolean }) {
    const t = useT();
    const title = t('Download');
    // Kept in the history entry, so coming back to this page does not save the file again.
    const [started, setStarted] = useRemember(false, 'download-started');

    useEffect(() => {
        if (start && !started && !handsFilesOver()) {
            setStarted(true);
            window.location.assign(url);
        }
    }, [start, started, setStarted, url]);

    return (
        <AuthLayout title={title}>
            <Head title={title} />
            <p className="text-sm break-words">{t('You are logged in, and ":name" is being downloaded. If nothing happens, press "Download".', { name: fileName })}</p>
            <div className="flex flex-wrap justify-center gap-3">
                <a href={url} className={buttonVariants({ variant: 'outline' })}>
                    {t('Download')}
                </a>
                <Link href="/" className={buttonVariants({ variant: 'default' })}>
                    {t('Home')}
                </Link>
            </div>
        </AuthLayout>
    );
}
