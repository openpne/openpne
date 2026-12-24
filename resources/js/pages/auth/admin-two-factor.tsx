import { Head } from '@inertiajs/react';
import { ActionLink } from '@/components/ui/action-link';
import { AuthLayout } from '@/layouts/auth-layout';
import { useT } from '@/lib/i18n';

type Props = { passkeyUrl: string; appUrl: string };

export default function AdminTwoFactor({ passkeyUrl, appUrl }: Props) {
    const t = useT();

    return (
        <AuthLayout title={t('Admin panel')}>
            <Head title={t('Admin panel')} />

            <p className="text-sm">
                {t('This site opens the admin panel only to administrators with two-factor authentication. Set up a passkey or an authenticator app first.')}
            </p>
            <p className="text-sm text-muted-foreground">{t('Once you have set it up and saved your recovery codes, open the admin panel again.')}</p>

            <div className="flex flex-col gap-3">
                <ActionLink href={passkeyUrl}>{t('Add a passkey')}</ActionLink>
                <ActionLink href={appUrl} variant="outline">
                    {t('Set up the authenticator app')}
                </ActionLink>
                <ActionLink href="/" variant="link">
                    {t('Back to the site')}
                </ActionLink>
            </div>
        </AuthLayout>
    );
}
