import { router, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { useConfirm } from '@/components/confirm-dialog';
import { PasswordCodeCard, useOncePasswordCode } from '@/components/password-code';
import { ReauthDialog, type ReauthGrant } from '@/components/reauth-dialog';
import { SettingsSubpage } from '@/components/settings-subpage';
import { ActionLink } from '@/components/ui/action-link';
import { Button } from '@/components/ui/button';
import { Field, FormActions, FormSection } from '@/components/ui/field';
import { OtpInput } from '@/components/ui/otp-input';
import { Select } from '@/components/ui/select';
import { useT } from '@/lib/i18n';
import type { ReauthState } from '@/lib/reauth-methods';
import { useDateFormat } from '@/lib/use-date-format';

interface Person {
    id: number;
    name: string;
}
interface Row extends Person {
    row: number;
    accepted: boolean;
}
interface Props {
    serves: boolean;
    loginId: string | null;
    joined: boolean;
    codeMadeAt: string | null;
    held: boolean;
    helpers: Row[];
    candidates: Person[];
    helping: (Row & { loginId: string | null })[];
    reauth: ReauthState;
}

const BASE = '/member/config/password-help';

/** One check for each press: what was confirmed is sent with the grant it brought. */
function useChecked(purpose: 'password-help-setup' | 'password-help-give', lead: string, state: ReauthState) {
    const [open, setOpen] = useState(false);
    const send = useRef<((grant: string) => void) | null>(null);
    const ask = (then: (grant: string) => void) => {
        send.current = then;
        setOpen(true);
    };
    const dialog = (
        <ReauthDialog
            open={open}
            onOpenChange={setOpen}
            purpose={purpose}
            lead={lead}
            state={state}
            onConfirmed={(grant: ReauthGrant) => {
                setOpen(false);
                send.current?.(grant.id);
            }}
        />
    );

    return { ask, dialog };
}

function OwnWays({ loginId, codeMadeAt, held, helpers, candidates, reauth }: Omit<Props, 'serves' | 'joined' | 'helping'>) {
    const t = useT();
    const confirm = useConfirm();
    const { absolute } = useDateFormat();
    const [chosen, setChosen] = useState('');
    const { ask, dialog } = useChecked('password-help-setup', t('Before you change the ways to set a new password, we will confirm it is you.'), reauth);

    const remove = async (helper: Row) => {
        if (await confirm({ title: t('Stop having :name help?', { name: helper.name }), confirmLabel: t('Stop'), danger: true })) {
            router.post(`${BASE}/helpers/${helper.row}/delete`, {}, { preserveScroll: true });
        }
    };

    return (
        <>
            {loginId && (
                <p className="flex flex-col gap-0.5">
                    <span className="text-sm text-muted-foreground">{t('Login ID')}</span>
                    <span className="font-mono text-lg text-foreground wrap-anywhere">{loginId}</span>
                </p>
            )}
            <FormSection
                title={t('Password reset code')}
                description={t('A code you keep on paper. With it you can set a new password by yourself.')}
            >
                <p className="text-sm text-foreground">{codeMadeAt ? t('Made on :time', { time: absolute(codeMadeAt) }) : t('Not made yet')}</p>
                <FormActions>
                    <Button type="button" variant="outline" disabled={held} onClick={() => ask((grant) => router.post(`${BASE}/code`, { reauth_grant: grant }))}>
                        {codeMadeAt ? t('Make a new code') : t('Make a code')}
                    </Button>
                </FormActions>
            </FormSection>
            <FormSection
                title={t('Who helps you')}
                description={t('If you forget your password, they can let you set a new one. Only choose someone you trust completely: helping you means they could also sign in as you.')}
            >
                {helpers.length > 0 ? (
                    <ul className="divide-y divide-border">
                        {helpers.map((helper) => (
                            <li key={helper.row} className="flex items-center justify-between gap-3 py-2">
                                <span className="min-w-0 wrap-anywhere text-foreground">
                                    {helper.name}
                                    {!helper.accepted && <span className="block text-sm text-muted-foreground">{t('Has not agreed yet. Ask them to open this same page.')}</span>}
                                </span>
                                <Button type="button" variant="outline" size="sm" disabled={held} onClick={() => void remove(helper)}>
                                    {t('Remove')}
                                </Button>
                            </li>
                        ))}
                    </ul>
                ) : (
                    <p className="text-sm text-foreground">{t('Nobody')}</p>
                )}
                {candidates.length > 0 && !held && (
                    <div className="flex items-end gap-2">
                        <Field label={t('Ask a %friend%')} htmlFor="helper" className="min-w-0 flex-1">
                            <Select id="helper" value={chosen} onChange={(e) => setChosen(e.target.value)}>
                                <option value="">{t('Choose')}</option>
                                {candidates.map((person) => (
                                    <option key={person.id} value={person.id}>
                                        {person.name}
                                    </option>
                                ))}
                            </Select>
                        </Field>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={chosen === ''}
                            onClick={() => ask((grant) => router.post(`${BASE}/helpers`, { member_id: chosen, reauth_grant: grant }, { preserveScroll: true, onSuccess: () => setChosen('') }))}
                        >
                            {t('Ask')}
                        </Button>
                    </div>
                )}
            </FormSection>
            {dialog}
        </>
    );
}

function Helping({ helping, reauth }: Pick<Props, 'helping' | 'reauth'>) {
    const t = useT();
    const confirm = useConfirm();
    const [open, setOpen] = useState<number | null>(null);
    const form = useForm({ digits: '' });
    const { ask, dialog } = useChecked('password-help-give', t('Before you help with the password, we will confirm it is you.'), reauth);

    const give = (person: Row) =>
        ask((grant) => {
            form.transform((data) => ({ ...data, member_id: person.id, reauth_grant: grant }));
            form.post(`${BASE}/give`, {
                preserveScroll: true,
                onSuccess: () => {
                    setOpen(null);
                    form.reset();
                },
            });
        });
    const leave = async (person: Row) => {
        if (!person.accepted || (await confirm({ title: t('Stop helping :name?', { name: person.name }), confirmLabel: t('Stop'), danger: true }))) {
            router.post(`${BASE}/helpers/${person.row}/delete`, {}, { preserveScroll: true });
        }
    };

    return (
        <FormSection title={t('Whom you help')}>
            <ul className="divide-y divide-border">
                {helping.map((person) => (
                    <li key={person.row} className="space-y-4 py-3">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <span className="min-w-0 wrap-anywhere text-foreground">
                                {person.name}
                                {person.accepted ? (
                                    <span className="block text-sm text-muted-foreground">{t('Login ID: :id', { id: person.loginId ?? '-' })}</span>
                                ) : (
                                    <span className="block text-sm text-muted-foreground">{t('Asks you to help if they forget their password.')}</span>
                                )}
                            </span>
                            <span className="flex gap-2">
                                {person.accepted ? (
                                    open !== person.row && (
                                        <Button type="button" size="sm" onClick={() => setOpen(person.row)}>
                                            {t('Help set a new password')}
                                        </Button>
                                    )
                                ) : (
                                    <Button type="button" size="sm" onClick={() => router.post(`${BASE}/helpers/${person.row}/accept`, {}, { preserveScroll: true })}>
                                        {t('Agree to help')}
                                    </Button>
                                )}
                                <Button type="button" size="sm" variant="outline" onClick={() => void leave(person)}>
                                    {person.accepted ? t('Stop helping') : t('Decline to help')}
                                </Button>
                            </span>
                        </div>
                        {open === person.row && (
                            <form
                                className="space-y-4 rounded-md border border-border p-4"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    give(person);
                                }}
                            >
                                <p className="text-sm text-foreground">
                                    {t('Ask :name to press "Forgot your password?" on the login page, and to read you the number shown there.', { name: person.name })}
                                </p>
                                <p className="text-sm text-foreground">{t('Meet or call them. If the number came in a message, it may not be from them.')}</p>
                                <Field label={t('The number on their screen')} htmlFor="digits" error={form.errors.digits ?? (form.errors as Record<string, string>).reauth}>
                                    <OtpInput id="digits" label={t('The number on their screen')} value={form.data.digits} onChange={(digits) => form.setData('digits', digits)} />
                                </Field>
                                <FormActions>
                                    <Button type="submit" loading={form.processing} disabled={form.data.digits.length !== 6}>
                                        {t('This is :name', { name: person.name })}
                                    </Button>
                                    <Button type="button" variant="outline" onClick={() => setOpen(null)}>
                                        {t('Cancel')}
                                    </Button>
                                </FormActions>
                            </form>
                        )}
                    </li>
                ))}
            </ul>
            {dialog}
        </FormSection>
    );
}

export default function ConfigPasswordHelp({ serves, loginId, joined, codeMadeAt, held, helpers, candidates, helping, reauth }: Props) {
    const t = useT();
    const code = useOncePasswordCode();

    if (code) {
        return (
            <SettingsSubpage title={t('Password reset code')}>
                <div className="space-y-5">
                    <PasswordCodeCard code={code} loginId={loginId} />
                    <FormActions>
                        <ActionLink href={joined ? '/' : BASE}>{joined ? t('I have written it down. Start') : t('I have written it down')}</ActionLink>
                    </FormActions>
                </div>
            </SettingsSubpage>
        );
    }

    return (
        <SettingsSubpage title={t('If you forget your password')}>
            <div className="space-y-8">
                {serves ? (
                    <OwnWays loginId={loginId} codeMadeAt={codeMadeAt} held={held} helpers={helpers} candidates={candidates} reauth={reauth} />
                ) : (
                    <p className="text-sm text-foreground">{t('A link to set a new password is mailed to your address.')}</p>
                )}
                {helping.length > 0 && <Helping helping={helping} reauth={reauth} />}
            </div>
        </SettingsSubpage>
    );
}
