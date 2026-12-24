import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import '@/altcha';
import { FlashMessage } from '@/components/flash-message';
import { PasskeySignIn } from '@/components/passkey-sign-in';
import { RichBody } from '@/components/rich-body';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { AuthLayout } from '@/layouts/auth-layout';
import { useT } from '@/lib/i18n';
import { passkeyOptionsAnswered } from '@/lib/passkeys';
import type { PageProps } from '@/types';

type Props = {
    registrationOpen?: boolean;
    captchaRequired?: boolean;
    challengeUrl?: string;
    /** The administrator's login screen message, already rendered server-side; null when none is set. */
    loginMessage: { body: string; bodyHtml: string | null } | null;
};

export default function Login({ registrationOpen = false, captchaRequired = false, challengeUrl, loginMessage }: Props) {
    const t = useT();
    // Classic renders these flashes in its layout, so without this a flow that ends at the
    // sign-in screen ends silently on Modern.
    const { status, error } = usePage<PageProps>().props.flash;
    const { data, setData, post, processing, errors, reset } = useForm({
        email: '',
        password: '',
        altcha: '',
    });

    // Inertia submits the useForm data, not native form fields, so the widget's solution is mirrored
    // into the payload it would otherwise post itself; the listener is bound again whenever the
    // widget appears or is replaced, not only at mount.
    const widget = useRef<HTMLElement>(null);
    const [widgetKey, setWidgetKey] = useState(0);
    useEffect(() => {
        const el = widget.current;
        if (!el) return;
        const onState = (e: Event) => setData('altcha', (e as CustomEvent<{ payload?: string }>).detail?.payload ?? '');
        el.addEventListener('statechange', onState);
        return () => el.removeEventListener('statechange', onState);
    }, [setData, captchaRequired, widgetKey]);

    const [waiting, setWaiting] = useState(false);
    const left = useRef(false);
    useEffect(() => {
        left.current = false;

        return () => {
            left.current = true;
        };
    }, []);

    async function submit(e: FormEvent<HTMLFormElement>) {
        e.preventDefault();
        if (waiting) {
            return;
        }
        // A password manager can be faster than the page's own request.
        setWaiting(true);
        await passkeyOptionsAnswered();
        if (left.current) {
            return;
        }
        setWaiting(false);
        post('/login', {
            // The solved payload is single-use and is spent before the credential check, so a failed
            // attempt must re-solve: drop the stale payload and remount the widget for a fresh challenge.
            onError: () => {
                setData('altcha', '');
                setWidgetKey((k) => k + 1);
            },
            onFinish: () => reset('password'),
        });
    }

    const signIn = t('Sign in');

    return (
        <AuthLayout title={signIn} intro={loginMessage ? <RichBody body={loginMessage.body} bodyHtml={loginMessage.bodyHtml} /> : undefined}>
            <Head title={signIn} />

            {error && <FlashMessage variant="error">{error}</FlashMessage>}
            {status && <FlashMessage>{status}</FlashMessage>}

            <form onSubmit={(e) => void submit(e)} className="space-y-4">
                <Field label={t('Email')} htmlFor="email" error={errors.email}>
                    <Input
                        id="email"
                        type="email"
                        name="email"
                        autoComplete="email webauthn"
                        autoFocus
                        required
                        value={data.email}
                        onChange={(e) => setData('email', e.target.value)}
                    />
                </Field>

                <Field label={t('Password')} htmlFor="password" error={errors.password}>
                    <Input id="password" type="password" name="password" autoComplete="current-password" required value={data.password} onChange={(e) => setData('password', e.target.value)} />
                </Field>

                <div className="flex justify-end">
                    <Link href="/forgot-password" className="text-sm text-link hover:underline">
                        {t('Forgot your password?')}
                    </Link>
                </div>

                {captchaRequired && (
                    <div className="space-y-1">
                        <altcha-widget key={widgetKey} ref={widget} challenge={challengeUrl} />
                        {errors.altcha && <p className="text-sm text-destructive">{errors.altcha}</p>}
                    </div>
                )}

                <Button type="submit" loading={processing || waiting} className="w-full">
                    {signIn}
                </Button>

                <PasskeySignIn disabled={processing || waiting} />

                {registrationOpen && (
                    <p className="text-center text-sm text-muted-foreground">
                        <Link href="/register" className="text-link hover:underline">
                            {t('Create an account')}
                        </Link>
                    </p>
                )}
            </form>
        </AuthLayout>
    );
}
