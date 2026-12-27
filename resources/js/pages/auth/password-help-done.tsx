import { Head } from '@inertiajs/react';
import { PasswordCodeCard, useOncePasswordCode } from '@/components/password-code';
import { ActionLink } from '@/components/ui/action-link';
import { AuthLayout } from '@/layouts/auth-layout';
import { useT } from '@/lib/i18n';

export default function PasswordHelpDone() {
    const t = useT();
    const code = useOncePasswordCode();
    const title = t('Your password has been changed.');

    return (
        <AuthLayout title={title}>
            <Head title={title} />
            {code && (
                <>
                    <p className="text-sm text-foreground">{t('The code you used no longer works. Here is your new one.')}</p>
                    <PasswordCodeCard code={code} />
                </>
            )}
            <ActionLink href="/login" className="w-full">
                {code ? t('I have written it down. Go to login') : t('Sign in')}
            </ActionLink>
        </AuthLayout>
    );
}
