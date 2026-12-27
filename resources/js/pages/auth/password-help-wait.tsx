import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect, type FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { AuthLayout } from '@/layouts/auth-layout';
import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';

interface Props {
    token: string;
    state: 'asking' | 'waiting' | 'ready' | 'stopped' | 'over';
    digits: string | null;
    usableAt: string | null;
    loginId: string | null;
}

export default function PasswordHelpWait({ token, state, digits, usableAt, loginId }: Props) {
    const t = useT();
    const { absolute } = useDateFormat();
    const form = useForm({ password: '', password_confirmation: '' });
    const open = state === 'asking' || state === 'waiting';

    useEffect(() => {
        if (!open) return;
        const timer = window.setInterval(() => {
            if (document.visibilityState === 'visible') {
                router.reload();
            }
        }, state === 'asking' ? 5000 : 15000);

        return () => window.clearInterval(timer);
    }, [open, state]);

    const title = t('Reset your password');

    return (
        <AuthLayout title={title}>
            <Head title={title} />
            <div aria-live="polite" className="space-y-4">
                {state === 'asking' && (
                    <>
                        <p className="text-sm text-foreground">{t('Read this number to the member who helps with your password, in person or by phone.')}</p>
                        <p className="text-center font-mono text-4xl tracking-widest text-foreground">{digits}</p>
                        <p className="text-sm text-muted-foreground">{t('Keep this page open. When they have entered the number, you can set a new password here. The number works for 15 minutes.')}</p>
                    </>
                )}
                {state === 'waiting' && (
                    <>
                        <p className="text-sm text-foreground">{t('Your helper has confirmed it is you. You can set a new password here from :time.', { time: usableAt ? absolute(usableAt) : '' })}</p>
                        <p className="text-sm text-muted-foreground">
                            {t('You are still signed in on another device. Press "It is me" there and you need not wait. Otherwise keep this page, or bookmark it, and come back then.')}
                        </p>
                    </>
                )}
                {(state === 'stopped' || state === 'over') && (
                    <p className="text-sm text-foreground">{state === 'stopped' ? t('This request was stopped.') : t('This page can no longer be used. Please start again.')}</p>
                )}
            </div>
            {state === 'ready' && (
                <form
                    className="space-y-4"
                    onSubmit={(e: FormEvent) => {
                        e.preventDefault();
                        form.post(`/password-help/${token}`);
                    }}
                >
                    <Field label={t('Login ID')} htmlFor="login">
                        <Input id="login" autoComplete="username" readOnly variant="readonly" value={loginId ?? ''} />
                    </Field>
                    <Field label={t('New password')} htmlFor="password" error={form.errors.password}>
                        <Input id="password" type="password" autoComplete="new-password" autoFocus required value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} />
                    </Field>
                    <Field label={t('New password (confirm)')} htmlFor="password_confirmation">
                        <Input id="password_confirmation" type="password" autoComplete="new-password" required value={form.data.password_confirmation} onChange={(e) => form.setData('password_confirmation', e.target.value)} />
                    </Field>
                    <Button type="submit" loading={form.processing} className="w-full">
                        {t('Reset Password')}
                    </Button>
                </form>
            )}
            <p className="text-center text-sm">
                <Link href={open || state === 'ready' ? '/login' : '/password-help'} className="text-link hover:underline">
                    {open || state === 'ready' ? t('Back to login') : t('Start again')}
                </Link>
            </p>
        </AuthLayout>
    );
}
