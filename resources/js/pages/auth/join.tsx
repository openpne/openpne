import { Head, useForm, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import '@/altcha';
import { FlashMessage } from '@/components/flash-message';
import { RegisterAccount, RegisterProviders, type RegisterExternal } from '@/components/register-with';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { AuthLayout } from '@/layouts/auth-layout';
import { useT } from '@/lib/i18n';
import { ProfileFieldInput, profileFieldError } from '@/pages/member/profile-field-input';
import type { ProfileFormField } from '@/pages/member/types';
import { VisibilitySelect } from '@/pages/member/visibility-select';
import type { PageProps } from '@/types';

interface Props extends PageProps {
    action: string;
    inviter: string | null;
    external: RegisterExternal;
    fields: ProfileFormField[];
    honeypot: string;
    mayAskHelp: boolean;
    captcha: boolean;
    challengeUrl: string;
    /** The site lets administrators change the nickname and the profile items. */
    administratorsEdit: boolean;
}

export default function Join() {
    const t = useT();
    const { action, inviter, external, fields, mayAskHelp, honeypot, captcha, challengeUrl, administratorsEdit, externalOnly, flash } = usePage<Props>().props;
    const [trap, setTrap] = useState('');
    const { data, setData, transform, post, processing, errors, reset } = useForm({
        name: external.nickname ?? '',
        login_id: '',
        password: '',
        password_confirmation: '',
        altcha: '',
        takes_help: false,
        profile: Object.fromEntries(fields.map((f) => [f.id, f.value])),
        visibility: Object.fromEntries(fields.filter((f) => f.is_edit_public_flag).map((f) => [f.id, f.visibility])),
    });
    const errorOf = errors as Record<string, string | undefined>;

    const widget = useRef<HTMLElement>(null);
    useEffect(() => {
        const el = widget.current;
        if (!el) return;
        const onState = (e: Event) => setData('altcha', (e as CustomEvent<{ payload?: string }>).detail?.payload ?? '');
        el.addEventListener('statechange', onState);
        return () => el.removeEventListener('statechange', onState);
    }, [setData]);

    function submit(e: FormEvent<HTMLFormElement>) {
        e.preventDefault();
        transform((form) => ({ ...form, [honeypot]: trap, with_account: external.account !== null }));
        post(action, { onFinish: () => reset('password', 'password_confirmation') });
    }

    const title = t('Create an account');
    // Nothing but an account registers here, so the form waits for one.
    const waits = externalOnly === true && external.account === null;

    return (
        <AuthLayout title={title} width="wide">
            <Head title={title} />
            {inviter && <p className="text-center text-sm text-foreground">{t('An invitation from :name', { name: inviter })}</p>}
            {flash.status && <FlashMessage>{flash.status}</FlashMessage>}
            {flash.error && <FlashMessage variant="error">{flash.error}</FlashMessage>}
            <form onSubmit={submit} className="space-y-5">
                <input
                    type="text"
                    name={honeypot}
                    value={trap}
                    onChange={(e) => setTrap(e.target.value)}
                    tabIndex={-1}
                    autoComplete="off"
                    aria-hidden="true"
                    className="absolute -left-[9999px]"
                />
                <RegisterProviders providers={external.providers} or={waits ? null : t('Or choose a password:')} />
                {!waits && (
                    <>
                        {administratorsEdit && (
                            <p className="text-sm text-muted-foreground">{t('Administrators can change your %nickname% and profile items. You are told in your notifications when they do.')}</p>
                        )}
                        <div className="divide-y divide-border">
                            <div className="pb-5">
                                <Field label={t('%nickname%')} htmlFor="name" error={errorOf.name} required>
                                    <Input id="name" autoComplete="nickname" maxLength={255} autoFocus required value={data.name} onChange={(e) => setData('name', e.target.value)} />
                                </Field>
                            </div>
                            <div className="py-5">
                                <Field label={t('Login ID')} htmlFor="login_id" error={errorOf.login_id} help={externalOnly ? t('3 to 32 lowercase letters, digits, and . _ -, beginning with a letter. Other members do not see it.') : t('You sign in with it. 3 to 32 lowercase letters, digits, and . _ -, beginning with a letter. Other members do not see it.')} required>
                                    <Input id="login_id" autoComplete="username" autoCapitalize="none" autoCorrect="off" spellCheck={false} maxLength={32} required value={data.login_id} onChange={(e) => setData('login_id', e.target.value)} />
                                </Field>
                            </div>
                            {external.account ? (
                                <div className="py-5">
                                    <RegisterAccount account={external.account} />
                                </div>
                            ) : (
                                <>
                                    <div className="py-5">
                                        <Field label={t('Password')} htmlFor="password" error={errorOf.password} required>
                                            <Input id="password" type="password" autoComplete="new-password" required value={data.password} onChange={(e) => setData('password', e.target.value)} />
                                        </Field>
                                    </div>
                                    <div className="py-5">
                                        <Field label={t('Confirm password')} htmlFor="password_confirmation" required>
                                            <Input id="password_confirmation" type="password" autoComplete="new-password" required value={data.password_confirmation} onChange={(e) => setData('password_confirmation', e.target.value)} />
                                        </Field>
                                    </div>
                                </>
                            )}
                            {fields.map((field) => (
                                <div key={field.id} className="py-5">
                                    <ProfileFieldInput
                                        field={field}
                                        value={data.profile[field.id] ?? ''}
                                        onChange={(next) => setData('profile', { ...data.profile, [field.id]: next })}
                                        error={profileFieldError(errors, `profile.${field.id}`)}
                                        labelRight={
                                            field.is_edit_public_flag ? (
                                                <VisibilitySelect
                                                    aria-label={`${field.caption} ${t('Visibility')}`}
                                                    options={field.visibilityOptions}
                                                    value={data.visibility[field.id] ?? undefined}
                                                    onChange={(e) => setData('visibility', { ...data.visibility, [field.id]: Number(e.target.value) })}
                                                />
                                            ) : undefined
                                        }
                                    />
                                </div>
                            ))}
                        </div>
                        {mayAskHelp && inviter && (
                            <div className="space-y-1">
                                <label className="flex items-start gap-2 text-sm text-foreground">
                                    <Checkbox className="mt-0.5" checked={data.takes_help} onChange={(e) => setData('takes_help', e.target.checked)} aria-describedby="takes_help_note" />
                                    <span className="min-w-0 wrap-anywhere">{t('Ask :name to help if I forget my password', { name: inviter })}</span>
                                </label>
                                <p id="takes_help_note" className="pl-6 text-sm text-muted-foreground">{t('Only choose someone you trust completely: helping you means they could also sign in as you.')}</p>
                            </div>
                        )}
                        {captcha && (
                            <div className="space-y-1">
                                <altcha-widget ref={widget} challenge={challengeUrl} />
                                {errorOf.altcha && <p className="text-sm text-destructive">{errorOf.altcha}</p>}
                            </div>
                        )}
                        <Button type="submit" loading={processing} className="w-full">
                            {title}
                        </Button>
                    </>
                )}
            </form>
        </AuthLayout>
    );
}
