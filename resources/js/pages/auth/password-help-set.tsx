import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { NewPasswordFields } from '@/components/new-password-fields';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { AuthLayout } from '@/layouts/auth-layout';
import { useT } from '@/lib/i18n';

/** The page openpne:member:password-page prints. */
export default function PasswordHelpSet({ token, usable, loginName }: { token: string; usable: boolean; loginName: string | null }) {
    const t = useT();
    const { data, setData, post, processing, errors } = useForm({ password: '', password_confirmation: '' });
    const title = t('Reset your password');

    return (
        <AuthLayout title={title}>
            <Head title={title} />
            {usable ? (
                <form
                    className="space-y-4"
                    onSubmit={(e: FormEvent) => {
                        e.preventDefault();
                        post(`/password-help/${token}`);
                    }}
                >
                    <Field label={t('You sign in as')} htmlFor="login">
                        <Input id="login" autoComplete="username" readOnly variant="readonly" value={loginName ?? ''} />
                    </Field>
                    <NewPasswordFields data={data} setData={setData} error={errors.password} autoFocus />
                    <Button type="submit" loading={processing} className="w-full">
                        {t('Reset Password')}
                    </Button>
                </form>
            ) : (
                <p className="text-sm text-foreground">{t('This page can no longer be used. Please ask whoever runs this site for a new one.')}</p>
            )}
            <p className="text-center text-sm">
                <Link href="/login" className="text-link hover:underline">
                    {t('Back to login')}
                </Link>
            </p>
        </AuthLayout>
    );
}
