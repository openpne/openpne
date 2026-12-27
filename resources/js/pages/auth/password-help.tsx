import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { AuthLayout } from '@/layouts/auth-layout';
import { useT } from '@/lib/i18n';

export default function PasswordHelp({ mail }: { mail: boolean }) {
    const t = useT();
    const { url } = usePage();
    const [byCode, setByCode] = useState(url.includes('way=code'));
    const code = useForm({ login: '', code: '', password: '', password_confirmation: '' });
    const ask = useForm({ login: '' });
    const title = t('Reset your password');
    const name = mail ? t('Login ID') : t('Email or login ID');
    const send = (e: FormEvent, form: { post: (url: string) => void }, to: string) => {
        e.preventDefault();
        form.post(to);
    };

    return (
        <AuthLayout title={title}>
            <Head title={title} />
            {byCode ? (
                <form className="space-y-4" onSubmit={(e) => send(e, code, '/password-help/code')}>
                    <Field label={name} htmlFor="login" error={code.errors.login}>
                        <Input id="login" autoComplete="username" autoCapitalize="none" spellCheck={false} autoFocus required value={code.data.login} onChange={(e) => code.setData('login', e.target.value)} />
                    </Field>
                    <Field label={t('Password reset code')} htmlFor="code" error={code.errors.code}>
                        <Input id="code" autoComplete="off" autoCapitalize="characters" spellCheck={false} placeholder="XXXX-XXXX-XXXX-XXXX" required value={code.data.code} onChange={(e) => code.setData('code', e.target.value)} />
                    </Field>
                    <Field label={t('New password')} htmlFor="password" error={code.errors.password}>
                        <Input id="password" type="password" autoComplete="new-password" required value={code.data.password} onChange={(e) => code.setData('password', e.target.value)} />
                    </Field>
                    <Field label={t('New password (confirm)')} htmlFor="password_confirmation">
                        <Input id="password_confirmation" type="password" autoComplete="new-password" required value={code.data.password_confirmation} onChange={(e) => code.setData('password_confirmation', e.target.value)} />
                    </Field>
                    <Button type="submit" loading={code.processing} className="w-full">
                        {t('Reset Password')}
                    </Button>
                    <button type="button" className="w-full text-center text-sm text-link hover:underline" onClick={() => setByCode(false)}>
                        {t('I do not have the code')}
                    </button>
                </form>
            ) : (
                <div className="space-y-6">
                    <section className="space-y-3">
                        <Heading as="h2" variant="section">{t('If you have your code')}</Heading>
                        <p className="text-sm text-muted-foreground">{t('It is the password reset code you wrote down when you registered.')}</p>
                        <Button type="button" className="w-full" onClick={() => setByCode(true)}>
                            {t('Enter the code')}
                        </Button>
                    </section>
                    <section className="space-y-3 border-t border-border pt-5">
                        <Heading as="h2" variant="section">{t('If someone helps you')}</Heading>
                        <p className="text-sm text-muted-foreground">{t('A number will be shown. Read it to the member who helps with your password.')}</p>
                        <form className="space-y-4" onSubmit={(e) => send(e, ask, '/password-help/ask')}>
                            <Field label={name} htmlFor="ask_login" error={ask.errors.login}>
                                <Input id="ask_login" autoComplete="username" autoCapitalize="none" spellCheck={false} required value={ask.data.login} onChange={(e) => ask.setData('login', e.target.value)} />
                            </Field>
                            <Button type="submit" variant="outline" loading={ask.processing} className="w-full">
                                {t('Show the number')}
                            </Button>
                        </form>
                    </section>
                    <p className="text-sm text-muted-foreground">{t('If neither is possible, please ask whoever runs this site.')}</p>
                </div>
            )}
            <p className="text-center text-sm">
                <Link href="/login" className="text-link hover:underline">
                    {t('Back to login')}
                </Link>
            </p>
        </AuthLayout>
    );
}
