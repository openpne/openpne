import { Head, usePage } from '@inertiajs/react';
import { useRef } from 'react';
import { FlashMessage } from '@/components/flash-message';
import { ReauthPanel } from '@/components/reauth-dialog';
import { AuthLayout } from '@/layouts/auth-layout';
import { useT } from '@/lib/i18n';
import type { ReauthMethod, ReauthState } from '@/lib/reauth-methods';
import type { PageProps } from '@/types';

type Props = { csrfToken: string; again: boolean; reauth: ReauthState; method: ReauthMethod | null };

// A native form rather than an Inertia visit: the answer is a panel page, which must load in full.
export default function AdminEntry({ csrfToken, again, reauth, method }: Props) {
    const t = useT();
    const { errors, flash } = usePage<PageProps>().props;
    const opening = useRef(0);

    return (
        <AuthLayout title={t('Admin panel')}>
            <Head title={t('Admin panel')} />

            {flash.error && <FlashMessage variant="error">{flash.error}</FlashMessage>}
            <p className="text-sm text-muted-foreground">
                {again
                    ? t('The action you chose asks you to confirm it is you first. Once you have, you return to where you were; choose it again there.')
                    : t('Please confirm it is you before opening the admin panel.')}
            </p>

            <ReauthPanel
                purpose="admin-entry"
                state={reauth}
                opening={opening}
                action={{ url: '/member/admin-entry', method: 'post', native: { csrfToken, fields: again ? { again: '1' } : {} } }}
                initialMethod={method ?? undefined}
                initialErrors={{ current_password: errors.current_password, code: errors.code, recovery_code: errors.recovery_code }}
            />
        </AuthLayout>
    );
}
