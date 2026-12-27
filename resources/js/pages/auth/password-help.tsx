import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { NewPasswordFields } from '@/components/new-password-fields';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { AuthLayout } from '@/layouts/auth-layout';
import { useT } from '@/lib/i18n';

export default function PasswordHelp({ mail }: { mail: boolean }) {
    const t = useT();
    const { data, setData, post, processing, errors } = useForm({ login: '', code: '', password: '', password_confirmation: '' });
    const title = t('Reset your password');

    return (
        <AuthLayout title={title}>
            <Head title={title} />
            <p className="text-sm text-muted-foreground">{t('Use the password reset code you wrote down.')}</p>
            <form
                className="space-y-4"
                onSubmit={(e: FormEvent) => {
                    e.preventDefault();
                    post('/password-help/code');
                }}
            >
                <Field label={mail ? t('Login ID') : t('Email or login ID')} htmlFor="login" error={errors.login}>
                    <Input id="login" autoComplete="username" autoCapitalize="none" spellCheck={false} autoFocus required value={data.login} onChange={(e) => setData('login', e.target.value)} />
                </Field>
                <Field label={t('Password reset code')} htmlFor="code" error={errors.code}>
                    <Input id="code" autoComplete="off" autoCapitalize="characters" spellCheck={false} placeholder="XXXX-XXXX-XXXX-XXXX" required value={data.code} onChange={(e) => setData('code', e.target.value)} />
                </Field>
                <NewPasswordFields data={data} setData={setData} error={errors.password} />
                <Button type="submit" loading={processing} className="w-full">
                    {t('Reset Password')}
                </Button>
            </form>
            <p className="text-sm text-muted-foreground">{t('Without the code, please ask whoever runs this site.')}</p>
            <p className="flex flex-col items-center gap-2 text-sm">
                {mail && (
                    <Link href="/forgot-password" className="text-link hover:underline">
                        {t('If you registered with an email address')}
                    </Link>
                )}
                <Link href="/login" className="text-link hover:underline">
                    {t('Back to login')}
                </Link>
            </p>
        </AuthLayout>
    );
}
