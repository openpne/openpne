import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import '@/altcha';
import { FlashMessage } from '@/components/flash-message';
import { PasskeySignIn } from '@/components/passkey-sign-in';
import { RichBody } from '@/components/rich-body';
import { Button, buttonVariants } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { AuthLayout } from '@/layouts/auth-layout';
import { useT } from '@/lib/i18n';
import { passkeyOptionsAnswered } from '@/lib/passkeys';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';

type Props = {
    /** False on a site that sends no mail. */
    mail?: boolean;
    /** Members may sign in with an ID in place of an address. */
    loginId?: boolean;
    registrationOpen?: boolean;
    captchaRequired?: boolean;
    challengeUrl?: string;
    /** Where members may have an account that signs them in here. */
    providers?: { key: string; name: string }[];
    /** The administrator's login screen message, already rendered server-side; null when none is set. */
    loginMessage: { body: string; bodyHtml: string | null } | null;
};

export default function Login({ mail = true, loginId = false, registrationOpen = false, captchaRequired = false, challengeUrl, providers = [], loginMessage }: Props) {
    const t = useT();
    // Classic renders these flashes in its layout, so without this a flow that ends at the
    // sign-in screen ends silently on Modern.
    const { flash, externalOnly } = usePage<PageProps>().props;
    const { status, error } = flash;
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
    const providerLinks = providers.map((provider) => (
        // Leaves the site, so not an Inertia visit.
        <a key={provider.key} href={`/login/with/${provider.key}`} className={cn(buttonVariants({ variant: externalOnly && providers.length === 1 ? 'default' : 'outline' }), 'w-full')}>
            {t('Sign in with :name', { name: provider.name })}
        </a>
    ));
    const register = registrationOpen && (
        <p className="text-center text-sm text-muted-foreground">
            <Link href="/register" className="text-link hover:underline">
                {t('Create an account')}
            </Link>
        </p>
    );

    return (
        <AuthLayout title={signIn} intro={loginMessage ? <RichBody body={loginMessage.body} bodyHtml={loginMessage.bodyHtml} /> : undefined}>
            <Head title={signIn} />

            {error && <FlashMessage variant="error">{error}</FlashMessage>}
            {status && <FlashMessage>{status}</FlashMessage>}

            {externalOnly ? (
                <div className="space-y-4">
                    {providerLinks}
                    {register}
                </div>
            ) : (
                <form onSubmit={(e) => void submit(e)} className="space-y-4">
                    <Field label={loginId ? t('Email or login ID') : t('Email')} htmlFor="email" error={errors.email}>
                        <Input
                            id="email"
                            type={loginId ? 'text' : 'email'}
                            name="email"
                            autoComplete={loginId ? 'username webauthn' : 'email webauthn'}
                            autoCapitalize="none"
                            spellCheck={false}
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
                        <Link href={mail ? '/forgot-password' : '/password-help'} className="text-sm text-link hover:underline">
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

                    {providerLinks}

                    {register}
                </form>
            )}
        </AuthLayout>
    );
}
