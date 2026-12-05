import { Head } from '@inertiajs/react';
import { FlashMessage } from '@/components/flash-message';
import { AuthLayout } from '@/layouts/auth-layout';
import { useT } from '@/lib/i18n';

export default function OAuthEnded({ message }: { message: string }) {
    const t = useT();
    const title = t('Connection request');

    return (
        <AuthLayout title={title}>
            <Head title={title} />
            <FlashMessage variant="error">{message}</FlashMessage>
        </AuthLayout>
    );
}
