import { Head, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { AuthLayout } from '@/layouts/auth-layout';
import { useT } from '@/lib/i18n';
import type { PageProps } from '@/types';

type Props = PageProps & { token: string; newEmail: string; adding: boolean };

// Token landing reachable logged-in or out; the change is the POST below, not this GET render, so a
// mail scanner cannot consume the token.
export default function EmailChangeConfirm() {
    const t = useT();
    const { token, newEmail, adding } = usePage<Props>().props;
    const { post, processing } = useForm({});

    function submit(e: FormEvent<HTMLFormElement>) {
        e.preventDefault();
        post(`/member/config/email/confirm/${token}`);
    }

    // The mail names the button by this.
    const title = t('Confirm email change');

    return (
        <AuthLayout title={title}>
            <Head title={title} />

            <p className="text-sm text-muted-foreground">
                {adding
                    ? t('Add :email as your email address?', { email: newEmail })
                    : t('Confirm changing your email address to :email.', { email: newEmail })}
            </p>

            <form onSubmit={submit} className="space-y-4">
                <Button type="submit" loading={processing} className="w-full">
                    {title}
                </Button>
            </form>
        </AuthLayout>
    );
}
