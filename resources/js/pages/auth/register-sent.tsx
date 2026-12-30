import { Head, Link, usePage } from '@inertiajs/react';
import { AuthLayout } from '@/layouts/auth-layout';
import { useT } from '@/lib/i18n';
import type { PageProps } from '@/types';

export default function RegisterSent() {
    const t = useT();
    // The address as typed, so that a slip shows; null on a reload.
    const { email, externalOnly } = usePage<PageProps & { email: string | null }>().props;
    const title = t('Register');

    return (
        <AuthLayout title={title}>
            <Head title={title} />

            <p className="text-sm break-words text-foreground">
                {email === null ? t('We sent you a registration link.') : t('We sent a registration link to :email.', { email })}
            </p>
            <p className="text-sm text-muted-foreground">
                {t('Open the link in the mail to begin your registration.')}
            </p>
            {/* Enumeration-safe hint: an already-registered address sees this same screen but is not
                mailed, so point that user at sign-in / password reset. */}
            <p className="text-sm text-muted-foreground">
                {externalOnly ? t('If no email arrives, this address may already be registered. Try signing in.') : t('If no email arrives, this address may already be registered. Try signing in, or reset your password.')}
            </p>

            <p className="text-center text-sm text-muted-foreground">
                <Link href="/login" className="underline">
                    {t('Back to login')}
                </Link>
            </p>
        </AuthLayout>
    );
}
