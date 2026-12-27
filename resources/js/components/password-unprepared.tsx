import { Link, usePage } from '@inertiajs/react';
import { buttonVariants } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';
import { useT } from '@/lib/i18n';
import type { PageProps } from '@/types';

export function PasswordUnprepared() {
    const t = useT();
    if (!usePage<PageProps>().props.passwordUnprepared) {
        return null;
    }

    return (
        <section aria-label={t('Prepare for a forgotten password')} className="space-y-3 rounded-md border border-border bg-card px-4 py-3 text-sm text-foreground wrap-anywhere">
            <Heading as="h2" variant="minor">{t('Prepare for a forgotten password')}</Heading>
            <p>{t('No mail reaches you from this site. Without a password reset code or a helper you could not set a new password by yourself.')}</p>
            <Link href="/member/config/password-help" className={buttonVariants({ size: 'sm' })}>
                {t('Prepare now')}
            </Link>
        </section>
    );
}
