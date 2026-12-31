import { Head, Link, useForm } from '@inertiajs/react';
import { usePasskeyVerify } from '@laravel/passkeys/react';
import { KeyRound } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { AuthLayout } from '@/layouts/auth-layout';
import { useT } from '@/lib/i18n';
import { PASSKEY_ROUTES, passkeyErrorKey } from '@/lib/passkeys';

// The challenged member is carried in the session, so there is no identifier field.
export default function PasskeyChallenge({ via }: { via: string | null }) {
    const t = useT();
    const [failure, setFailure] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const passkey = usePasskeyVerify({
        routes: PASSKEY_ROUTES.challenge,
        onSuccess: (response) => window.location.assign(response.redirect ?? '/'),
        onError: (error) => setFailure(t(passkeyErrorKey(error))),
    });
    const form = useForm({ recovery_code: '' });

    function submit(e: FormEvent<HTMLFormElement>) {
        e.preventDefault();
        form.post('/login/passkey/recovery', {
            onError: () => {
                form.reset();
                document.getElementById('recovery_code')?.focus();
            },
        });
    }

    const title = t('Confirm your sign-in');

    return (
        <AuthLayout title={title}>
            <Head title={title} />

            <div className="space-y-6">
                <div className="space-y-3">
                    <p className="text-sm text-foreground">
                        {via === null
                            ? t('Your password is confirmed. Next, confirm it is you with a passkey you registered.')
                            : t('You signed in with :name. Next, confirm it is you with a passkey you registered.', { name: via })}
                    </p>
                    {passkey.isSupported ? (
                        <div className="space-y-1">
                            <Button
                                type="button"
                                loading={busy}
                                className="w-full"
                                onClick={() => {
                                    setFailure(null);
                                    setBusy(true);
                                    void passkey.verify().finally(() => setBusy(false));
                                }}
                            >
                                <KeyRound className="size-4" aria-hidden />
                                {t('Confirm with a passkey')}
                            </Button>
                            {failure && (
                                <p className="text-sm text-destructive" role="alert">
                                    {failure}
                                </p>
                            )}
                        </div>
                    ) : (
                        <p className="text-sm text-muted-foreground">{t('This browser cannot use passkeys. Sign in with a recovery code instead.')}</p>
                    )}
                </div>

                <form onSubmit={submit} className="space-y-4 border-t border-border pt-5">
                    <Heading as="h2" variant="section">
                        {t('When you cannot use your passkey')}
                    </Heading>
                    <Field
                        label={t('Recovery code')}
                        htmlFor="recovery_code"
                        help={t('Enter one of the recovery codes you saved. Each code works once.')}
                        error={form.errors.recovery_code}
                    >
                        <Input
                            id="recovery_code"
                            type="text"
                            name="recovery_code"
                            autoComplete="off"
                            required
                            value={form.data.recovery_code}
                            onChange={(e) => form.setData('recovery_code', e.target.value)}
                        />
                    </Field>
                    <Button type="submit" variant="outline" loading={form.processing} className="w-full">
                        {t('Sign in with a recovery code')}
                    </Button>
                </form>

                <p className="text-sm text-muted-foreground">{t("If you can use neither, ask the site's administrator.")}</p>
                <p className="text-center text-sm text-muted-foreground">
                    <Link href="/login" className="underline">
                        {t('Back to login')}
                    </Link>
                </p>
            </div>
        </AuthLayout>
    );
}
