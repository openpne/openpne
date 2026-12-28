import { Head, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { FlashMessage } from '@/components/flash-message';
import { RegisterAccount, RegisterProviders, type RegisterExternal } from '@/components/register-with';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { AuthLayout } from '@/layouts/auth-layout';
import { useT } from '@/lib/i18n';
import { ProfileFieldInput, profileFieldError } from '@/pages/member/profile-field-input';
import type { ProfileFormField } from '@/pages/member/types';
import { VisibilitySelect } from '@/pages/member/visibility-select';
import type { PageProps } from '@/types';

interface RegisterCompleteProps extends PageProps {
    /** Raw token from the URL; posted back to /register/{token}. */
    token: string;
    /** Address fixed by the token — shown, never entered. */
    email: string;
    /** Whether that is a login ID, for an administrator invited without an address. */
    loginId?: boolean;
    external: RegisterExternal;
    fields: ProfileFormField[];
    /** The site lets administrators change the nickname and the profile items. */
    administratorsEdit: boolean;
}

export default function RegisterComplete() {
    const t = useT();
    const { token, email, loginId = false, external, fields, administratorsEdit, externalOnly, flash } = usePage<RegisterCompleteProps>().props;
    const { data, setData, transform, post, processing, errors, reset } = useForm({
        name: external.nickname ?? '',
        password: '',
        password_confirmation: '',
        profile: Object.fromEntries(fields.map((f) => [f.id, f.value])),
        visibility: Object.fromEntries(
            fields.filter((f) => f.is_edit_public_flag).map((f) => [f.id, f.visibility]),
        ),
    });

    function submit(e: FormEvent<HTMLFormElement>) {
        e.preventDefault();
        transform((form) => ({ ...form, with_account: external.account !== null }));
        post(`/register/${token}`, {
            onFinish: () => reset('password', 'password_confirmation'),
        });
    }

    const setProfile = (id: number, value: string | string[]) => setData('profile', { ...data.profile, [id]: value });
    const setVisibility = (id: number, value: number) => setData('visibility', { ...data.visibility, [id]: value });

    const title = t('Create an account');
    // Nothing but an account registers here, so the form waits for one.
    const waits = externalOnly === true && external.account === null;

    return (
        <AuthLayout title={title} width="wide">
            <Head title={title} />

            {flash.status && <FlashMessage>{flash.status}</FlashMessage>}
            {flash.error && <FlashMessage variant="error">{flash.error}</FlashMessage>}
            <form onSubmit={submit} className="space-y-5">
                <RegisterProviders providers={external.providers} or={waits ? null : t('Or choose a password:')} />
                {!waits && (
                    <>
                        {administratorsEdit && (
                            <p className="text-sm text-muted-foreground">{t('Administrators can change your %nickname% and profile items. You are told in your notifications when they do.')}</p>
                        )}
                        {/* Hairline between blocks, as in the profile editor: on this column width the fields
                            need a boundary of their own, and it ties each caption-row visibility control to the
                            field it sits above (not the one below it). */}
                        <div className="divide-y divide-border">
                            <div className="pb-5 last:pb-0">
                                {/* Read-only, and the username a password manager saves the new password under. */}
                                <Field label={loginId ? t('Login ID') : t('Email address')} htmlFor="email">
                                    <Input id="email" type={loginId ? 'text' : 'email'} autoComplete="username" readOnly variant="readonly" value={email} />
                                </Field>
                            </div>

                            <div className="py-5 last:pb-0">
                                <Field label={t('%nickname%')} htmlFor="name" error={errors.name} required>
                                    <Input id="name" type="text" name="name" autoComplete="nickname" maxLength={255} autoFocus required value={data.name} onChange={(e) => setData('name', e.target.value)} />
                                </Field>
                            </div>

                            {external.account ? (
                                <div className="py-5 last:pb-0">
                                    <RegisterAccount account={external.account} />
                                </div>
                            ) : (
                                <>
                                    <div className="py-5 last:pb-0">
                                        <Field label={t('Password')} htmlFor="password" error={errors.password} required>
                                            <Input id="password" type="password" name="password" autoComplete="new-password" required value={data.password} onChange={(e) => setData('password', e.target.value)} />
                                        </Field>
                                    </div>

                                    <div className="py-5 last:pb-0">
                                        <Field label={t('Confirm password')} htmlFor="password_confirmation" required>
                                            <Input id="password_confirmation" type="password" name="password_confirmation" autoComplete="new-password" required value={data.password_confirmation} onChange={(e) => setData('password_confirmation', e.target.value)} />
                                        </Field>
                                    </div>
                                </>
                            )}

                            {fields.map((field) => (
                                <div key={field.id} className="py-5 last:pb-0">
                                    <ProfileFieldInput
                                        field={field}
                                        value={data.profile[field.id] ?? ''}
                                        onChange={(next) => setProfile(field.id, next)}
                                        error={profileFieldError(errors, `profile.${field.id}`)}
                                        labelRight={
                                            field.is_edit_public_flag ? (
                                                // On the caption row, as in the profile editor: stacked on a full-width
                                                // column the select reads as a second input of the field, not its audience.
                                                <VisibilitySelect
                                                    aria-label={`${field.caption} ${t('Visibility')}`}
                                                    options={field.visibilityOptions}
                                                    value={data.visibility[field.id]}
                                                    onChange={(e) => setVisibility(field.id, Number(e.target.value))}
                                                />
                                            ) : undefined
                                        }
                                    />
                                </div>
                            ))}
                        </div>

                        <Button type="submit" loading={processing} className="w-full">
                            {title}
                        </Button>
                    </>
                )}
            </form>
        </AuthLayout>
    );
}
