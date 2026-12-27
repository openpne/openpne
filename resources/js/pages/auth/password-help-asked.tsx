import { Head, Link, router, useForm } from '@inertiajs/react';
import { useEffect, type FormEvent } from 'react';
import { NewPasswordFields } from '@/components/new-password-fields';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { AuthLayout } from '@/layouts/auth-layout';
import { useT } from '@/lib/i18n';
import { useDateFormat } from '@/lib/use-date-format';

interface Props {
    state: 'asking' | 'waiting' | 'ready' | 'stopped' | 'over';
    typed: string | null;
    digits: string | null;
    usableAt: string | null;
    loginName: string | null;
    action: string;
}

export default function PasswordHelpAsked({ state, typed, digits, usableAt, loginName, action }: Props) {
    const t = useT();
    const { absolute } = useDateFormat();
    const { data, setData, post, processing, errors } = useForm({ password: '', password_confirmation: '' });
    const waits = state === 'asking' || state === 'waiting';

    useEffect(() => {
        if (!waits) return;
        const look = () => {
            if (document.visibilityState === 'visible') {
                router.reload();
            }
        };
        const timer = window.setInterval(look, state === 'asking' ? 5000 : 15000);
        document.addEventListener('visibilitychange', look);

        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', look);
        };
    }, [waits, state]);

    const title = t('Reset your password');

    return (
        <AuthLayout title={title}>
            <Head title={title} />
            <div aria-live="polite" className="space-y-4 text-sm text-foreground">
                {state === 'asking' && (
                    <>
                        <p>{t('Read this number to your helper, in person or by phone. Do not send it in a message.')}</p>
                        {typed && <p className="text-muted-foreground wrap-anywhere">{t('You typed: :name', { name: typed })}</p>}
                        <p className="text-center font-mono text-4xl tracking-widest">{digits}</p>
                        <p>{t('They enter it on the site, under Settings, "If you forget your password".')}</p>
                        <p className="text-muted-foreground">{t('Keep this page open. Once they have entered it, you set a new password here. The number works for 15 minutes.')}</p>
                    </>
                )}
                {state === 'waiting' && (
                    <>
                        <p>{t('Your helper has confirmed that it is you. You can set a new password on this page from :time.', { time: usableAt ? absolute(usableAt) : '' })}</p>
                        <p>{t('You may still be signed in on another device. If you have it, press "It is me" there and you need not wait.')}</p>
                        <p className="text-muted-foreground">{t('Otherwise bookmark this page and come back within 24 hours after that time.')}</p>
                    </>
                )}
                {state === 'ready' && <p>{t('Your helper has confirmed that it is you. Set a new password.')}</p>}
                {state === 'stopped' && <p>{t('This request was stopped.')}</p>}
                {state === 'over' && <p>{t('This page can no longer be used. Please start again.')}</p>}
            </div>
            {state === 'ready' && (
                <form
                    className="space-y-4"
                    onSubmit={(e: FormEvent) => {
                        e.preventDefault();
                        post(action);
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
            )}
            <p className="text-center text-sm">
                <Link href={waits || state === 'ready' ? '/login' : '/password-help'} className="text-link hover:underline">
                    {waits || state === 'ready' ? t('Back to login') : t('Start again')}
                </Link>
            </p>
        </AuthLayout>
    );
}
